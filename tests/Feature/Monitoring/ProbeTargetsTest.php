<?php

declare(strict_types=1);

use App\Models\Service;
use App\Services\CertificateInspector;
use App\Services\HttpProbe;
use App\Services\Probing\ProbeTargetRefused;
use App\Services\Probing\ProbeTargets;
use Illuminate\Support\Facades\Http;

it('refuses hosts that resolve to a non-public address', function (string $address) {
    fakeResolver(['internal.test' => [$address]]);

    expect(fn () => app(ProbeTargets::class)->for('https://internal.test/health'))
        ->toThrow(ProbeTargetRefused::class, 'Refused: host resolves to a private or reserved address');
})->with([
    'loopback' => '127.0.0.1',
    'private' => '10.1.2.3',
    'shared address space' => '100.64.0.1',
    'link-local metadata' => '169.254.169.254',
    'reserved' => '240.0.0.1',
    'v6 loopback' => '::1',
    'v6 unique-local' => 'fd00::1',
    'v4-mapped loopback' => '::ffff:127.0.0.1',
]);

it('refuses address literals on private ranges', function (string $url) {
    expect(fn () => app(ProbeTargets::class)->for($url))->toThrow(ProbeTargetRefused::class);
})->with([
    'http://127.0.0.1:8790/health',
    'http://169.254.169.254/hetzner/v1/metadata/private-networks',
    'http://[::1]:8080/',
]);

it('refuses a host when any of its addresses is private', function () {
    fakeResolver(['split.test' => ['93.184.215.14', '192.168.1.10']]);

    expect(fn () => app(ProbeTargets::class)->for('https://split.test'))->toThrow(ProbeTargetRefused::class);
});

it('refuses a host that does not resolve', function () {
    fakeResolver(['gone.test' => []]);

    expect(fn () => app(ProbeTargets::class)->for('https://gone.test'))
        ->toThrow(ProbeTargetRefused::class, 'Could not resolve host');
});

it('pins the connection to the checked address', function () {
    fakeResolver(['app.test' => ['93.184.215.14']]);

    $target = app(ProbeTargets::class)->for('https://app.test/health');

    expect($target->curlOptions())->toBe([CURLOPT_RESOLVE => ['app.test:443:93.184.215.14']])
        ->and($target->socketAddress())->toBe('93.184.215.14:443');
});

it('lets an allowlisted host and port through, and only that port', function () {
    config(['services.monitor.allowed_private_targets' => ['127.0.0.1:8790']]);

    $targets = app(ProbeTargets::class);

    expect($targets->for('http://127.0.0.1:8790/health')->address)->toBe('127.0.0.1')
        ->and(fn () => $targets->for('http://127.0.0.1:8791/health'))->toThrow(ProbeTargetRefused::class);
});

it('reads the allowlist from a comma-separated env value', function () {
    $_SERVER['MONITOR_ALLOWED_PRIVATE_TARGETS'] = '127.0.0.1:8790, [::1]:9000';

    try {
        $config = require base_path('config/services.php');
    } finally {
        unset($_SERVER['MONITOR_ALLOWED_PRIVATE_TARGETS']);
    }

    expect($config['monitor']['allowed_private_targets'])->toBe(['127.0.0.1:8790', '[::1]:9000']);
});

it('records a refused service as down without sending a request', function () {
    Http::fake();

    $service = Service::factory()->create(['url' => 'http://169.254.169.254/hetzner/v1/metadata']);

    $result = app(HttpProbe::class)->probe($service);

    expect($result->statusCode)->toBeNull()
        ->and($result->error)->toBe('Refused: host resolves to a private or reserved address');

    Http::assertNothingSent();
});

it('still probes the other services in the chunk when one is refused', function () {
    Http::fake(['*public.test*' => Http::response('ok', 200)]);

    $refused = Service::factory()->create(['url' => 'http://127.0.0.1:6379/']);
    $public = Service::factory()->create(['url' => 'https://public.test']);

    $results = app(HttpProbe::class)->probeMany(collect([$refused, $public]));

    expect($results[$refused->id]->statusCode)->toBeNull()
        ->and($results[$public->id]->statusCode)->toBe(200);
});

it('never opens a socket to a refused certificate host', function () {
    $listener = socket_create_listen(0);
    socket_getsockname($listener, $address, $port);
    socket_set_nonblock($listener);

    $service = Service::factory()->create(['url' => "https://127.0.0.1:{$port}", 'timeout_seconds' => 1]);

    $expiry = app(CertificateInspector::class)->expiresAt($service);
    $accepted = socket_accept($listener);
    socket_close($listener);

    expect($expiry)->toBeNull()
        ->and($accepted)->toBeFalse();
});
