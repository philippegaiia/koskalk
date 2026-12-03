<?php

use App\Enums\WorkspaceMemberRole;
use App\Models\ProductionRun;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\ProductionEditingFixture;

uses(RefreshDatabase::class);

it('returns compact editing status and rejects production from another workspace', function (): void {
    $fixture = ProductionEditingFixture::create();
    $run = ProductionRun::factory()->for($fixture->workspace)->create();
    $other = ProductionRun::factory()->for(Workspace::factory())->create();
    $payload = [
        'workspace' => $fixture->workspace->public_id,
        'production_ids' => [$run->public_id],
        'token' => (string) Str::uuid(),
    ];

    $this->actingAs($fixture->owner)->postJson(route('production-bench.production.editing.poll'), $payload)
        ->assertOk()
        ->assertJsonPath('status', 'available')
        ->assertJsonPath("productions.{$run->id}.revision", (int) $run->edit_revision)
        ->assertJsonMissingPath("productions.{$run->id}.label")
        ->assertJsonMissingPath('release_url');
    $this->assertDatabaseCount('production_edit_leases', 0);

    $payload['production_ids'][] = $other->public_id;
    $this->postJson(route('production-bench.production.editing.poll'), $payload)->assertNotFound();

    $payload['workspace'] = $other->workspace->public_id;
    $this->postJson(route('production-bench.production.editing.poll'), $payload)->assertForbidden();
});

it('refuses a poll from a member whose access was removed', function (): void {
    $fixture = ProductionEditingFixture::create();
    $run = ProductionRun::factory()->for($fixture->workspace)->create();
    $member = User::factory()->create(['active_workspace_id' => $fixture->workspace->id]);
    $membership = WorkspaceMember::factory()->for($fixture->workspace)->for($member)->create(['role' => WorkspaceMemberRole::Editor]);
    $payload = [
        'workspace' => $fixture->workspace->public_id,
        'production_ids' => [$run->public_id],
        'token' => (string) Str::uuid(),
    ];
    $this->actingAs($member)->postJson(route('production-bench.production.editing.poll'), $payload)->assertOk();

    $membership->delete();

    $this->postJson(route('production-bench.production.editing.poll'), $payload)->assertForbidden();
});
