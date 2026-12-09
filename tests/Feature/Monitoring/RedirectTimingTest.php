<?php

declare(strict_types=1);

use App\Models\Service;
use App\Services\HttpProbe;
use Illuminate\Support\Facades\Http;

/**
 * A real HTTP server, because faking cannot test this.
 *
 * Http::fake() never fires on_stats, so a faked redirect chain records 0ms and would pass
 * against the bug just as happily as against the fix. The only way to prove the recorded
 * time covers every hop is to make the probe follow a genuine redirect.
 *
 * Each hop sleeps 200ms, so the whole chain is about 400ms and the old behaviour of
 * keeping the last hop would record about 200ms.
 */
function startRedirectServer(string $location = '/landed'): array
{
    $socket = socket_create_listen(0);
    socket_getsockname($socket, $address, $port);
    socket_close($socket);

    $router = sys_get_temp_dir().'/status-redirect-'.$port.'.php';
    file_put_contents($router, str_replace('LOCATION', str_replace('{port}', (string) $port, $location), <<<'PHP'
        <?php
        usleep(200_000);

        if (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) === '/') {
            header('Location: LOCATION', true, 302);

            return;
        }

        echo 'ok';
        PHP));

    $process = proc_open(
        [PHP_BINARY, '-S', "127.0.0.1:{$port}", $router],
        [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
    );

    if (! is_resource($process)) {
        return [null, $router, null];
    }

    // Wait for it to accept connections rather than sleeping a guessed amount.
    for ($attempt = 0; $attempt < 100; $attempt++) {
        $connection = @fsockopen('127.0.0.1', $port, $errno, $error, 0.1);

        if (is_resource($connection)) {
            fclose($connection);

            return [$process, $router, "http://127.0.0.1:{$port}/"];
        }

        usleep(50_000);
    }

    return [$process, $router, null];
}

function allowLocalServer(string $url): void
{
    config(['services.monitor.allowed_private_targets' => [
        parse_url($url, PHP_URL_HOST).':'.parse_url($url, PHP_URL_PORT),
    ]]);
}

function stopRedirectServer(mixed $process, string $router): void
{
    if (is_resource($process)) {
        proc_terminate($process);
        proc_close($process);
    }

    @unlink($router);
}

it('records the whole redirect chain, not just the last hop', function () {
    [$process, $router, $url] = startRedirectServer();

    if ($url === null) {
        stopRedirectServer($process, $router);

        $this->markTestSkipped('Could not start a local HTTP server.');
    }

    // Narrowed to this server rather than switched off: every other suite keeps the
    // guard that stops a missed fake escaping to the real network.
    Http::allowStrayRequests([$url.'*']);
    allowLocalServer($url);

    $service = Service::factory()->create(['url' => $url, 'timeout_seconds' => 10]);

    $result = app(HttpProbe::class)->probe($service);

    stopRedirectServer($process, $router);

    // Two hops of 200ms each. Anything at or under a single hop means only the last one
    // was counted, which is the bug: Billr recorded 488ms against a 6.48s curl -L.
    expect($result->statusCode)->toBe(200)
        ->and($result->responseTimeMs)->toBeGreaterThan(350);
});

it('refuses a redirect onto a private address before following it', function () {
    [$process, $router, $url] = startRedirectServer('http://169.254.169.254/latest/meta-data/');

    if ($url === null) {
        stopRedirectServer($process, $router);

        $this->markTestSkipped('Could not start a local HTTP server.');
    }

    Http::allowStrayRequests([$url.'*']);
    allowLocalServer($url);

    $service = Service::factory()->create(['url' => $url, 'timeout_seconds' => 10]);

    $result = app(HttpProbe::class)->probe($service);

    stopRedirectServer($process, $router);

    // A followed hop would have hit the stray-request guard instead, with another message.
    expect($result->statusCode)->toBeNull()
        ->and($result->error)->toBe('Refused: host resolves to a private or reserved address');
});

/*
 * Both of these resolve a made-up name through the fake resolver only. curl cannot resolve
 * it itself, so a hop reaches the server only when it is pinned to the address that was
 * checked, which is what stops a name answering public to the check and private to curl.
 */
it('pins a redirect to another host to the address that was checked', function () {
    [$process, $router, $url] = startRedirectServer('http://hop.test:{port}/landed');

    if ($url === null) {
        stopRedirectServer($process, $router);

        $this->markTestSkipped('Could not start a local HTTP server.');
    }

    $port = parse_url($url, PHP_URL_PORT);
    fakeResolver(['hop.test' => ['127.0.0.1']]);
    config(['services.monitor.allowed_private_targets' => ["127.0.0.1:{$port}", "hop.test:{$port}"]]);
    Http::allowStrayRequests([$url.'*', "http://hop.test:{$port}/*"]);

    $service = Service::factory()->create(['url' => $url, 'timeout_seconds' => 10]);

    $result = app(HttpProbe::class)->probe($service);

    stopRedirectServer($process, $router);

    expect($result->error)->toBeNull()
        ->and($result->statusCode)->toBe(200);
});

it('pins a redirect to the same host on another port', function () {
    [$landing, $landingRouter, $landingUrl] = startRedirectServer();
    $landingPort = $landingUrl === null ? 0 : parse_url($landingUrl, PHP_URL_PORT);
    [$process, $router, $url] = startRedirectServer("http://probe.test:{$landingPort}/landed");

    if ($url === null || $landingUrl === null) {
        stopRedirectServer($process, $router);
        stopRedirectServer($landing, $landingRouter);

        $this->markTestSkipped('Could not start a local HTTP server.');
    }

    $port = parse_url($url, PHP_URL_PORT);
    fakeResolver(['probe.test' => ['127.0.0.1']]);
    config(['services.monitor.allowed_private_targets' => ["probe.test:{$port}", "probe.test:{$landingPort}"]]);
    Http::allowStrayRequests(["http://probe.test:{$port}/*", "http://probe.test:{$landingPort}/*"]);

    $service = Service::factory()->create(['url' => "http://probe.test:{$port}/", 'timeout_seconds' => 10]);

    $result = app(HttpProbe::class)->probe($service);

    stopRedirectServer($process, $router);
    stopRedirectServer($landing, $landingRouter);

    expect($result->error)->toBeNull()
        ->and($result->statusCode)->toBe(200);
});

it('refuses a hop whose name resolves to a private address', function () {
    [$process, $router, $url] = startRedirectServer('http://rebind.test:{port}/landed');

    if ($url === null) {
        stopRedirectServer($process, $router);

        $this->markTestSkipped('Could not start a local HTTP server.');
    }

    fakeResolver(['rebind.test' => ['127.0.0.1']]);
    Http::allowStrayRequests([$url.'*']);
    allowLocalServer($url);

    $service = Service::factory()->create(['url' => $url, 'timeout_seconds' => 10]);

    $result = app(HttpProbe::class)->probe($service);

    stopRedirectServer($process, $router);

    expect($result->statusCode)->toBeNull()
        ->and($result->error)->toBe('Refused: host resolves to a private or reserved address');
});
