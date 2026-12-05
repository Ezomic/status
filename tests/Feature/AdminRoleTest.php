<?php

declare(strict_types=1);

use App\Models\MaintenanceWindow;
use App\Models\Service;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    $this->member = User::factory()->create();
    $this->service = Service::factory()->create(['name' => 'Zero', 'url' => 'https://zero.example.test']);
});

it('starts a newly provisioned user without admin rights', function () {
    $user = User::query()->create(['name' => 'New', 'email' => 'new@example.com']);

    expect($user->refresh()->is_admin)->toBeFalse();
});

it('refuses every change to services and maintenance to a non-admin', function () {
    $window = MaintenanceWindow::factory()->create();
    $window->services()->attach($this->service);

    $this->actingAs($this->member)->post(route('services.store'), validPayload())->assertForbidden();
    $this->actingAs($this->member)->put(route('services.update', $this->service), validPayload(['url' => 'http://127.0.0.1:3306']))->assertForbidden();
    $this->actingAs($this->member)->delete(route('services.destroy', $this->service))->assertForbidden();
    $this->actingAs($this->member)->post(route('maintenance.store'), [
        'description' => 'Silence everything',
        'starts_at' => CarbonImmutable::now()->toDateTimeString(),
        'ends_at' => CarbonImmutable::now()->addYear()->toDateTimeString(),
        'service_ids' => [$this->service->id],
    ])->assertForbidden();
    $this->actingAs($this->member)->delete(route('maintenance.destroy', $window))->assertForbidden();

    expect(Service::count())->toBe(1)
        ->and($this->service->refresh()->url)->toBe('https://zero.example.test')
        ->and(MaintenanceWindow::count())->toBe(1);
});

it('still lets a non-admin read every page', function (string $route) {
    $parameters = $route === 'services.show' ? [$this->service] : [];

    $this->actingAs($this->member)->get(route($route, $parameters))->assertOk();
})->with(['dashboard', 'services.index', 'services.show', 'maintenance.index', 'incidents.index', 'reports.index']);

it('lets an admin change services', function () {
    $this->actingAs(User::factory()->admin()->create())
        ->delete(route('services.destroy', $this->service))
        ->assertRedirect();

    expect(Service::count())->toBe(0);
});

it('makes every user that exists at migration time an admin, and nobody after', function () {
    $migration = require database_path('migrations/2026_12_05_100000_add_is_admin_to_users.php');
    $migration->down();

    expect(Schema::hasColumn('users', 'is_admin'))->toBeFalse();

    $migration->up();

    DB::table('users')->insert(['name' => 'Later', 'email' => 'later@example.com', 'created_at' => now(), 'updated_at' => now()]);

    expect(DB::table('users')->where('id', $this->member->id)->value('is_admin'))->toEqual(true)
        ->and(DB::table('users')->where('email', 'later@example.com')->value('is_admin'))->toEqual(false);
});
