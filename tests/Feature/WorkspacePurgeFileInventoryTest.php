<?php

use App\Jobs\RegenerateMediaAssetConversionsJob;
use App\Models\FileExport;
use App\Models\MediaAsset;
use App\Models\MediaAssetUsage;
use App\Models\Recipe;
use App\Models\Workspace;
use App\Services\WorkspacePurgeFileInventory;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\Conversions\FileManipulator;

uses(RefreshDatabase::class);

it('queues the exact files from the closing workspace inside its purge transaction', function (): void {
    Storage::fake('r2_private');
    $workspace = Workspace::factory()->create();
    $other = Workspace::factory()->create();
    $asset = MediaAsset::factory()->for($workspace)->pdf()->ready()->create();
    $media = $asset->addMediaFromString("%PDF-1.4\n%%EOF")->usingFileName('evidence.pdf')->toMediaCollection('document', 'r2_private');
    $recipe = Recipe::factory()->for($workspace)->create();
    $recipe->update(['featured_image_path' => "recipes/{$recipe->public_id}/featured/image.webp"]);
    $control = MediaAsset::factory()->for($other)->pdf()->ready()->create();
    $otherMedia = $control->addMediaFromString("%PDF-1.4\n%%EOF")->usingFileName('outside.pdf')->toMediaCollection('document', 'r2_private');
    $export = FileExport::factory()->create(['workspace_id' => $workspace->id, 'disk' => 'r2_private', 'status' => 'ready']);
    $export->update(['path' => "exports/{$export->public_id}/download.csv"]);
    $inventory = app(WorkspacePurgeFileInventory::class);

    expect(fn () => DB::transaction(function () use ($inventory, $workspace): void {
        $inventory->record($workspace);

        throw new RuntimeException('Roll back the purge');
    }))->toThrow(RuntimeException::class, 'Roll back the purge');
    $this->assertDatabaseCount('workspace_file_deletions', 0);

    DB::transaction(fn () => $inventory->record($workspace));

    $this->assertDatabaseCount('workspace_file_deletions', 3);
    foreach ([$media->getPathRelativeToRoot(), $export->path, $recipe->featured_image_path] as $path) {
        $this->assertDatabaseHas('workspace_file_deletions', ['workspace_id' => $workspace->id, 'path' => $path]);
    }
    $this->assertDatabaseMissing('workspace_file_deletions', ['path' => $otherMedia->getPathRelativeToRoot()]);
    Storage::disk('r2_private')->assertExists([$media->getPathRelativeToRoot(), $otherMedia->getPathRelativeToRoot()]);
});

it('queues conversion paths even if a failed regeneration left their flags unset', function (): void {
    Storage::fake('r2_private');
    $workspace = Workspace::factory()->create();
    $asset = MediaAsset::factory()->for($workspace)->ready()->create();
    $media = $asset->addMedia(UploadedFile::fake()->image('source.webp', 16, 16))
        ->toMediaCollection('master', 'r2_private');
    $media->update(['generated_conversions' => []]);
    $transactionLevel = DB::transactionLevel();
    $manipulator = Mockery::mock(FileManipulator::class);
    $manipulator->shouldReceive('createDerivedFiles')->once()->andReturnUsing(function () use ($transactionLevel): void {
        expect(DB::transactionLevel())->toBe($transactionLevel + 1);
    });

    (new RegenerateMediaAssetConversionsJob($asset->id))->handle($manipulator);
    app(WorkspacePurgeFileInventory::class)->record($workspace);

    $this->assertDatabaseCount('workspace_file_deletions', 5);
    foreach (['catalog', 'thumbnail', 'icon', 'recipe-index'] as $conversion) {
        $this->assertDatabaseHas('workspace_file_deletions', [
            'workspace_id' => $workspace->id, 'path' => $media->getPathRelativeToRoot($conversion),
        ]);
    }
});

it('blocks recording if a surviving recipe uses a workspace media asset', function (): void {
    $workspace = Workspace::factory()->create();
    $asset = MediaAsset::factory()->for($workspace)->pdf()->ready()->create();
    $outside = Recipe::factory()->create();
    MediaAssetUsage::factory()->create([
        'media_asset_id' => $asset->id,
        'usable_id' => $outside->id,
    ]);

    expect(fn () => DB::transaction(fn () => app(WorkspacePurgeFileInventory::class)->record($workspace)))
        ->toThrow(DomainException::class, 'A media asset is referenced outside the closing workspace');
    $this->assertDatabaseCount('workspace_file_deletions', 0);
});

it('blocks recording if a surviving recipe points at the same legacy file', function (): void {
    $workspace = Workspace::factory()->create();
    $recipe = Recipe::factory()->for($workspace)->create();
    $path = "recipes/{$recipe->public_id}/featured/image.webp";
    $recipe->update(['featured_image_path' => $path]);
    Recipe::factory()->create(['featured_image_path' => $path]);

    expect(fn () => DB::transaction(fn () => app(WorkspacePurgeFileInventory::class)->record($workspace)))
        ->toThrow(DomainException::class, 'A file is referenced outside the closing workspace');
    $this->assertDatabaseCount('workspace_file_deletions', 0);
});

it('rejects a dossier file shared with a surviving workspace even through a different disk name', function (): void {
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
    });

    $workspace = Workspace::factory()->create();
    $other = Workspace::factory()->create();
    $path = "dossier-evidence/{$workspace->id}/evidence.pdf";
    DB::table('dossier_evidence_files')->insert([
        ['workspace_id' => $workspace->id, 'disk' => 'local', 'path' => $path],
        ['workspace_id' => $other->id, 'disk' => 'r2_private', 'path' => '/'.$path],
    ]);

    expect(fn () => DB::transaction(fn () => app(WorkspacePurgeFileInventory::class)->record($workspace)))
        ->toThrow(DomainException::class, 'A file is referenced outside the closing workspace');
    $this->assertDatabaseCount('workspace_file_deletions', 0);

    DB::table('dossier_evidence_files')->where('workspace_id', $other->id)->delete();
    DB::table('dossier_evidence_items')->insert([
        'workspace_id' => $other->id,
        'dossier_evidence_file_id' => DB::table('dossier_evidence_files')->where('workspace_id', $workspace->id)->soleValue('id'),
    ]);

    expect(fn () => DB::transaction(fn () => app(WorkspacePurgeFileInventory::class)->record($workspace)))
        ->toThrow(DomainException::class, 'A dossier attachment is referenced outside the closing workspace');
    $this->assertDatabaseCount('workspace_file_deletions', 0);

    DB::table('dossier_evidence_items')->where('workspace_id', $other->id)->delete();
    DB::transaction(fn () => app(WorkspacePurgeFileInventory::class)->record($workspace));

    $this->assertDatabaseHas('workspace_file_deletions', [
        'workspace_id' => $workspace->id, 'disk' => 'local', 'path' => $path,
    ]);
});
