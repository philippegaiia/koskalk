<?php

use App\Enums\FileExportType;
use App\Enums\FormulaShareStatus;
use App\Enums\OwnerType;
use App\Enums\WorkspaceClosureReviewOutcome;
use App\Filament\Pages\WorkspaceClosureReviews;
use App\Models\FileExport;
use App\Models\FormulaShare;
use App\Models\Ingredient;
use App\Models\MediaAsset;
use App\Models\ProductionBatch;
use App\Models\ProductionRun;
use App\Models\Recipe;
use App\Models\User;
use App\Models\UserEntitlement;
use App\Models\Workspace;
use App\Models\WorkspaceClosureReview;
use App\Services\WorkspaceClosureReviewQueue;
use App\Services\WorkspaceDeletionPreview;
use Filament\Actions\Testing\TestAction;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

it('lists lapsed paid workspaces for support outreach and flags closure review at day sixty', function (): void {
    $this->travelTo(now()->startOfSecond());
    $owner = User::factory()->create();
    $due = Workspace::factory()->for($owner, 'owner')->create();
    $outreach = Workspace::factory()->create();
    $renewed = Workspace::factory()->create();
    $free = Workspace::factory()->create();

    foreach ([$due, $outreach, $renewed] as $workspace) {
        UserEntitlement::factory()->create([
            'user_id' => $workspace->owner_user_id,
            'source' => 'paddle',
            'status' => 'ended',
            'starts_at' => now()->subYear(),
            'ends_at' => $workspace->is($outreach) ? now()->subDays(60)->addSecond() : now()->subDays(60),
        ]);
    }

    UserEntitlement::factory()->create(['user_id' => $renewed->owner_user_id, 'source' => 'creem']);
    $this->actingAs(User::factory()->admin()->create(['active_workspace_id' => $free->id]));

    Livewire::test(WorkspaceClosureReviews::class)
        ->assertCanSeeTableRecords([$due, $outreach])
        ->assertCanNotSeeTableRecords([$renewed, $free])
        ->assertSee($owner->email)
        ->filterTable('due_for_review')
        ->assertCanSeeTableRecords([$due])
        ->assertCanNotSeeTableRecords([$outreach])
        ->filterTable('due_for_review', false)
        ->assertCanSeeTableRecords([$outreach])
        ->assertCanNotSeeTableRecords([$due]);
});

it('keeps the workspace closure queue private to application admins', function (): void {
    $this->actingAs(User::factory()->create())
        ->get(WorkspaceClosureReviews::getUrl(panel: 'admin'))
        ->assertForbidden();
});

it('records manual outreach and a closure recommendation without emailing or deleting the workspace', function (): void {
    Mail::fake();
    $this->travelTo(now()->startOfSecond());
    $admin = User::factory()->admin()->create();
    $workspace = Workspace::factory()->create();
    $entitlement = UserEntitlement::factory()->create([
        'user_id' => $workspace->owner_user_id,
        'source' => 'creem',
        'status' => 'ended',
        'starts_at' => now()->subYear(),
        'ends_at' => now()->subDays(59),
    ]);
    $this->actingAs($admin);

    $action = TestAction::make('recordReview')->table($workspace);
    Livewire::test(WorkspaceClosureReviews::class)
        ->callAction($action, data: [
            'outcome' => 'follow_up',
            'last_contacted_on' => today()->toDateString(),
            'follow_up_on' => today()->addDays(3)->toDateString(),
            'notes' => 'Owner asked for a callback on Friday.',
        ])
        ->assertHasNoFormErrors()
        ->assertSee('Follow-up planned');

    $this->assertDatabaseHas('workspace_closure_reviews', [
        'workspace_id' => $workspace->id,
        'reviewed_by_user_id' => $admin->id,
        'outcome' => 'follow_up',
        'notes' => 'Owner asked for a callback on Friday.',
    ]);
    $review = WorkspaceClosureReview::query()->sole();
    expect($review->last_contacted_on->toDateString())->toBe(today()->toDateString())
        ->and($review->follow_up_on->toDateString())->toBe(today()->addDays(3)->toDateString());

    Livewire::test(WorkspaceClosureReviews::class)
        ->callAction($action, data: ['outcome' => 'recommend_closure'])
        ->assertHasFormErrors(['outcome']);

    $this->travelTo($entitlement->ends_at->copy()->addDays(60));
    Livewire::test(WorkspaceClosureReviews::class)
        ->callAction($action, data: ['outcome' => 'recommend_closure', 'follow_up_on' => null])
        ->assertHasNoFormErrors()
        ->assertSee('Closure recommended');

    $this->assertDatabaseCount('workspace_closure_reviews', 1);
    $this->assertModelExists($workspace);
    Mail::assertNothingOutgoing();
});

it('does not carry a previous lapse review into the next lapse after the owner reactivates', function (): void {
    $this->travelTo(now()->startOfSecond());
    $workspace = Workspace::factory()->create();
    $entitlement = UserEntitlement::factory()->create([
        'user_id' => $workspace->owner_user_id,
        'source' => 'paddle',
        'starts_at' => now()->subYear(),
        'ends_at' => now()->subDays(62),
        'status' => 'ended',
    ]);
    $this->actingAs(User::factory()->admin()->create());

    $action = TestAction::make('recordReview')->table($workspace);
    Livewire::test(WorkspaceClosureReviews::class)
        ->callAction($action, data: ['outcome' => 'recommend_closure', 'notes' => 'Previous lapse.'])
        ->assertHasNoFormErrors();
    $stalePage = Livewire::test(WorkspaceClosureReviews::class)->mountAction($action);

    $entitlement->update(['status' => 'active', 'ends_at' => null]);
    Livewire::test(WorkspaceClosureReviews::class)->assertCanNotSeeTableRecords([$workspace]);

    $entitlement->update(['status' => 'ended', 'ends_at' => now()->subDay()]);
    $stalePage->callMountedAction()->assertHasFormErrors(['outcome']);
    Livewire::test(WorkspaceClosureReviews::class)
        ->assertCanSeeTableRecords([$workspace])
        ->assertDontSee('Closure recommended');

    $this->assertDatabaseCount('workspace_closure_reviews', 1);
});

it('previews only the lapsed workspace and shows unfinished work and accepted copies before deletion', function (): void {
    $this->travelTo(now()->startOfSecond());
    $admin = User::factory()->admin()->create();
    $workspace = Workspace::factory()->create();
    $other = Workspace::factory()->create();
    $entitlement = UserEntitlement::factory()->create([
        'user_id' => $workspace->owner_user_id,
        'source' => 'paddle',
        'status' => 'ended',
        'starts_at' => now()->subYear(),
        'ends_at' => now()->subDays(60),
    ]);

    $run = ProductionRun::factory()->for($workspace)->create();
    $batch = ProductionBatch::factory()->create(['workspace_id' => $workspace->id, 'recipe_id' => $run->recipe_id, 'recipe_version_id' => $run->recipe_version_id]);
    Ingredient::factory()->for($workspace)->create();
    Ingredient::factory()->create();
    Ingredient::factory()->create([
        'workspace_id' => null,
        'owner_type' => OwnerType::Workspace,
        'owner_id' => $workspace->id,
    ]);
    $media = MediaAsset::factory()->for($workspace)->create();
    MediaAsset::factory()->for($other)->create();
    $export = FileExport::factory()->create(['workspace_id' => $workspace->id, 'type' => FileExportType::WorkspaceArchive]);
    FileExport::factory()->create(['workspace_id' => $workspace->id, 'expires_at' => now()]);
    FileExport::factory()->create(['workspace_id' => $other->id]);

    $outsideFormula = Recipe::factory()->for($other)->create();
    $accepted = FormulaShare::factory()->create([
        'source_workspace_id' => $workspace->id,
        'recipient_workspace_id' => $other->id,
        'accepted_recipe_id' => $outsideFormula->id,
        'accepted_at' => now()->subWeek(),
        'status' => FormulaShareStatus::Accepted,
    ]);
    $pending = FormulaShare::factory()->create([
        'source_workspace_id' => $other->id,
        'recipient_workspace_id' => $workspace->id,
    ]);
    FormulaShare::factory()->create([
        'source_workspace_id' => $workspace->id,
        'recipient_workspace_id' => $other->id,
        'expires_at' => now(),
    ]);

    $preview = app(WorkspaceDeletionPreview::class)->for($admin, $workspace->id);
    expect($preview['records']['production_runs'])->toBe(1)
        ->and($preview['records']['ingredients'])->toBe(1)
        ->and($preview['records']['media_assets'])->toBe(1)
        ->and($preview['open_exports'])->toBe(2)
        ->and($preview['open_uploads'])->toBe(1)
        ->and($preview['open_shares'])->toBe(1)
        ->and($preview['legacy_ingredients'])->toBe(1)
        ->and($preview['accepted_outgoing_copies'])->toBe(1);

    $this->actingAs($admin);
    Livewire::test(WorkspaceClosureReviews::class)
        ->mountAction(TestAction::make('previewDeletion')->table($workspace))
        ->assertMountedActionModalSee('Workspace records')
        ->assertMountedActionModalSee('Support review pending')
        ->assertMountedActionModalSee('Open export jobs')
        ->assertMountedActionModalSee('Recorded recipe batches are included in permanent deletion.')
        ->assertMountedActionModalSee('Accepted copies in other workspaces')
        ->callMountedAction();

    $this->assertModelExists($run);
    $this->assertModelExists($batch);
    $this->assertModelExists($media);
    $this->assertModelExists($export);
    $this->assertModelExists($accepted);
    $this->assertModelExists($pending);
    $this->assertModelExists($outsideFormula);
    $this->assertDatabaseCount('workspace_closure_reviews', 0);

    $entitlement->update(['status' => 'active', 'ends_at' => null]);

    expect(fn () => app(WorkspaceDeletionPreview::class)->for($admin, $workspace->id))
        ->toThrow(ModelNotFoundException::class);
});

it('records confirmed deletion approval for the current lapse and revokes it on a retention hold', function (): void {
    $this->travelTo(now()->startOfSecond());
    $admin = User::factory()->admin()->create();
    $workspace = Workspace::factory()->create();
    UserEntitlement::factory()->create([
        'user_id' => $workspace->owner_user_id,
        'source' => 'paddle',
        'status' => 'ended',
        'starts_at' => now()->subYear(),
        'ends_at' => now()->subDays(60),
    ]);
    $this->actingAs($admin);

    $approve = TestAction::make('approveDeletion')->table($workspace);
    $review = TestAction::make('recordReview')->table($workspace);
    $hold = TestAction::make('editRetentionHold')->table($workspace);
    Livewire::test(WorkspaceClosureReviews::class)
        ->assertActionHidden($approve)
        ->callAction($review, data: ['outcome' => 'recommend_closure'])
        ->assertHasNoFormErrors()
        ->callAction($approve, data: ['confirmation' => 'Wrong workspace', 'exports_resolved' => true])
        ->assertHasFormErrors(['confirmation']);

    Livewire::test(WorkspaceClosureReviews::class)
        ->callAction($approve, data: ['confirmation' => $workspace->name, 'exports_resolved' => false])
        ->assertHasFormErrors(['exports_resolved']);

    $page = Livewire::test(WorkspaceClosureReviews::class)
        ->callAction($approve, data: ['confirmation' => $workspace->name, 'exports_resolved' => true])
        ->assertHasNoFormErrors();

    $this->assertDatabaseHas('workspace_closure_reviews', [
        'workspace_id' => $workspace->id,
        'deletion_approved_by_user_id' => $admin->id,
        'deletion_approved_at' => now()->toDateTimeString(),
    ]);

    $page->callAction($hold, data: ['reason' => 'Records requested for a dispute.'])
        ->assertHasNoFormErrors()
        ->assertActionHidden($approve);

    $this->assertDatabaseHas('workspace_retention_holds', [
        'workspace_id' => $workspace->id,
        'held_by_user_id' => $admin->id,
        'reason' => 'Records requested for a dispute.',
    ]);
    expect(fn () => DB::transaction(fn () => DB::table('workspaces')->where('id', $workspace->id)->delete()))
        ->toThrow(QueryException::class);

    $this->assertDatabaseHas('workspace_closure_reviews', [
        'workspace_id' => $workspace->id,
        'deletion_approved_at' => null,
        'deletion_approved_by_user_id' => null,
    ]);

    $page->callAction(TestAction::make('releaseRetentionHold')->table($workspace))
        ->assertHasNoFormErrors()
        ->assertActionVisible($approve)
        ->callAction($approve, data: ['confirmation' => $workspace->name, 'exports_resolved' => true])
        ->assertHasNoFormErrors()
        ->callAction($review, data: ['outcome' => 'follow_up'])
        ->assertHasNoFormErrors()
        ->assertActionHidden($approve);

    $this->assertDatabaseMissing('workspace_retention_holds', ['workspace_id' => $workspace->id]);
    $this->assertDatabaseHas('workspace_closure_reviews', [
        'workspace_id' => $workspace->id,
        'outcome' => WorkspaceClosureReviewOutcome::FollowUp->value,
        'deletion_approved_at' => null,
        'deletion_approved_by_user_id' => null,
    ]);
    $this->assertModelExists($workspace);
});

it('rechecks export jobs, retention holds, and reactivation when approval is submitted', function (): void {
    $this->travelTo(now()->startOfSecond());
    $admin = User::factory()->admin()->create();
    $workspace = Workspace::factory()->create();
    $entitlement = UserEntitlement::factory()->create([
        'user_id' => $workspace->owner_user_id,
        'source' => 'paddle',
        'status' => 'ended',
        'starts_at' => now()->subYear(),
        'ends_at' => now()->subDays(61),
    ]);
    $period = [
        'workspace_id' => $workspace->id,
        'owner_user_id' => $workspace->owner_user_id,
        'paid_access_ended_at' => $entitlement->ends_at->toDateTimeString(),
    ];
    $queue = app(WorkspaceClosureReviewQueue::class);
    $queue->record($admin, $period, ['outcome' => WorkspaceClosureReviewOutcome::RecommendClosure]);

    $export = FileExport::factory()->create(['workspace_id' => $workspace->id]);
    $approve = fn () => $queue->approveDeletion($admin, $period, $workspace->name, true);

    expect($approve)->toThrow(ValidationException::class, 'export jobs');
    $export->update(['status' => 'processing', 'expires_at' => now()]);
    expect($approve)->toThrow(ValidationException::class, 'export jobs');
    $export->update(['status' => 'ready']);

    $queue->editRetentionHold($admin, $workspace->id, 'Pending records review.');
    expect($approve)->toThrow(ValidationException::class, 'retention hold');

    $entitlement->update(['status' => 'active', 'ends_at' => null]);
    expect($approve)->toThrow(ValidationException::class, 'paid access or ownership changed');

    $entitlement->update(['status' => 'ended', 'ends_at' => now()->subDays(60)]);
    $period['paid_access_ended_at'] = $entitlement->ends_at->toDateTimeString();
    $queue->record($admin, $period, ['outcome' => WorkspaceClosureReviewOutcome::RecommendClosure]);
    expect(fn () => $queue->approveDeletion($admin, $period, $workspace->name, true))
        ->toThrow(ValidationException::class, 'retention hold');

    $this->assertModelExists($workspace);
});
