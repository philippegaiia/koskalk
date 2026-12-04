<?php

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;

uses(RefreshDatabase::class);

it('lets only platform admins view the Pulse dashboard', function (): void {
    $admin = User::factory()->admin()->create();
    $member = User::factory()->create();

    expect(Gate::forUser($admin)->allows('viewPulse'))->toBeTrue()
        ->and(Gate::forUser($member)->allows('viewPulse'))->toBeFalse();
});

it('reads Pulse card results back from a serializing cache store', function (): void {
    $store = Cache::build(['driver' => 'array', 'serialize' => true]);
    $updatedAt = CarbonImmutable::createFromTimestamp(1_700_000_000);

    $store->put('pulse-card', [collect([(object) ['key' => 'GET /', 'updated_at' => $updatedAt]]), 1.5, '2026-12-04 06:12:28'], 60);

    [$rows] = $store->get('pulse-card');

    expect($rows)->toBeInstanceOf(Collection::class)
        ->and($rows->first()->key)->toBe('GET /')
        ->and($rows->first()->updated_at->equalTo($updatedAt))->toBeTrue();
});

it('keeps other classes out of cached values', function (): void {
    $store = Cache::build(['driver' => 'array', 'serialize' => true]);

    $store->put('foreign-object', new ArrayObject(['a' => 1]), 60);

    expect($store->get('foreign-object'))->toBeInstanceOf(__PHP_Incomplete_Class::class);
});

it('refuses the Pulse dashboard to guests and non-admin users', function (): void {
    $this->get(route('pulse'))->assertForbidden();

    $this->actingAs(User::factory()->create())
        ->get(route('pulse'))
        ->assertForbidden();
});
