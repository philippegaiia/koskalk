<?php

use App\Enums\FormulaShareStatus;
use App\Enums\WorkspaceClosureReviewOutcome;
use App\Filament\Pages\WorkspaceClosureReviews;
use App\Filament\Pages\WorkspacePurgeHistory;
use App\Models\FileExport;
use App\Models\FormulaShare;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptLine;
use App\Models\Ingredient;
use App\Models\MediaAsset;
use App\Models\ProductionBatch;
use App\Models\ProductionRequirement;
use App\Models\ProductionRun;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\Recipe;
use App\Models\StockLot;
use App\Models\StockMovement;
use App\Models\StockReservation;
use App\Models\Supplier;
use App\Models\SupplierListing;
use App\Models\User;
use App\Models\UserEntitlement;
use App\Models\Workspace;
use App\Services\WorkspaceClosureReviewQueue;
use App\Services\WorkspacePurge;
use Filament\Actions\Testing\TestAction;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\FormulaSharePostgresDatabase;

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        $this->markTestSkipped('Permanent workspace purge requires disposable PostgreSQL.');
    }

    FormulaSharePostgresDatabase::reset();
    $this->artisan('migrate')->assertSuccessful();
    config([
        'media.asset_disk' => 'purge-rehearsal',
        'filesystems.disks.purge-rehearsal' => ['driver' => 'local'],
        'workspace-purge.enabled' => true,
    ]);
});

afterEach(function (): void {
    if (DB::getDriverName() === 'pgsql') {
        FormulaSharePostgresDatabase::reset();
        RefreshDatabaseState::$migrated = false;
    }
});

function approveWorkspacePurge(Workspace $workspace, User $operator): array
{
    $entitlement = UserEntitlement::factory()->create([
        'user_id' => $workspace->owner_user_id,
        'source' => 'paddle',
        'status' => 'ended',
        'starts_at' => now()->subYear(),
        'ends_at' => now()->subDays(61)->startOfSecond(),
    ]);
    $period = [
        'workspace_id' => $workspace->id,
        'owner_user_id' => $workspace->owner_user_id,
        'paid_access_ended_at' => $entitlement->ends_at->toDateTimeString(),
    ];
    $reviews = app(WorkspaceClosureReviewQueue::class);
    $reviews->record($operator, $period, ['outcome' => WorkspaceClosureReviewOutcome::RecommendClosure]);
    $reviews->approveDeletion($operator, $period, $workspace->name, true);

    return [$period, $entitlement];
}

it('commits database deletion and retries failed file cleanup while preserving the recipient copy', function (): void {
    $operator = User::factory()->admin()->create();
    $approver = User::factory()->admin()->create();
    $source = Workspace::factory()->create();
    $owner = $source->owner;
    $recipient = Workspace::factory()->create();
    $copy = Recipe::factory()->for($recipient)->create();
    $run = ProductionRun::factory()->for($source)->create();
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($run->recipe_id);
    $ingredient = Ingredient::factory()->for($source)->create();
    $batch = ProductionBatch::factory()->create([
        'workspace_id' => $source->id, 'recipe_id' => $run->recipe_id, 'recipe_version_id' => $run->recipe_version_id,
    ]);
    $supplier = Supplier::factory()->for($source)->create();
    $order = PurchaseOrder::factory()->for($source)->for($supplier)->create();
    $receipt = GoodsReceipt::factory()->for($order)->create();
    $listing = SupplierListing::factory()->for($source)->for($supplier)->for($ingredient)->create();
    $orderLine = PurchaseOrderLine::factory()->for($order)->for($listing, 'supplierListing')->for($ingredient)->create();
    $receiptLine = GoodsReceiptLine::factory()->for($receipt)->for($orderLine)->for($listing, 'supplierListing')->create();
    $lot = $receiptLine->stockLot;
    $movement = StockMovement::factory()->for($lot, 'stockLot')->create();
    $reversal = StockMovement::factory()->for($lot, 'stockLot')->create([
        'reversal_of_stock_movement_id' => $movement->id, 'quantity_delta' => '-1000',
    ]);
    $share = FormulaShare::factory()->create([
        'source_workspace_id' => $source->id, 'recipient_workspace_id' => $recipient->id,
        'source_recipe_id' => $recipe->id, 'source_version_id' => $run->recipe_version_id,
        'accepted_recipe_id' => $copy->id, 'accepted_at' => now(), 'status' => FormulaShareStatus::Accepted,
    ]);
    $disk = Storage::fake('purge-rehearsal');
    $asset = MediaAsset::factory()->for($source)->pdf()->ready()->create();
    $media = $asset->addMediaFromString("%PDF-1.4\n%%EOF")->usingFileName('evidence.pdf')->toMediaCollection('document', 'purge-rehearsal');
    $path = $media->getPathRelativeToRoot();
    $export = FileExport::factory()->create(['workspace_id' => $source->id, 'disk' => 'purge-rehearsal', 'status' => 'ready']);
    $export->update(['path' => "exports/{$export->public_id}/download.csv"]);
    $disk->put($export->path, 'synthetic data');
    [$period] = approveWorkspacePurge($source, $approver);
    $this->actingAs($operator);
    $action = TestAction::make('permanentlyDelete')->table($source);
    config(['workspace-purge.enabled' => false]);
    Livewire::test(WorkspaceClosureReviews::class)->assertActionHidden($action);
    expect(fn () => app(WorkspacePurge::class)->permanentlyDelete($operator, $period, $source->public_id))
        ->toThrow(DomainException::class, 'Permanent workspace deletion is disabled');
    config(['workspace-purge.enabled' => true]);
    Livewire::test(WorkspaceClosureReviews::class)
        ->mountAction($action)
        ->assertMountedActionModalSee('Workspace records')
        ->assertMountedActionModalSee($source->public_id)
        ->fillForm(['confirmation' => $recipient->public_id])
        ->callMountedAction()
        ->assertHasFormErrors(['confirmation']);
    $this->assertModelExists($source);
    $this->assertDatabaseCount('workspace_purges', 0);

    Livewire::test(WorkspaceClosureReviews::class)
        ->callAction($action, data: ['confirmation' => $source->public_id])
        ->assertHasNoFormErrors()
        ->assertNotified('Workspace permanently deleted')
        ->assertCanNotSeeTableRecords([$source]);

    foreach ([$source, $recipe, $run, $batch, $ingredient, $supplier, $order, $receipt, $receiptLine, $orderLine, $listing, $lot, $movement, $reversal, $media] as $record) {
        $this->assertModelMissing($record);
    }
    foreach ([$owner, $recipient, $copy] as $record) {
        $this->assertModelExists($record);
    }
    expect($share->fresh()->source_workspace_id)->toBeNull()
        ->and($share->fresh()->source_recipe_id)->toBeNull()
        ->and($share->fresh()->source_version_id)->toBeNull()
        ->and($share->fresh()->accepted_recipe_id)->toBe($copy->id);
    $disk->assertExists($path);
    $this->assertDatabaseHas('workspace_purges', [
        'workspace_id' => $source->id, 'workspace_public_id' => $source->public_id,
        'approved_by_user_id' => $approver->id, 'purged_by_user_id' => $operator->id,
        'files_queued' => 2, 'file_cleanup_completed_at' => null,
    ]);
    Livewire::test(WorkspacePurgeHistory::class)->assertSee($source->public_id)->assertSee('Pending');

    $denied = Mockery::mock(FilesystemAdapter::class);
    $denied->shouldReceive('delete')->once()->with($path)->andThrow(new RuntimeException('Simulated storage denial'));
    $denied->shouldReceive('delete')->once()->with($export->path)->andReturnUsing(fn (): bool => $disk->delete($export->path));
    Storage::set('purge-rehearsal', $denied);
    $this->artisan('workspaces:process-file-deletions')->assertFailed();
    $disk->assertMissing($export->path);
    $this->assertDatabaseCount('workspace_file_deletions', 1);
    $this->assertDatabaseHas('workspace_file_deletions', ['workspace_id' => $source->id, 'path' => $path, 'attempts' => 1]);
    $this->assertDatabaseHas('workspace_purges', ['workspace_id' => $source->id, 'file_cleanup_completed_at' => null]);

    Storage::set('purge-rehearsal', $disk);
    $this->travel(6)->minutes();
    $this->artisan('workspaces:process-file-deletions')->assertSuccessful();
    $disk->assertMissing($path);
    $this->assertDatabaseCount('workspace_file_deletions', 0);
    Livewire::test(WorkspacePurgeHistory::class)->assertSee($source->public_id)->assertSee('Complete')->assertDontSee('Pending');
    $this->actingAs($owner)->get(WorkspacePurgeHistory::getUrl(panel: 'admin'))->assertForbidden();
});

it('preserves rows and files when the purge transaction rolls back or another workspace references a record', function (): void {
    $operator = User::factory()->admin()->create();
    $source = Workspace::factory()->create();
    $ingredient = Ingredient::factory()->for($source)->create();
    $other = Workspace::factory()->create();
    $disk = Storage::fake('purge-rehearsal');
    $asset = MediaAsset::factory()->for($source)->pdf()->ready()->create();
    $media = $asset->addMediaFromString("%PDF-1.4\n%%EOF")->usingFileName('evidence.pdf')->toMediaCollection('document', 'purge-rehearsal');
    $disk->assertExists($media->getPathRelativeToRoot());
    [$period] = approveWorkspacePurge($source, $operator);
    $purge = fn () => app(WorkspacePurge::class)->permanentlyDelete($operator, $period, $source->public_id);

    expect(fn () => DB::transaction(function () use ($purge): void {
        $purge();

        throw new RuntimeException('Interrupt before commit');
    }))->toThrow(RuntimeException::class, 'Interrupt before commit');
    $this->assertModelExists($source);
    $this->assertModelExists($media);
    $this->assertDatabaseCount('workspace_file_deletions', 0);
    $this->assertDatabaseCount('workspace_purges', 0);
    $disk->assertExists($media->getPathRelativeToRoot());

    $outside = Recipe::factory()->for($other)->create(['output_ingredient_id' => $ingredient->id]);
    expect($purge)->toThrow(DomainException::class, 'A surviving recipes record references the closing workspace');
    $this->assertModelExists($outside);
    $this->assertModelExists($source);
    $this->assertDatabaseCount('workspace_file_deletions', 0);
});

it('blocks execution with pending shares, active reservations, or a surviving movement source', function (): void {
    $operator = User::factory()->admin()->create();
    $source = Workspace::factory()->create();
    $other = Workspace::factory()->create();
    [$period] = approveWorkspacePurge($source, $operator);
    $delete = fn () => app(WorkspacePurge::class)->permanentlyDelete($operator, $period, $source->public_id);
    $share = FormulaShare::factory()->create([
        'source_workspace_id' => $source->id,
        'recipient_workspace_id' => $other->id,
    ]);

    expect($delete)->toThrow(DomainException::class, 'pending formula shares');
    $this->travelTo($share->expires_at->addMinute());

    $run = ProductionRun::factory()->for($source)->create();
    $requirement = ProductionRequirement::factory()->for($run, 'productionRun')->create();
    $lot = StockLot::factory()->for($source)->create(['ingredient_id' => $requirement->ingredient_id]);
    $reservation = StockReservation::factory()->create([
        'workspace_id' => $source->id, 'production_run_id' => $run->id,
        'production_requirement_id' => $requirement->id, 'stock_lot_id' => $lot->id,
    ]);
    expect($delete)->toThrow(DomainException::class, 'active stock reservations');
    $reservation->update(['status' => 'cancelled', 'cancelled_at' => now()]);

    $otherLot = StockLot::factory()->for($other)->create();
    $movement = StockMovement::factory()->for($otherLot, 'stockLot')->create([
        'source_type' => $run->getMorphClass(), 'source_id' => $run->id,
    ]);
    expect($delete)->toThrow(DomainException::class, 'A surviving stock movement references');
    $this->assertModelExists($source);
    $this->assertModelExists($movement);
    $this->assertDatabaseCount('workspace_file_deletions', 0);
    $this->assertDatabaseCount('workspace_purges', 0);
});

it('rechecks authority, confirmation, exports, holds, and reactivation at execution', function (): void {
    $operator = User::factory()->admin()->create();
    $source = Workspace::factory()->create();
    [$period, $entitlement] = approveWorkspacePurge($source, $operator);
    $purge = app(WorkspacePurge::class);
    $delete = fn () => $purge->permanentlyDelete($operator, $period, $source->public_id);

    expect(fn () => $purge->permanentlyDelete($source->owner, $period, $source->public_id))
        ->toThrow(AuthorizationException::class);
    expect(fn () => $purge->permanentlyDelete($operator, $period, 'wrong'))
        ->toThrow(DomainException::class, 'Confirm deletion');
    $export = FileExport::factory()->create(['workspace_id' => $source->id]);
    expect($delete)->toThrow(DomainException::class, 'Wait for workspace export jobs');
    $export->update(['status' => 'failed']);
    app(WorkspaceClosureReviewQueue::class)->editRetentionHold($operator, $source->id, 'Records request');
    expect($delete)->toThrow(DomainException::class, 'active retention hold');
    app(WorkspaceClosureReviewQueue::class)->editRetentionHold($operator, $source->id, null);
    expect($delete)->toThrow(DomainException::class, 'Support approval is required');
    $entitlement->update(['status' => 'active', 'ends_at' => null]);
    expect($delete)->toThrow(DomainException::class, 'outside the approved retrieval period');

    $this->assertModelExists($source);
    $this->assertDatabaseCount('workspace_file_deletions', 0);
});

it('removes optional dossier records in dependency order and preserves other dossier records', function (): void {
    Schema::create('dossier_evidence_files', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
        $table->string('disk');
        $table->string('path');
    });
    Schema::create('dossier_evidence_items', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
        $table->foreignId('dossier_evidence_file_id')->constrained()->restrictOnDelete();
        $table->foreignId('replaced_by_id')->nullable()->constrained('dossier_evidence_items')->restrictOnDelete();
    });
    Schema::create('dossier_evidence_item_recipe', function (Blueprint $table): void {
        $table->foreignId('dossier_evidence_item_id')->constrained()->cascadeOnDelete();
        $table->foreignId('recipe_id')->constrained()->restrictOnDelete();
        $table->primary(['dossier_evidence_item_id', 'recipe_id']);
    });

    $operator = User::factory()->admin()->create();
    $source = Workspace::factory()->create();
    $other = Workspace::factory()->create();
    $recipe = Recipe::factory()->for($source)->create();
    [$period] = approveWorkspacePurge($source, $operator);
    $makeEvidence = function (Workspace $workspace): array {
        $path = "dossier-evidence/{$workspace->id}/evidence.pdf";
        $file = DB::table('dossier_evidence_files')->insertGetId([
            'workspace_id' => $workspace->id, 'disk' => 'purge-rehearsal', 'path' => $path,
        ]);
        $attributes = ['workspace_id' => $workspace->id, 'dossier_evidence_file_id' => $file];
        $replacement = DB::table('dossier_evidence_items')->insertGetId($attributes);
        DB::table('dossier_evidence_items')->insert($attributes + ['replaced_by_id' => $replacement]);

        return [$file, $replacement, $path];
    };
    [$file, $item, $path] = $makeEvidence($source);
    [$outsideFile, $outsideItem, $outsidePath] = $makeEvidence($other);
    DB::table('dossier_evidence_item_recipe')->insert(['dossier_evidence_item_id' => $item, 'recipe_id' => $recipe->id]);
    $disk = Storage::fake('purge-rehearsal');
    $disk->put($path, 'evidence');
    $disk->put($outsidePath, 'other evidence');

    app(WorkspacePurge::class)->permanentlyDelete($operator, $period, $source->public_id);
    $this->artisan('workspaces:process-file-deletions')->assertSuccessful();

    $this->assertDatabaseMissing('dossier_evidence_files', ['id' => $file]);
    $this->assertDatabaseMissing('dossier_evidence_items', ['workspace_id' => $source->id]);
    $this->assertDatabaseMissing('dossier_evidence_item_recipe', ['dossier_evidence_item_id' => $item]);
    $this->assertDatabaseHas('dossier_evidence_files', ['id' => $outsideFile]);
    $this->assertDatabaseHas('dossier_evidence_items', ['id' => $outsideItem]);
    $disk->assertMissing($path);
    $disk->assertExists($outsidePath);
});
