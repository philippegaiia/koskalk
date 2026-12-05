<?php

namespace App\Services;

use App\Enums\OwnerType;
use App\Enums\StockReservationStatus;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptLine;
use App\Models\Ingredient;
use App\Models\MediaAsset;
use App\Models\PackagingItem;
use App\Models\ProductionRun;
use App\Models\PurchaseOrder;
use App\Models\Recipe;
use App\Models\RecipeVersion;
use App\Models\StockLot;
use App\Models\Workspace;
use DomainException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;

final class WorkspacePurgeRecords
{
    private const array WORKSPACE_TABLES = [
        'brands', 'current_material_prices', 'departments', 'dossier_evidence_files',
        'dossier_evidence_items', 'employees', 'file_exports', 'goods_receipts',
        'ingredient_lot_number_counters', 'ingredient_lot_number_settings', 'ingredient_share_mappings',
        'material_assessment_coverages', 'media_assets', 'media_labels', 'packaging_items',
        'product_collections', 'production_batch_presets', 'production_batches', 'production_documents',
        'production_flash_submissions', 'production_holidays', 'production_locations',
        'production_output_settings', 'production_run_number_issuances', 'production_run_number_settings',
        'production_runs', 'production_task_sets', 'production_task_types', 'production_tasks',
        'purchase_orders', 'stock_lot_cost_adjustments', 'stock_lots', 'stock_movements',
        'stock_reservations', 'storage_locations', 'supplier_listings', 'supplier_qualifications', 'suppliers',
        'workspace_closure_reviews', 'workspace_dossier_grants', 'workspace_dossier_settings',
        'workspace_ingredient_codes', 'workspace_ingredient_guidances', 'workspace_material_settings',
        'workspace_invitations', 'workspace_members', 'workspace_production_entitlements',
    ];

    /** Child queries follow the record that owns them. */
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
        'product_sizes' => ['recipes', 'recipe_id'],
        'production_batch_ingredients' => ['production_batches', 'production_batch_id'],
        'production_batch_packaging_items' => ['production_batches', 'production_batch_id'],
        'production_batch_preset_recipe' => ['production_batch_presets', 'production_batch_preset_id'],
        'production_consumption' => ['production_runs', 'production_run_id'],
        'production_edit_leases' => ['production_runs', 'production_run_id'],
        'production_edit_takeovers' => ['production_runs', 'production_run_id'],
        'production_formula_lines' => ['production_runs', 'production_run_id'],
        'production_journal_entries' => ['production_runs', 'production_run_id'],
        'production_requirements' => ['production_runs', 'production_run_id'],
        'production_task_set_items' => ['production_task_sets', 'production_task_set_id'],
        'production_task_set_recipe' => ['production_task_sets', 'production_task_set_id'],
        'purchase_order_lines' => ['purchase_orders', 'purchase_order_id'],
        'recipe_edit_leases' => ['recipes', 'recipe_id'],
        'recipe_edit_takeovers' => ['recipes', 'recipe_id'],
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

    /** Remaining workspace rows follow their checked foreign-key cascades. */
    private const array DELETE_FIRST = [
        'production_documents', 'stock_reservations', 'stock_lot_cost_adjustments', 'stock_movements',
        'goods_receipts', 'purchase_orders', 'stock_lots', 'production_batches', 'production_runs',
        'current_material_prices', 'material_assessment_coverages', 'dossier_evidence_items',
        'dossier_evidence_files', 'supplier_qualifications', 'supplier_listings',
        'media', 'media_asset_usages', 'recipe_version_packaging_items', 'recipes', 'ingredients',
        'production_task_sets', 'workspaces',
    ];

    public function __construct(private readonly WorkspacePurgeFileInventory $inventory) {}

    public function delete(Workspace $workspace): void
    {
        if (DB::getDriverName() !== 'pgsql' || DB::transactionLevel() === 0) {
            throw new LogicException('Delete workspace records inside a PostgreSQL purge transaction.');
        }

        $scopes = $this->scopes($workspace);
        $populated = [];
        foreach ($scopes as $table => $scope) {
            $populated[$table] = (clone $scope)->selectRaw('1')->lockForUpdate()->get()->isNotEmpty();
        }
        if ((clone $scopes['stock_reservations'])->where('status', StockReservationStatus::Active)->exists()) {
            throw new DomainException('The workspace has active stock reservations.');
        }

        $this->assertNoSurvivingReferences($workspace, $scopes, $populated);
        $this->inventory->record($workspace);

        foreach (self::DELETE_FIRST as $table) {
            ($scopes[$table] ?? null)?->delete();
        }
    }

    /** @return array<string, Builder> */
    private function scopes(Workspace $workspace): array
    {
        $tables = Schema::getTableListing(schemaQualified: false);
        $scopes = [
            'workspaces' => DB::table('workspaces')->where('id', $workspace->id),
            'formula_shares' => DB::table('formula_shares')->where('recipient_workspace_id', $workspace->id),
        ];
        foreach (array_intersect(self::WORKSPACE_TABLES, $tables) as $table) {
            $scopes[$table] = DB::table($table)->where('workspace_id', $workspace->id);
        }
        foreach (['recipes', 'ingredients'] as $table) {
            $scopes[$table] = DB::table($table)->where(fn (Builder $query) => $query->where('workspace_id', $workspace->id)
                ->orWhere(fn (Builder $legacy) => $legacy->whereNull('workspace_id')
                    ->where('owner_type', OwnerType::Workspace)->where('owner_id', $workspace->id)));
        }
        foreach (self::CHILD_TABLES as $table => [$parent, $key]) {
            if (isset($scopes[$parent]) && in_array($table, $tables, true)) {
                $scopes[$table] = DB::table($table)->whereIn($key, (clone $scopes[$parent])->select('id'));
            }
        }

        foreach (['recipe_versions', 'recipe_items', 'recipe_phases'] as $table) {
            if ((clone $scopes[$table])->where('workspace_id', '!=', $workspace->id)->exists()
                || (clone $scopes[$table])->where('owner_type', OwnerType::Workspace)->where('owner_id', '!=', $workspace->id)->exists()) {
                throw new DomainException('Formula ownership conflicts with the closing workspace.');
            }
        }

        $scopes['media'] = DB::table('media')->where('model_type', (new MediaAsset)->getMorphClass())
            ->whereIn('model_id', (clone $scopes['media_assets'])->select('id'));
        $scopes['media_asset_usages'] = DB::table('media_asset_usages')
            ->where(fn (Builder $usage) => $usage->whereIn('media_asset_id', (clone $scopes['media_assets'])->select('id'))
                ->orWhere(fn (Builder $usable) => $this->whereOwnedMorph($usable, $scopes, 'usable', [
                    'recipes' => Recipe::class, 'recipe_versions' => RecipeVersion::class,
                    'ingredients' => Ingredient::class, 'packaging_items' => PackagingItem::class,
                ])));

        if (DB::table('production_documents')->where('workspace_id', '!=', $workspace->id)
            ->where(fn (Builder $documents) => $this->whereOwnedMorph($documents, $scopes, 'documentable', [
                'production_runs' => ProductionRun::class, 'purchase_orders' => PurchaseOrder::class,
                'goods_receipts' => GoodsReceipt::class,
            ]))->exists()) {
            throw new DomainException('A surviving production document references the closing workspace.');
        }

        if (DB::table('stock_movements')->where('workspace_id', '!=', $workspace->id)
            ->where(fn (Builder $movements) => $this->whereOwnedMorph($movements, $scopes, 'source', [
                'production_runs' => ProductionRun::class, 'stock_lots' => StockLot::class,
                'goods_receipts' => GoodsReceipt::class, 'goods_receipt_lines' => GoodsReceiptLine::class,
            ]))->exists()) {
            throw new DomainException('A surviving stock movement references the closing workspace.');
        }

        return $scopes;
    }

    /**
     * @param  array<string, Builder>  $scopes
     * @param  array<string, class-string>  $models
     */
    private function whereOwnedMorph(Builder $query, array $scopes, string $morph, array $models): void
    {
        foreach ($models as $table => $model) {
            $query->orWhere(fn (Builder $reference) => $reference->where($morph.'_type', (new $model)->getMorphClass())
                ->whereIn($morph.'_id', (clone $scopes[$table])->select('id')));
        }
    }

    /** @param array<string, Builder> $scopes @param array<string, bool> $populated */
    private function assertNoSurvivingReferences(Workspace $workspace, array $scopes, array $populated): void
    {
        $keys = DB::select(<<<'SQL'
            SELECT child.relname AS child, parent.relname AS parent, ns.nspname AS child_schema,
                   c.confdeltype AS on_delete,
                   json_agg(a.attname ORDER BY k.ordinality) AS local_columns,
                   json_agg(b.attname ORDER BY k.ordinality) AS parent_columns
            FROM pg_constraint c
            JOIN pg_class child ON child.oid = c.conrelid
            JOIN pg_namespace ns ON ns.oid = child.relnamespace
            JOIN pg_class parent ON parent.oid = c.confrelid
            JOIN pg_namespace parent_ns ON parent_ns.oid = parent.relnamespace
            CROSS JOIN LATERAL unnest(c.conkey, c.confkey) WITH ORDINALITY AS k(local_key, parent_key, ordinality)
            JOIN pg_attribute a ON a.attrelid = child.oid AND a.attnum = k.local_key
            JOIN pg_attribute b ON b.attrelid = parent.oid AND b.attnum = k.parent_key
            WHERE c.contype = 'f' AND parent_ns.nspname = current_schema()
            GROUP BY c.oid, child.relname, parent.relname, ns.nspname
            SQL);
        $schema = DB::selectOne('SELECT current_schema() AS name')->name;

        foreach ($keys as $key) {
            if (! ($populated[$key->parent] ?? false)) {
                continue;
            }

            $local = json_decode($key->local_columns, true, flags: JSON_THROW_ON_ERROR);
            $parent = json_decode($key->parent_columns, true, flags: JSON_THROW_ON_ERROR);
            if ($key->on_delete === 'n' && $key->child_schema === $schema
                && $key->child === 'users' && $local === ['active_workspace_id']) {
                continue;
            }

            $linked = (clone $scopes[$key->parent])->selectRaw('1');
            foreach ($local as $index => $column) {
                $linked->whereColumn($key->parent.'.'.$parent[$index], 'survivor.'.$column);
            }

            $outside = DB::table($key->child_schema.'.'.$key->child.' as survivor')->whereExists($linked);
            if ($key->child_schema === $schema && isset($scopes[$key->child])) {
                // A transaction-local row identity also works for pivots without a single primary key.
                $outside->whereNotExists((clone $scopes[$key->child])->selectRaw('1')
                    ->whereColumn($key->child.'.ctid', 'survivor.ctid'));
            }

            if ($key->on_delete === 'n' && $key->child_schema === $schema && $key->child === 'formula_shares'
                && in_array($local, [['source_workspace_id'], ['source_recipe_id'], ['source_version_id']], true)) {
                $outside->where(fn (Builder $query) => $query->whereNull('survivor.source_workspace_id')
                    ->orWhere('survivor.source_workspace_id', '!=', $workspace->id));
            }

            if ($outside->exists()) {
                throw new DomainException("A surviving {$key->child} record references the closing workspace.");
            }
        }
    }
}
