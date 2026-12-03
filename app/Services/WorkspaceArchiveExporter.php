<?php

namespace App\Services;

use App\Enums\MediaAssetStatus;
use App\Models\Ingredient;
use App\Models\MediaAsset;
use App\Models\PackagingItem;
use App\Models\Recipe;
use App\Models\Workspace;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use ZipArchive;

final class WorkspaceArchiveExporter
{
    /** Workspace-keyed customer records and settings. */
    private const array WORKSPACE_TABLES = [
        'brands', 'current_material_prices', 'departments', 'dossier_evidence_files',
        'dossier_evidence_items', 'employees', 'goods_receipts', 'ingredient_lot_number_counters',
        'ingredient_lot_number_settings', 'ingredients', 'material_assessment_coverages',
        'media_assets', 'media_labels', 'packaging_items', 'product_collections',
        'production_batch_presets', 'production_batches', 'production_documents', 'production_holidays',
        'production_locations', 'production_output_settings', 'production_run_number_issuances',
        'production_run_number_settings', 'production_runs', 'production_task_sets', 'production_task_types',
        'production_tasks', 'purchase_orders', 'recipes', 'stock_lot_cost_adjustments',
        'stock_lots', 'stock_movements', 'stock_reservations', 'storage_locations',
        'supplier_listings', 'supplier_qualifications', 'suppliers', 'workspace_dossier_settings',
        'workspace_ingredient_codes', 'workspace_ingredient_guidances', 'workspace_material_settings',
        'workspace_invitations', 'workspace_members', 'workspace_production_entitlements',
    ];

    /** Child tables in parent-first order. */
    private const array CHILD_TABLES = [
        'department_employee' => ['departments', 'department_id'],
        'dossier_evidence_constituents' => ['dossier_evidence_items', 'dossier_evidence_item_id'],
        'dossier_evidence_item_recipe' => ['dossier_evidence_items', 'dossier_evidence_item_id'],
        'dossier_evidence_use_limits' => ['dossier_evidence_items', 'dossier_evidence_item_id'],
        'goods_receipt_lines' => ['goods_receipts', 'goods_receipt_id'],
        'ifra_certificates' => ['ingredients', 'ingredient_id'],
        'ifra_certificate_limits' => ['ifra_certificates', 'ifra_certificate_id'],
        'ingredient_aliases' => ['ingredients', 'ingredient_id'],
        'ingredient_allergen_entries' => ['ingredients', 'ingredient_id'],
        'ingredient_components' => ['ingredients', 'ingredient_id'],
        'ingredient_fatty_acids' => ['ingredients', 'ingredient_id'],
        'ingredient_function_ingredient' => ['ingredients', 'ingredient_id'],
        'ingredient_identifiers' => ['ingredients', 'ingredient_id'],
        'ingredient_identifier_evidence' => ['ingredient_identifiers', 'ingredient_identifier_id'],
        'ingredient_market_labels' => ['ingredients', 'ingredient_id'],
        'ingredient_sap_profiles' => ['ingredients', 'ingredient_id'],
        'ingredient_substance_entries' => ['ingredients', 'ingredient_id'],
        'ingredient_translations' => ['ingredients', 'ingredient_id'],
        'material_assessment_coverage_evidence' => ['material_assessment_coverages', 'material_assessment_coverage_id'],
        'material_assessment_coverage_substance' => ['material_assessment_coverages', 'material_assessment_coverage_id'],
        'media_asset_label' => ['media_assets', 'media_asset_id'],
        'media_asset_usages' => ['media_assets', 'media_asset_id'],
        'product_sizes' => ['recipes', 'recipe_id'],
        'production_batch_ingredients' => ['production_batches', 'production_batch_id'],
        'production_batch_packaging_items' => ['production_batches', 'production_batch_id'],
        'production_batch_preset_recipe' => ['recipes', 'recipe_id'],
        'production_consumption' => ['production_runs', 'production_run_id'],
        'production_formula_lines' => ['production_runs', 'production_run_id'],
        'production_journal_entries' => ['production_runs', 'production_run_id'],
        'production_requirements' => ['production_runs', 'production_run_id'],
        'production_task_set_items' => ['production_task_sets', 'production_task_set_id'],
        'production_task_set_recipe' => ['recipes', 'recipe_id'],
        'purchase_order_lines' => ['purchase_orders', 'purchase_order_id'],
        'recipe_versions' => ['recipes', 'recipe_id'],
        'recipe_items' => ['recipe_versions', 'recipe_version_id'],
        'recipe_phases' => ['recipe_versions', 'recipe_version_id'],
        'recipe_version_costings' => ['recipe_versions', 'recipe_version_id'],
        'recipe_version_costing_items' => ['recipe_version_costings', 'recipe_version_costing_id'],
        'recipe_version_costing_packaging_items' => ['recipe_version_costings', 'recipe_version_costing_id'],
        'recipe_version_costing_size_yields' => ['recipe_version_costings', 'recipe_version_costing_id'],
        'recipe_version_packaging_items' => ['recipe_versions', 'recipe_version_id'],
        'recipe_version_product_sizes' => ['recipe_versions', 'recipe_version_id'],
    ];

    private const array INTERNAL_COLUMNS = [
        'ingredients' => ['share_lineage_key'],
        'media_assets' => ['pending_disk', 'pending_path', 'processing_token', 'failure_reason'],
        'workspace_invitations' => ['token_hash'],
    ];

    /** @return array{path: string, filename: string} */
    public function build(Workspace $workspace, string $directory): array
    {
        $path = $directory.'/workspace.zip';
        $archive = new ZipArchive;
        if ($archive->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Unable to create the workspace archive.');
        }

        $remainingBytes = (int) config('exports.workspace_archive_maximum_bytes');
        try {
            $queries = $this->queries($workspace);
            foreach ($queries as $name => $query) {
                $file = $directory.'/'.$name.'.jsonl';
                $stream = fopen($file, 'wb');
                if ($stream === false) {
                    throw new RuntimeException('Unable to stage workspace records.');
                }

                try {
                    foreach ($query->cursor() as $row) {
                        $line = json_encode(Arr::except((array) $row, self::INTERNAL_COLUMNS[$name] ?? []), JSON_THROW_ON_ERROR)."\n";
                        $this->consumeBudget($remainingBytes, strlen($line));
                        if (fwrite($stream, $line) !== strlen($line)) {
                            throw new RuntimeException('Unable to write workspace records.');
                        }
                    }
                } finally {
                    fclose($stream);
                }

                if (! $archive->addFile($file, 'data/'.$name.'.jsonl')) {
                    throw new RuntimeException('Unable to add workspace records to the archive.');
                }
            }

            $attachments = [];
            foreach ($this->attachments($workspace) as [$disk, $source, $entry]) {
                $file = $directory.'/attachment-'.count($attachments);
                $this->copyAttachment($disk, $source, $file, $remainingBytes);
                if (! $archive->addFile($file, $entry)) {
                    throw new RuntimeException('Unable to add a workspace attachment to the archive.');
                }
                $attachments[] = $entry;
            }

            if (! $archive->addFromString('manifest.json', json_encode([
                'format_version' => 1,
                'workspace' => $workspace->public_id,
                'exported_at' => now()->toIso8601String(),
                'data_format' => 'JSON Lines, one record per line',
                'datasets' => array_keys($queries),
                'attachments' => $attachments,
            ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT))) {
                throw new RuntimeException('Unable to write the workspace archive manifest.');
            }
        } finally {
            $closed = $archive->close();
        }

        if (! $closed) {
            throw new RuntimeException('Unable to finalize the workspace archive.');
        }

        return ['path' => $path, 'filename' => 'workspace-'.$workspace->public_id.'.zip'];
    }

    /** @return array<string, Builder> */
    private function queries(Workspace $workspace): array
    {
        $existingTables = Schema::getTableListing(schemaQualified: false);
        $queries = ['workspaces' => DB::table('workspaces')->where('id', $workspace->id)];

        foreach (array_intersect(self::WORKSPACE_TABLES, $existingTables) as $table) {
            $queries[$table] = DB::table($table)->where('workspace_id', $workspace->id);
        }

        foreach (self::CHILD_TABLES as $table => [$parent, $key]) {
            if (isset($queries[$parent]) && in_array($table, $existingTables, true)) {
                $queries[$table] = DB::table($table)->whereIn($key, (clone $queries[$parent])->select('id'));
            }
        }
        foreach (['recipe_versions', 'recipe_items', 'recipe_phases'] as $table) {
            $queries[$table]->where('workspace_id', $workspace->id);
        }

        $queries['formula_shares'] = DB::table('formula_shares')
            ->where(fn (Builder $shares): Builder => $shares
                ->where('source_workspace_id', $workspace->id)
                ->orWhere('recipient_workspace_id', $workspace->id))
            ->select(['public_id', 'source_workspace_id', 'recipient_workspace_id', 'source_recipe_id',
                'accepted_recipe_id', 'status', 'sent_at', 'accepted_at', 'closed_at']);
        $referenceTables = ['recipe_items', 'production_formula_lines', 'production_batch_ingredients', 'stock_lots',
            'supplier_listings', 'workspace_ingredient_codes', 'workspace_material_settings'];
        $queries['referenced_platform_ingredients'] = DB::table('ingredients')
            ->whereNull(['owner_type', 'owner_id', 'workspace_id'])
            ->where(function (Builder $referenceQuery) use ($queries, $referenceTables): void {
                foreach ($referenceTables as $table) {
                    if (isset($queries[$table])) {
                        $referenceQuery->orWhereIn('id', (clone $queries[$table])->select('ingredient_id'));
                    }
                }
            })
            ->select(['id', 'public_id', 'display_name', 'inci_name', 'unit']);

        return $queries;
    }

    /** @return iterable<array{string, string, string}> */
    private function attachments(Workspace $workspace): iterable
    {
        foreach (MediaAsset::query()->where('workspace_id', $workspace->id)
            ->where('status', MediaAssetStatus::Ready)->with('media')->lazyById() as $asset) {
            foreach ($asset->media->whereIn('collection_name', ['master', 'document']) as $media) {
                $extension = $media->collection_name === 'document' ? 'pdf' : 'webp';
                yield [$media->disk, $media->getPathRelativeToRoot(), 'attachments/library/'.$asset->public_id.'.'.$extension];
            }
        }

        foreach (Recipe::withoutGlobalScopes()->where('workspace_id', $workspace->id)->lazyById() as $recipe) {
            foreach ($recipe->mediaPaths() as $path) {
                if (MediaStorage::isRecipePath($recipe, $path) && ! str_contains($path, '\\')) {
                    yield [MediaStorage::recipeDisk(), $path, 'attachments/legacy/'.ltrim($path, '/')];
                }
            }
        }
        foreach (Ingredient::query()->where('workspace_id', $workspace->id)->lazyById() as $ingredient) {
            foreach (array_unique([$ingredient->featured_image_path, $ingredient->icon_image_path]) as $path) {
                if (MediaStorage::isIngredientPath($ingredient, $path) && ! str_contains($path, '\\')) {
                    yield [MediaStorage::userDisk(), $path, 'attachments/legacy/'.ltrim($path, '/')];
                }
            }
        }
        foreach (PackagingItem::query()->where('workspace_id', $workspace->id)->lazyById() as $item) {
            if (MediaStorage::isPackagingItemPath($item, $item->featured_image_path) && ! str_contains($item->featured_image_path, '\\')) {
                yield [MediaStorage::userDisk(), $item->featured_image_path, 'attachments/legacy/'.ltrim($item->featured_image_path, '/')];
            }
        }
        if (Schema::hasTable('dossier_evidence_files')) {
            foreach (DB::table('dossier_evidence_files')->where('workspace_id', $workspace->id)->cursor() as $file) {
                yield [$file->disk, $file->path, 'attachments/dossier/'.$file->id.'.pdf'];
            }
        }
    }

    private function copyAttachment(string $disk, string $source, string $target, int &$remainingBytes): void
    {
        $input = Storage::disk($disk)->readStream($source);
        if (! is_resource($input)) {
            throw new RuntimeException('A saved workspace attachment is unavailable.');
        }

        try {
            $output = fopen($target, 'wb');
            if ($output === false) {
                throw new RuntimeException('Unable to stage a workspace attachment.');
            }
            try {
                $bytes = stream_copy_to_stream($input, $output, $remainingBytes + 1);
                if ($bytes === false) {
                    throw new RuntimeException('Unable to read a workspace attachment.');
                }
                $this->consumeBudget($remainingBytes, $bytes);
            } finally {
                fclose($output);
            }
        } finally {
            fclose($input);
        }
    }

    private function consumeBudget(int &$remainingBytes, int $bytes): void
    {
        $remainingBytes -= $bytes;
        if ($remainingBytes < 0) {
            throw ValidationException::withMessages(['export' => __('ingredients.exports.ui.too_large')]);
        }
    }
}
