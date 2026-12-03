<?php

use App\Jobs\GenerateFileExport;
use App\Models\FileExport;
use App\Models\Ingredient;
use App\Models\MediaAsset;
use App\Models\Plan;
use App\Models\ProductionRun;
use App\Models\Recipe;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceClosureReview;
use App\Models\WorkspaceProductionEntitlement;
use App\Services\WorkspaceAuthorization;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Paddle\Events\SubscriptionCanceled;
use Laravel\Paddle\Events\SubscriptionCreated;
use Laravel\Paddle\Events\SubscriptionUpdated;
use Laravel\Paddle\Subscription;

uses(RefreshDatabase::class);

it('allows viewing and printing but denies writes for sixty days after paid access ends', function (): void {
    $this->travelTo(now()->startOfSecond());
    [$owner, $workspace, $entitlement] = workspaceRetrievalFixture();
    $run = ProductionRun::factory()->for($workspace)->create();
    WorkspaceProductionEntitlement::factory()->for($workspace)->create();
    $authorization = app(WorkspaceAuthorization::class);

    $this->actingAs($owner)->get(route('dashboard'))->assertOk();
    expect($authorization->canEdit($owner, $workspace->id))->toBeTrue();

    $this->travelTo($entitlement->ends_at->copy()->addDays(59));
    $this->get(route('dashboard'))->assertRedirect('/dashboard/workspace-retrieval');
    $this->get('/dashboard/workspace-retrieval')->assertOk()->assertSee('Download workspace data');
    $this->get(route('production-bench.production.print', [
        'productionRun' => $run->public_id,
        'workspace' => $workspace->public_id,
    ]))->assertOk();
    $this->delete(route('recipes.destroy', $run->recipe->public_id))->assertForbidden();
    expect($authorization->canView($owner, $workspace->id))->toBeTrue()
        ->and($authorization->canEdit($owner, $workspace->id))->toBeFalse();

    $this->travelTo($entitlement->ends_at->copy()->addDays(60));
    $this->get('/dashboard/workspace-retrieval')->assertGone();
    $this->get(route('production-bench.production.print', [
        'productionRun' => $run->public_id,
        'workspace' => $workspace->public_id,
    ]))->assertGone();
    $this->get(route('account'))->assertOk();
});

it('restores writes and keeps the same workspace records when paid access resumes', function (): void {
    [$owner, $workspace, $entitlement] = workspaceRetrievalFixture();
    $run = ProductionRun::factory()->for($workspace)->create();

    $this->travelTo($entitlement->ends_at->copy()->addDay());
    $this->actingAs($owner)->get(route('dashboard'))->assertRedirect('/dashboard/workspace-retrieval');

    $subscription = workspaceRetrievalSubscription($owner, 'active');
    event(new SubscriptionCreated($owner, $subscription, []));

    $this->get(route('dashboard'))->assertOk();
    expect(app(WorkspaceAuthorization::class)->canEdit($owner, $workspace->id))->toBeTrue();
    $this->assertModelExists($run);
});

it('preserves paid writes on a payment retry and starts retrieval at the effective cancellation time', function (): void {
    [$owner, $workspace, $entitlement] = workspaceRetrievalFixture();
    $entitlement->update(['ends_at' => null]);
    $subscription = workspaceRetrievalSubscription($owner, 'past_due');
    event(new SubscriptionUpdated($subscription, []));
    expect(app(WorkspaceAuthorization::class)->canEdit($owner, $workspace->id))->toBeTrue();

    $canceledAt = now()->subDays(3)->startOfSecond();
    $subscription->update(['status' => 'canceled', 'ends_at' => $canceledAt]);
    event(new SubscriptionCanceled($subscription->refresh(), []));
    expect($entitlement->fresh()->ends_at->equalTo($canceledAt))->toBeTrue();

    $this->travel(2)->days();
    event(new SubscriptionCanceled($subscription->refresh(), []));
    expect($entitlement->fresh()->ends_at->equalTo($canceledAt))->toBeTrue();
});

it('rejects an open Livewire session when its workspace becomes read only', function (): void {
    [$owner, $workspace, $entitlement] = workspaceRetrievalFixture();
    $page = $this->actingAs($owner)->get(route('recipes.index'))->assertOk();
    $html = HTMLDocument::createFromString($page->getContent(), LIBXML_NOERROR);
    $snapshot = $html->querySelector('[wire\\:snapshot]')->getAttribute('wire:snapshot');
    $body = ['components' => [['snapshot' => $snapshot, 'updates' => [], 'calls' => [['path' => '', 'method' => '$refresh', 'params' => []]]]]];

    $this->postJson(route('default-livewire.update'), $body, ['X-Livewire' => 'true'])->assertOk();

    $this->travelTo($entitlement->ends_at->copy()->addDay());
    $this->postJson(route('default-livewire.update'), $body, ['X-Livewire' => 'true'])->assertForbidden();
    expect(app(WorkspaceAuthorization::class)->canEdit($owner, $workspace->id))->toBeFalse();
});

it('exports workspace data privately without rows from another workspace or the platform catalog', function (): void {
    Queue::fake();
    Storage::fake('local');
    config(['exports.disk' => 'local', 'media.user_disk' => 'local']);
    [$owner, $workspace, $entitlement] = workspaceRetrievalFixture();
    $run = ProductionRun::factory()->for($workspace)->create();
    $ingredient = Ingredient::factory()->for($workspace)->create(['display_name' => 'Workspace ingredient']);
    $imagePath = 'ingredients/'.$ingredient->public_id.'/featured/record.webp';
    $ingredient->update(['featured_image_path' => $imagePath]);
    Storage::disk('local')->put($imagePath, 'workspace attachment');
    $pdf = "%PDF-1.4\n%%EOF";
    $document = MediaAsset::factory()->for($workspace)->pdf()->ready()->create();
    $document->addMediaFromString($pdf)->usingFileName('production-document.pdf')->toMediaCollection('document', 'local');
    Ingredient::factory()->for(Workspace::factory())->create(['display_name' => 'Other workspace ingredient']);
    Ingredient::factory()->create(['display_name' => 'Platform catalog ingredient']);
    WorkspaceClosureReview::factory()->create([
        'workspace_id' => $workspace->id,
        'paid_access_ended_at' => $entitlement->ends_at,
        'notes' => 'Internal support follow-up',
    ]);

    $this->travelTo($entitlement->ends_at->copy()->addDays(60)->subHour());
    $this->actingAs($owner)->post('/dashboard/workspace-retrieval/exports', [
        'workspace' => $workspace->public_id,
    ])->assertRedirect('/dashboard/workspace-retrieval');
    $export = FileExport::query()->sole();
    app()->call([new GenerateFileExport($export->id), 'handle']);
    $export->refresh();

    $this->get(route('file-exports.download', $export))->assertDownload();
    $archive = new ZipArchive;
    expect($archive->open(Storage::disk('local')->path($export->path)))->toBeTrue();
    try {
        expect($archive->getFromName('data/ingredients.jsonl'))
            ->toContain($ingredient->display_name)
            ->not->toContain('Other workspace ingredient')
            ->not->toContain('Platform catalog ingredient');
        expect($archive->getFromName('data/production_runs.jsonl'))->toContain($run->public_id);
        expect($archive->getFromName('data/recipes.jsonl'))
            ->toContain(Recipe::withoutGlobalScopes()->findOrFail($run->recipe_id)->public_id);
        expect($archive->getFromName('data/users.jsonl'))->toBeFalse();
        expect($archive->getFromName('data/workspace_closure_reviews.jsonl'))->toBeFalse();
        expect($archive->getFromName('attachments/legacy/'.$imagePath))->toBe('workspace attachment');
        expect($archive->getFromName('attachments/library/'.$document->public_id.'.pdf'))->toBe($pdf);
    } finally {
        $archive->close();
    }

    $this->actingAs(User::factory()->create())->get(route('file-exports.download', $export))->assertNotFound();

    $this->travelTo($entitlement->ends_at->copy()->addDays(60));
    $this->actingAs($owner)->get(route('file-exports.download', $export))->assertGone();
});

function workspaceRetrievalFixture(): array
{
    $owner = User::factory()->create();
    $workspace = Workspace::factory()->for($owner, 'owner')->create();
    $owner->forceFill(['active_workspace_id' => $workspace->id])->save();
    $plan = Plan::factory()->billable('pri_retrieval', 'pro_retrieval')->create();
    $entitlement = $owner->entitlements()->create([
        'plan_id' => $plan->id,
        'source' => 'paddle',
        'status' => 'active',
        'starts_at' => now()->subMonth(),
        'ends_at' => now()->addDay(),
    ]);

    return [$owner, $workspace, $entitlement];
}

function workspaceRetrievalSubscription(User $owner, string $status): Subscription
{
    $subscription = $owner->subscriptions()->create([
        'type' => 'default',
        'paddle_id' => 'sub_'.Str::random(20),
        'status' => $status,
    ]);
    $subscription->items()->create([
        'product_id' => 'pro_retrieval',
        'price_id' => 'pri_retrieval',
        'status' => $status,
        'quantity' => 1,
    ]);

    return $subscription;
}
