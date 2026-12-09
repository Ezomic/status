<?php

declare(strict_types=1);

use App\Enums\HttpMethod;
use App\Models\Service;
use App\Models\User;
use App\Services\HttpProbe;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->user = User::factory()->admin()->create();
});

it('defaults to GET so nothing changes for existing services', function () {
    expect(Service::factory()->create()->http_method)->toBe(HttpMethod::Get);
});

it('issues a HEAD when configured to', function () {
    Http::fake(['*' => Http::response('', 200)]);
    $service = Service::factory()->create(['http_method' => HttpMethod::Head]);

    app(HttpProbe::class)->probe($service);

    Http::assertSent(fn ($request) => $request->method() === 'HEAD');
});

it('issues a GET otherwise', function () {
    Http::fake(['*' => Http::response('ok', 200)]);
    $service = Service::factory()->create(['http_method' => HttpMethod::Get]);

    app(HttpProbe::class)->probe($service);

    Http::assertSent(fn ($request) => $request->method() === 'GET');
});

it('sends configured headers', function () {
    Http::fake(['*' => Http::response('ok', 200)]);
    $service = Service::factory()->create([
        'headers' => ['Authorization' => 'Bearer probe-secret', 'Accept' => 'application/json'],
    ]);

    app(HttpProbe::class)->probe($service);

    Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer probe-secret')
        && $request->hasHeader('Accept', 'application/json'));
});

it('refuses a header name that is not a token', function (string $name) {
    $this->actingAs($this->user)
        ->post(route('services.store'), validPayload(['headers' => [$name => 'x']]))
        ->assertSessionHasErrors('headers');

    expect(Service::count())->toBe(0);
})->with(['Bad Name', 'X-Token:', "X-\nInjected", 'Ünicode']);

it('refuses a header value with a line break or control character', function (string $value) {
    $this->actingAs($this->user)
        ->post(route('services.store'), validPayload(['headers' => ['X-Token' => $value]]))
        ->assertSessionHasErrors('headers.X-Token');

    expect(Service::count())->toBe(0);
})->with(["a\r\nX-Injected: 1", "a\nb", "a\0b", "a\x01b"]);

it('accepts ordinary header names and values', function () {
    $this->actingAs($this->user)
        ->post(route('services.store'), validPayload(['headers' => ['X-Health-Token' => "secret\twith tab", 'Accept' => 'application/json']]))
        ->assertSessionHasNoErrors();

    expect(Service::sole()->headers)->toBe(['X-Health-Token' => "secret\twith tab", 'Accept' => 'application/json']);
});

it('fails only the service whose request cannot be built, not the rest of its chunk', function () {
    Http::fake(['*' => Http::response('ok', 200)]);
    $broken = Service::factory()->create(['headers' => ['Bad Name' => 'x']]);
    $fine = Service::factory()->count(2)->create();

    $results = app(HttpProbe::class)->probeMany(Service::query()->orderBy('id')->get());

    expect($results)->toHaveCount(3)
        ->and($results[$broken->id]->statusCode)->toBeNull()
        ->and($results[$broken->id]->error)->toContain('header name')
        ->and($results[$fine[0]->id]->statusCode)->toBe(200)
        ->and($results[$fine[1]->id]->statusCode)->toBe(200);
});

it('identifies itself as a monitor', function () {
    Http::fake(['*' => Http::response('ok', 200)]);

    app(HttpProbe::class)->probe(Service::factory()->create());

    Http::assertSent(fn ($request) => $request->hasHeader('User-Agent', HttpProbe::USER_AGENT));
});

it('lets a service override the user agent', function () {
    Http::fake(['*' => Http::response('ok', 200)]);
    $service = Service::factory()->create(['headers' => ['user-agent' => 'custom/1']]);

    app(HttpProbe::class)->probe($service);

    Http::assertSent(fn ($request) => $request->header('User-Agent') === ['custom/1']);
});

it('encrypts header values at rest', function () {
    // The services table becomes a secret store the moment someone puts an Authorization
    // value here, so the raw row must not contain it.
    $service = Service::factory()->create([
        'headers' => ['Authorization' => 'Bearer probe-secret'],
    ]);

    $raw = DB::table('services')->where('id', $service->id)->value('headers');

    expect($raw)->not->toContain('probe-secret')
        ->and($service->fresh()->headers)->toBe(['Authorization' => 'Bearer probe-secret']);
});

it('refuses HEAD combined with expected content', function () {
    // A HEAD response has no body, so the assertion could never pass and the service
    // would sit permanently down for a reason nobody could see (STAT-40 vs STAT-22).
    $this->actingAs($this->user)
        ->post(route('services.store'), validPayload([
            'http_method' => 'HEAD',
            'expected_body' => 'Sign in',
        ]))
        ->assertSessionHasErrors('expected_body');

    expect(Service::count())->toBe(0);
});

it('allows HEAD with no expected content', function () {
    $this->actingAs($this->user)
        ->post(route('services.store'), validPayload([
            'http_method' => 'HEAD',
            'expected_body' => '',
        ]))
        ->assertSessionHasNoErrors();

    expect(Service::sole()->http_method)->toBe(HttpMethod::Head);
});

it('rejects a method that is not GET or HEAD', function () {
    // A check runs every minute forever, so it must be safe to repeat.
    foreach (['POST', 'DELETE', 'PUT'] as $method) {
        $this->actingAs($this->user)
            ->post(route('services.store'), validPayload(['http_method' => $method]))
            ->assertSessionHasErrors('http_method');
    }

    expect(Service::count())->toBe(0);
});

it('never renders header values back to the browser', function () {
    // Only the names travel: an Authorization token must not return to the client just
    // because someone opened the edit form.
    $service = Service::factory()->create([
        'headers' => ['Authorization' => 'Bearer probe-secret'],
    ]);

    $body = $this->actingAs($this->user)
        ->get(route('services.show', $service))
        ->assertOk()
        ->getContent();

    expect($body)->not->toContain('probe-secret')
        ->and($body)->toContain('Authorization');
});

it('keeps header values out of every public payload', function () {
    config()->set('services.status_endpoint.token', 'secret-token');

    Service::factory()->create([
        'is_active' => true,
        'is_public' => true,
        'last_checked_at' => now(),
        'headers' => ['Authorization' => 'Bearer probe-secret'],
    ]);

    expect($this->get(route('home'))->getContent())->not->toContain('probe-secret');
    expect(
        $this->getJson(route('api.status'), ['Authorization' => 'Bearer secret-token'])->getContent()
    )->not->toContain('probe-secret');
});
