<?php

use App\Models\Workspace;
use App\Services\WorkspaceFileDeletionQueue;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FormulaSharePostgresDatabase;

beforeEach(function (): void {
    if (DB::getDriverName() === 'pgsql') {
        FormulaSharePostgresDatabase::reset();
    }

    $this->artisan('migrate:fresh')->assertSuccessful();
});

afterEach(function (): void {
    if (DB::getDriverName() === 'pgsql') {
        FormulaSharePostgresDatabase::reset();
        RefreshDatabaseState::$migrated = false;
    }
});

it('only deletes exact files from committed purges and deduplicates entries', function (): void {
    $source = Workspace::factory()->create();
    $disk = Storage::fake('r2_private');
    $disk->put('dossier/source/source.pdf', 'source');
    $disk->put('dossier/source/another.pdf', 'another');
    $disk->put('dossier/other/control.pdf', 'control');
    $queue = app(WorkspaceFileDeletionQueue::class);
    $file = ['disk' => 'r2_private', 'path' => 'dossier/source/source.pdf'];
    $missingFile = ['disk' => 'r2_private', 'path' => 'dossier/source/already-missing.pdf'];

    expect(fn () => $queue->record($source, [$file]))->toThrow(LogicException::class);

    expect(fn () => DB::transaction(function () use ($queue, $source, $file): void {
        $queue->record($source, [$file]);
        DB::table('workspaces')->where('id', $source->id)->delete();

        throw new RuntimeException('Roll back the purge');
    }))->toThrow(RuntimeException::class, 'Roll back the purge');
    $this->assertDatabaseCount('workspace_file_deletions', 0);
    $this->assertModelExists($source);

    DB::transaction(fn () => $queue->record($source, [$file, $file, $missingFile]));
    $this->assertDatabaseCount('workspace_file_deletions', 2);
    $this->artisan('workspaces:process-file-deletions')->assertSuccessful();
    $disk->assertExists($file['path']);
    $this->assertDatabaseCount('workspace_file_deletions', 2);

    DB::transaction(function () use ($queue, $source): void {
        DB::table('workspaces')->where('id', $source->id)->delete();
        expect(fn () => $queue->process())->toThrow(LogicException::class);
    });

    $this->artisan('workspaces:process-file-deletions')->assertSuccessful();
    $disk->assertMissing([$file['path'], $missingFile['path']]);
    $disk->assertExists(['dossier/source/another.pdf', 'dossier/other/control.pdf']);
    $this->assertDatabaseCount('workspace_file_deletions', 0);
});

it('rejects ambiguous paths and non-workspace disks without retaining partial work', function (string $disk, string $path): void {
    $workspace = Workspace::factory()->create();
    $queue = app(WorkspaceFileDeletionQueue::class);

    DB::transaction(function () use ($queue, $workspace, $disk, $path): void {
        expect(fn () => $queue->record($workspace, [
            ['disk' => 'local', 'path' => 'files/valid.pdf'],
            ['disk' => $disk, 'path' => $path],
        ]))->toThrow(InvalidArgumentException::class);
    });

    $this->assertDatabaseCount('workspace_file_deletions', 0);
})->with([
    ['r2_backups', 'files/workspace.pdf'],
    ['local', '../other/workspace.pdf'],
    ['local', '/files/workspace.pdf'],
    ['local', 'files/workspace/'],
    ['local', 'files//workspace.pdf'],
    ['local', 'files\\workspace.pdf'],
]);

it('retains failed file deletions, skips leased files, and retries when they are due', function (): void {
    $this->travelTo(now()->startOfSecond());
    $workspace = Workspace::factory()->create();
    $disk = Storage::fake('r2_private');
    $files = [
        ['disk' => 'r2_private', 'path' => 'dossier/source/denied.pdf'],
        ['disk' => 'r2_private', 'path' => 'dossier/source/interrupted.pdf'],
        ['disk' => 'r2_private', 'path' => 'dossier/source/rejected.pdf'],
    ];
    foreach ($files as $file) {
        $disk->put($file['path'], 'source');
    }

    $queue = app(WorkspaceFileDeletionQueue::class);
    DB::transaction(function () use ($queue, $workspace, $files): void {
        $queue->record($workspace, $files);
        DB::table('workspaces')->where('id', $workspace->id)->delete();
    });

    DB::table('workspace_file_deletions')->where('path', $files[1]['path'])->update([
        'lease_token' => fake()->uuid(), 'available_at' => now()->addMinutes(10),
    ]);
    $unavailableDisk = Mockery::mock(FilesystemAdapter::class);
    $unavailableDisk->shouldReceive('delete')->once()->with($files[0]['path'])->andThrow(new RuntimeException('Storage denied access'));
    $unavailableDisk->shouldReceive('delete')->once()->with($files[2]['path'])->andReturnFalse();
    Storage::set('r2_private', $unavailableDisk);

    $this->artisan('workspaces:process-file-deletions')->assertFailed();
    $this->assertDatabaseCount('workspace_file_deletions', 3);
    $this->assertDatabaseHas('workspace_file_deletions', ['path' => $files[0]['path'], 'attempts' => 1]);
    $this->assertDatabaseHas('workspace_file_deletions', ['path' => $files[2]['path'], 'attempts' => 1]);

    Storage::set('r2_private', $disk);
    $this->artisan('workspaces:process-file-deletions')->assertSuccessful();
    $disk->assertExists(array_column($files, 'path'));

    $this->travel(11)->minutes();
    $this->artisan('workspaces:process-file-deletions')->assertSuccessful();
    $disk->assertMissing(array_column($files, 'path'));
    $this->assertDatabaseCount('workspace_file_deletions', 0);
});
