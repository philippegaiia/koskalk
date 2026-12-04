<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;

uses(RefreshDatabase::class);

it('lets only platform admins view the Pulse dashboard', function (): void {
    $admin = User::factory()->admin()->create();
    $member = User::factory()->create();

    expect(Gate::forUser($admin)->allows('viewPulse'))->toBeTrue()
        ->and(Gate::forUser($member)->allows('viewPulse'))->toBeFalse();
});

it('refuses the Pulse dashboard to guests and non-admin users', function (): void {
    $this->get(route('pulse'))->assertForbidden();

    $this->actingAs(User::factory()->create())
        ->get(route('pulse'))
        ->assertForbidden();
});
