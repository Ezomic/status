<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\HttpMethod;
use App\Models\Service;
use App\Services\Probing\ProbeTargetRefused;
use App\Services\Probing\ProbeTargets;
use App\ValueObjects\ProbeResult;
use Closure;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\TransferStats;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use Throwable;

class HttpProbe
{
    /**
     * How many services to probe at once when nothing is configured.
     *
     * Picked by measuring the real estate rather than by taste. Recorded latency for one
     * service against the number probed alongside it, and the wall time of a full round:
     *
     *   concurrency  1 -> median   70ms, round 2180ms
     *   concurrency  2 -> median   83ms, round 1577ms
     *   concurrency  3 -> median  108ms, round 1868ms
     *   concurrency  4 -> median  107ms, round 1359ms
     *   concurrency  6 -> median  192ms, round 2771ms
     *   concurrency 10 -> median  162ms, round  940ms, single service 340ms
     *
     * Latency climbs with concurrency and wall time falls, so this is a straight trade.
     * Three keeps the measurement within about 1.5x of the floor while bounding the worst
     * case: eleven services in chunks of three is four sequential rounds, so an estate
     * that is entirely timing out still finishes near the one minute tick rather than
     * taking eleven timeouts back to back.
     */
    public const DEFAULT_CONCURRENCY = 3;

    public const USER_AGENT = 'ThijssenStatus/1.0 (uptime monitor)';

    public function __construct(private readonly ProbeTargets $targets) {}

    /**
     * Probe every service, a few at a time.
     *
     * Still concurrent, because sequentially one slow round can outlast the scheduler
     * tick, and combined with withoutOverlapping() that means checks get skipped during
     * exactly the outage they exist to catch (STAT-1).
     *
     * But not all at once. Every monitored app lives on the same droplet behind the same
     * php-fpm pool, so probing them simultaneously makes them compete for workers and
     * that contention lands in the recorded time. A local sidecar with no TLS and no
     * framework boot measured 8ms alone and over 1000ms inside a full pooled run, which
     * pushed healthy services past degraded_threshold_ms (STAT-29).
     *
     * @param  Collection<int, Service>  $services
     * @return array<int, ProbeResult> keyed by service id
     */
    public function probeMany(Collection $services): array
    {
        if ($services->isEmpty()) {
            return [];
        }

        $results = [];

        foreach ($services->chunk($this->concurrency()) as $chunk) {
            foreach ($this->probeChunk($chunk) as $serviceId => $result) {
                $results[$serviceId] = $result;
            }
        }

        return $results;
    }

    /**
     * A request Guzzle refuses to build (an invalid header, say) throws for the whole pool,
     * so the chunk is retried one service at a time and only that service fails (STAT-67).
     *
     * @param  Collection<int, Service>  $services
     * @return array<int, ProbeResult>
     */
    private function probeChunk(Collection $services): array
    {
        try {
            return $this->poolChunk($services);
        } catch (Throwable $exception) {
            $results = [];

            if ($services->count() === 1) {
                $service = $services->sole();
                $results[$service->id] = new ProbeResult(null, 0, $this->message($exception));

                return $results;
            }

            foreach ($services as $service) {
                $results += $this->probeChunk(collect([$service]));
            }

            return $results;
        }
    }

    /**
     * @param  Collection<int, Service>  $services
     * @return array<int, ProbeResult>
     */
    private function poolChunk(Collection $services): array
    {
        $timings = new ProbeTimings;
        $refused = [];
        $targets = [];

        foreach ($services as $service) {
            try {
                $targets[$service->id] = $this->targets->for($service->url);
            } catch (ProbeTargetRefused $exception) {
                $refused[$service->id] = $exception;
            }
        }

        $responses = Http::pool(fn (Pool $pool): array => $services
            ->filter(fn (Service $service): bool => isset($targets[$service->id]))
            ->map(function (Service $service) use ($pool, $timings) {
                $request = $pool
                    ->as((string) $service->id)
                    ->timeout($service->timeout_seconds)
                    ->withHeaders($this->headersFor($service))
                    ->withMiddleware($this->pinEveryHop())
                    ->withOptions([
                        // Summed, not replaced: this fires once per hop, and three of the
                        // production services redirect to a login page (STAT-30).
                        'on_stats' => function (TransferStats $stats) use ($timings, $service): void {
                            $timings->record($service->id, $stats->getTransferTime());
                        },
                    ]);

                // HEAD skips downloading a body the check never looks at (STAT-40).
                return $service->http_method === HttpMethod::Head
                    ? $request->head($service->url)
                    : $request->get($service->url);
            })
            ->all());

        $results = [];

        foreach ($services as $service) {
            $response = $refused[$service->id] ?? $responses[(string) $service->id] ?? null;
            $results[$service->id] = $this->toResult($response, $timings->secondsFor($service->id), $service);
        }

        return $results;
    }

    /**
     * Sits below Guzzle's redirect handling, so it runs for the first request and again for
     * every hop: each one is checked and its connection pinned to the address that passed.
     * Checking a hop without pinning it would let curl resolve the new host or port again
     * after the check, and a zero-TTL name could answer public then private (STAT-66).
     */
    private function pinEveryHop(): Closure
    {
        return fn (callable $handler): Closure => fn (RequestInterface $request, array $options): PromiseInterface => $this->sendPinned($handler, $request, $options);
    }

    /**
     * @param  callable(RequestInterface, array<mixed>): PromiseInterface  $handler
     * @param  array<mixed>  $options
     */
    private function sendPinned(callable $handler, RequestInterface $request, array $options): PromiseInterface
    {
        try {
            $target = $this->targets->for((string) $request->getUri());
        } catch (ProbeTargetRefused $exception) {
            return Create::rejectionFor($exception);
        }

        $curl = is_array($options['curl'] ?? null) ? $options['curl'] : [];
        unset($curl[CURLOPT_RESOLVE]);
        $options['curl'] = $target->curlOptions() + $curl;

        return $handler($request, $options);
    }

    /**
     * Tunable without a deploy, because the right number depends on how much the box can
     * take and that changes as apps are added to it.
     */
    private function concurrency(): int
    {
        $configured = config('services.monitor.concurrency');

        return is_numeric($configured) && (int) $configured > 0
            ? (int) $configured
            : self::DEFAULT_CONCURRENCY;
    }

    public function probe(Service $service): ProbeResult
    {
        return $this->probeMany(collect([$service]))[$service->id];
    }

    private function toResult(mixed $response, ?float $transferSeconds, Service $service): ProbeResult
    {
        // Guzzle does not fire on_stats when the connection never opens, so a failed
        // probe reports 0. Do not substitute the timeout: a DNS failure resolves in
        // milliseconds, and recording it as a full timeout spikes the latency chart.
        $responseTimeMs = $transferSeconds !== null
            ? (int) round($transferSeconds * 1000)
            : 0;

        if ($response instanceof Response) {
            $retryAfter = $response->header('Retry-After');

            return new ProbeResult(
                $response->status(),
                $responseTimeMs,
                retryAfter: $retryAfter === '' ? null : $retryAfter,
                bodyMatched: $this->bodyMatches($response, $service),
            );
        }

        if ($response instanceof Throwable) {
            return new ProbeResult(null, $responseTimeMs, $this->message($response));
        }

        return new ProbeResult(null, $responseTimeMs, 'No response');
    }

    /**
     * Null when the service opted out, so classify() can tell "did not run" from "ran
     * and failed". The body is read here and discarded: only the verdict travels on.
     */
    private function bodyMatches(Response $response, Service $service): ?bool
    {
        $expected = $service->expected_body;

        if ($expected === null || $expected === '') {
            return null;
        }

        return str_contains($response->body(), $expected);
    }

    /** Guzzle appends a docs link and the full URL to every cURL error; neither reads well in an incident list. */
    private function message(Throwable $exception): string
    {
        $message = (string) preg_replace(
            ['/\s*\(see https:\/\/curl\.se\/[^)]*\)/', '/\s+for https?:\/\/\S+$/'],
            '',
            $exception->getMessage(),
        );

        return mb_substr(trim($message), 0, 255);
    }

    /**
     * @return array<string, string>
     */
    private function headersFor(Service $service): array
    {
        $headers = $service->headers ?? [];
        $overridesAgent = collect($headers)->keys()->contains(fn ($name): bool => strcasecmp((string) $name, 'User-Agent') === 0);

        return $overridesAgent ? $headers : ['User-Agent' => self::USER_AGENT, ...$headers];
    }
}
