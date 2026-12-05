<?php

namespace App\Services;

use App\Enums\MediaAssetStatus;
use App\Enums\OwnerType;
use App\Models\FileExport;
use App\Models\Ingredient;
use App\Models\MediaAsset;
use App\Models\PackagingItem;
use App\Models\Recipe;
use App\Models\RecipeVersion;
use App\Models\Workspace;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Spatie\MediaLibrary\Conversions\Conversion;
use Spatie\MediaLibrary\Conversions\ConversionCollection;
use Spatie\MediaLibrary\Support\PathGenerator\DefaultPathGenerator;
use Spatie\MediaLibrary\Support\PathGenerator\PathGeneratorFactory;

final class WorkspacePurgeFileInventory
{
    /** @var list<class-string<Recipe|Ingredient|PackagingItem>> */
    private const array LEGACY_FILE_MODELS = [Recipe::class, Ingredient::class, PackagingItem::class];

    public function __construct(private readonly WorkspaceFileDeletionQueue $queue) {}

    public function record(Workspace $workspace): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Build the workspace file inventory inside the purge transaction.');
        }

        $workspace = Workspace::withoutGlobalScopes()->lockForUpdate()->findOrFail($workspace->id);
        $files = [
            ...$this->libraryFiles($workspace),
            ...$this->exports($workspace),
            ...$this->legacyFiles($workspace),
            ...$this->dossierFiles($workspace),
        ];

        $this->assertNoSurvivingFileReferences($workspace, array_column($files, 'path'));
        $this->queue->record($workspace, $files);
    }

    /** @return iterable<array{disk: string, path: string}> */
    private function libraryFiles(Workspace $workspace): iterable
    {
        $assets = MediaAsset::query()->where('workspace_id', $workspace->id);

        if (DB::table('production_documents')->where('workspace_id', '!=', $workspace->id)
            ->whereIn('media_asset_id', (clone $assets)->select('id'))->exists()) {
            throw new DomainException('A media asset is referenced outside the closing workspace.');
        }

        foreach ($assets->with(['media', 'usages.usable'])->lazyById() as $asset) {
            if ($asset->status === MediaAssetStatus::Processing) {
                throw new DomainException('Wait for workspace media processing to finish.');
            }

            foreach ($asset->usages as $usage) {
                $usable = $usage->usable;
                if (! $usable instanceof Recipe && ! $usable instanceof RecipeVersion
                    && ! $usable instanceof Ingredient && ! $usable instanceof PackagingItem) {
                    throw new DomainException('A workspace media reference could not be verified.');
                }

                if (! $this->belongsToWorkspace($usable, $workspace)) {
                    throw new DomainException('A media asset is referenced outside the closing workspace.');
                }
            }

            if ($asset->pending_disk !== null || $asset->pending_path !== null) {
                if (blank($asset->pending_disk) || ! str_starts_with((string) $asset->pending_path, 'media-assets/pending/'.$workspace->public_id.'/')) {
                    throw new DomainException('A pending upload is outside the closing workspace storage namespace.');
                }
                yield ['disk' => $asset->pending_disk, 'path' => $asset->pending_path];
            }

            foreach ($asset->media as $media) {
                $paths = PathGeneratorFactory::create($media);
                if ($paths::class !== DefaultPathGenerator::class || basename($media->file_name) !== $media->file_name) {
                    throw new DomainException('A media file storage namespace could not be verified.');
                }

                yield ['disk' => $media->disk, 'path' => $media->getPathRelativeToRoot()];
                $conversionsDisk = $media->conversions_disk ?: $media->disk;
                $conversionNames = ConversionCollection::createForMedia($media)
                    ->filter(fn (Conversion $conversion): bool => $conversion->shouldBePerformedOn($media->collection_name))
                    ->map(fn (Conversion $conversion): string => $conversion->getName())
                    ->merge($media->getGeneratedConversions()->filter()->keys())
                    ->unique();
                foreach ($conversionNames as $conversion) {
                    yield ['disk' => $conversionsDisk, 'path' => $media->getPathRelativeToRoot($conversion)];
                }
                foreach ($media->responsive_images ?? [] as $images) {
                    foreach ($images['urls'] ?? [] as $filename) {
                        if (basename($filename) !== $filename) {
                            throw new DomainException('A responsive image storage namespace could not be verified.');
                        }
                        yield ['disk' => $conversionsDisk, 'path' => $paths->getPathForResponsiveImages($media).$filename];
                    }
                }
            }
        }
    }

    /** @return iterable<array{disk: string, path: string}> */
    private function exports(Workspace $workspace): iterable
    {
        foreach (FileExport::query()->where('workspace_id', $workspace->id)->lazyById() as $export) {
            if (in_array($export->status, ['pending', 'processing'], true)) {
                throw new DomainException('Wait for workspace export jobs to finish.');
            }

            if ($export->path === null) {
                continue;
            }

            if (! str_starts_with($export->path, 'exports/'.$export->public_id.'/')) {
                throw new DomainException('An export is outside its storage namespace.');
            }

            yield ['disk' => $export->disk, 'path' => $export->path];
        }
    }

    /** @return iterable<array{disk: string, path: string}> */
    private function legacyFiles(Workspace $workspace): iterable
    {
        foreach (self::LEGACY_FILE_MODELS as $model) {
            $query = $model::withoutGlobalScopes();
            $this->scopeToWorkspace($query, $workspace);

            foreach ($query->lazyById() as $record) {
                $disk = $record instanceof Recipe ? MediaStorage::recipeDisk() : MediaStorage::userDisk();

                foreach ($this->legacyPaths($record) as $path) {
                    $valid = match (true) {
                        $record instanceof Recipe => MediaStorage::isRecipePath($record, $path),
                        $record instanceof Ingredient => MediaStorage::isIngredientPath($record, $path),
                        default => MediaStorage::isPackagingItemPath($record, $path),
                    };
                    if (! $valid) {
                        throw new DomainException('A legacy file is outside its record storage namespace.');
                    }
                    yield ['disk' => $disk, 'path' => ltrim($path, '/')];
                }
            }
        }
    }

    /** @return iterable<array{disk: string, path: string}> */
    private function dossierFiles(Workspace $workspace): iterable
    {
        if (! Schema::hasTable('dossier_evidence_files')) {
            return;
        }

        $files = DB::table('dossier_evidence_files')->where('workspace_id', $workspace->id);

        if (Schema::hasTable('dossier_evidence_items')
            && DB::table('dossier_evidence_items')->where('workspace_id', '!=', $workspace->id)
                ->whereIn('dossier_evidence_file_id', (clone $files)->select('id'))->exists()) {
            throw new DomainException('A dossier attachment is referenced outside the closing workspace.');
        }

        foreach ($files->lazyById() as $file) {
            if (! str_starts_with($file->path, 'dossier-evidence/'.$workspace->id.'/')) {
                throw new DomainException('A dossier attachment is outside its workspace storage namespace.');
            }

            yield ['disk' => $file->disk, 'path' => $file->path];
        }
    }

    /** @param list<string> $paths */
    private function assertNoSurvivingFileReferences(Workspace $workspace, array $paths): void
    {
        if ($paths === []) {
            return;
        }

        $paths = array_fill_keys($paths, true);
        foreach (self::LEGACY_FILE_MODELS as $model) {
            $owned = $model::withoutGlobalScopes()->select('id');
            $this->scopeToWorkspace($owned, $workspace);
            $outside = $model::withoutGlobalScopes()->whereNotIn('id', $owned);

            foreach ($outside->lazyById() as $record) {
                foreach ($this->legacyPaths($record) as $path) {
                    if (isset($paths[ltrim($path, '/')])) {
                        throw new DomainException('A file is referenced outside the closing workspace.');
                    }
                }
            }
        }

        $tables = ['file_exports' => 'path', 'media_assets' => 'pending_path'];
        if (Schema::hasTable('dossier_evidence_files')) {
            $tables['dossier_evidence_files'] = 'path';
        }

        foreach ($tables as $table => $column) {
            foreach (array_chunk(array_keys($paths), 200) as $chunk) {
                $shared = DB::table($table)
                    ->where(fn (QueryBuilder $query) => $query->where('workspace_id', '!=', $workspace->id)->orWhereNull('workspace_id'))
                    ->whereIn(DB::raw("ltrim({$column}, '/')"), $chunk)->exists();
                if ($shared) {
                    throw new DomainException('A file is referenced outside the closing workspace.');
                }
            }
        }
    }

    /** @return iterable<string> */
    private function legacyPaths(Recipe|Ingredient|PackagingItem $record): iterable
    {
        if ($record instanceof Recipe) {
            yield from $record->mediaPaths();

            return;
        }

        foreach (array_filter([$record->featured_image_path, $record instanceof Ingredient ? $record->icon_image_path : null]) as $path) {
            yield $path;
        }
    }

    private function scopeToWorkspace(Builder $query, Workspace $workspace): void
    {
        if ($query->getModel() instanceof PackagingItem) {
            $query->where('workspace_id', $workspace->id);

            return;
        }

        $query->where(fn (Builder $query) => $query->where('workspace_id', $workspace->id)
            ->orWhere(fn (Builder $query) => $query->whereNull('workspace_id')
                ->where('owner_type', OwnerType::Workspace)->where('owner_id', $workspace->id)));
    }

    private function belongsToWorkspace(Recipe|RecipeVersion|Ingredient|PackagingItem $record, Workspace $workspace): bool
    {
        return $record->workspace_id === $workspace->id
            || (! $record instanceof PackagingItem && $record->workspace_id === null
                && $record->owner_type === OwnerType::Workspace && $record->owner_id === $workspace->id);
    }
}
