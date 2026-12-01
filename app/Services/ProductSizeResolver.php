<?php

namespace App\Services;

use App\Models\ProductSize;
use App\Models\Recipe;
use App\Models\RecipeVersion;
use App\Services\Production\ProductionSizeSelection;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as BaseCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductSizeResolver
{
    /** @return Collection<int, ProductSize> */
    public function forVersion(RecipeVersion $version, bool $costing = false, bool $preferPackaged = false): Collection
    {
        $packagedFirst = $costing || $preferPackaged;
        [$sizes, $packagedSizeIds] = $this->resolveSizes($version, referencedOnly: $packagedFirst && ! $version->is_current);

        return $packagedFirst ? $this->prioritizePackagedSizes($sizes, $packagedSizeIds) : $sizes;
    }

    /** @return array{draft: Collection<int, ProductSize>, costing: Collection<int, ProductSize>} */
    public function forVersionAndCosting(RecipeVersion $version): array
    {
        [$sizes, $packagedSizeIds, $versionSizeIds] = $this->resolveSizes($version);
        $costing = $version->is_current ? $sizes : $sizes->whereIn('id', $versionSizeIds);

        return ['draft' => $sizes, 'costing' => $this->prioritizePackagedSizes($costing, $packagedSizeIds)];
    }

    /** @return array{Collection<int, ProductSize>, BaseCollection<int, int>, BaseCollection<int, int>} */
    private function resolveSizes(RecipeVersion $version, bool $referencedOnly = false): array
    {
        $packagedSizeIds = $version->relationLoaded('packagingItems')
            ? $version->packagingItems->pluck('product_size_id')
            : $version->packagingItems()->pluck('product_size_id');
        $packagedSizeIds = $packagedSizeIds->filter()->unique();
        $versionSizeIds = $packagedSizeIds;

        if (! $version->is_current) {
            $versionSizeIds = $versionSizeIds
                ->merge($version->productSizes()->pluck('product_sizes.id'))
                ->merge(DB::table('recipe_version_costing_size_yields')
                    ->whereIn('recipe_version_costing_id', $version->costings()->select('recipe_version_costings.id'))
                    ->pluck('product_size_id'))->unique();
        }

        $sizes = ProductSize::query()->where('recipe_id', $version->recipe_id)
            ->where(function ($query) use ($referencedOnly, $versionSizeIds): void {
                if ($referencedOnly) {
                    $query->whereIn('id', $versionSizeIds);

                    return;
                }

                $query->whereNull('archived_at')->orWhereIn('id', $versionSizeIds);
            })
            ->orderBy('position')->orderBy('id')->get();

        return [$sizes, $packagedSizeIds, $versionSizeIds];
    }

    /**
     * @param  Collection<int, ProductSize>  $sizes
     * @param  BaseCollection<int, int>  $packagedSizeIds
     * @return Collection<int, ProductSize>
     */
    private function prioritizePackagedSizes(Collection $sizes, BaseCollection $packagedSizeIds): Collection
    {
        return $sizes->sortBy(fn (ProductSize $size): bool => ! $packagedSizeIds->contains($size->id))->values();
    }

    /**
     * Records that keep each size when the maker removes it from this version.
     *
     * Mirrors ProductSizeSynchronizer::pruneArchived(): on save, a removed size
     * with any of these references is archived and one without is deleted.
     * The version being edited does not count, because saving rewrites it.
     *
     * @param  Collection<int, ProductSize>  $sizes
     * @return array<int, array{in_use: bool, saved_versions: int, production_runs: int, batch_records: int, stock_lots: int}>
     */
    public function usageForVersion(RecipeVersion $version, Collection $sizes): array
    {
        $sizeIds = $sizes->modelKeys();

        if ($sizeIds === []) {
            return [];
        }

        $versionPairs = DB::table('recipe_version_product_sizes')
            ->whereIn('product_size_id', $sizeIds)
            ->where('recipe_version_id', '!=', $version->id)
            ->select('product_size_id', 'recipe_version_id')
            ->union(DB::table('recipe_version_packaging_items')
                ->whereIn('product_size_id', $sizeIds)
                ->where('recipe_version_id', '!=', $version->id)
                ->select('product_size_id', 'recipe_version_id'))
            ->union(DB::table('recipe_version_costing_size_yields')
                ->join('recipe_version_costings', 'recipe_version_costings.id', '=', 'recipe_version_costing_size_yields.recipe_version_costing_id')
                ->whereIn('recipe_version_costing_size_yields.product_size_id', $sizeIds)
                ->where('recipe_version_costings.recipe_version_id', '!=', $version->id)
                ->select('recipe_version_costing_size_yields.product_size_id', 'recipe_version_costings.recipe_version_id'));
        $countsFor = fn (string $table, string $usageType) => DB::table($table)
            ->whereIn('product_size_id', $sizeIds)
            ->groupBy('product_size_id')
            ->selectRaw('product_size_id, ? as usage_type, count(*) as aggregate', [$usageType]);
        $referenceCounts = DB::query()
            ->fromSub($versionPairs, 'version_pairs')
            ->groupBy('product_size_id')
            ->selectRaw("product_size_id, 'saved_versions' as usage_type, count(*) as aggregate")
            ->unionAll($countsFor('production_runs', 'production_runs'))
            ->unionAll($countsFor('production_batches', 'batch_records'))
            ->unionAll($countsFor('stock_lots', 'stock_lots'))
            ->get()
            ->groupBy('product_size_id')
            ->map(fn ($counts) => $counts->pluck('aggregate', 'usage_type'));

        return $sizes->mapWithKeys(function (ProductSize $size) use ($referenceCounts): array {
            $counts = $referenceCounts->get($size->id);
            $usage = [
                'saved_versions' => (int) ($counts['saved_versions'] ?? 0),
                'production_runs' => (int) ($counts['production_runs'] ?? 0),
                'batch_records' => (int) ($counts['batch_records'] ?? 0),
                'stock_lots' => (int) ($counts['stock_lots'] ?? 0),
            ];

            return [$size->id => ['in_use' => $size->sku !== null || array_sum($usage) > 0, ...$usage]];
        })->all();
    }

    public function selectForProduction(RecipeVersion $version, mixed $key = null): ProductionSizeSelection
    {
        return $this->selectFromProductionSizes($this->forVersion($version, preferPackaged: true), $key);
    }

    /** @param Collection<int, ProductSize> $sizes */
    public function selectFromProductionSizes(Collection $sizes, mixed $key = null): ProductionSizeSelection
    {
        $default = $sizes->first();

        if ($key === null || $key === '') {
            if ($sizes->count() > 1) {
                throw ValidationException::withMessages([
                    'packaging' => __('batch_log.validation.size_required'),
                ]);
            }

            return new ProductionSizeSelection($default, true);
        }

        $size = is_string($key) ? $sizes->firstWhere('public_id', strtolower($key)) : null;
        if (! $size instanceof ProductSize) {
            throw ValidationException::withMessages(['packaging' => __('batch_log.validation.invalid_size')]);
        }

        return new ProductionSizeSelection($size, $size->is($default));
    }

    /** @return Collection<int, ProductSize> */
    public function forLatestPublishedVersion(?Recipe $recipe): Collection
    {
        $version = $recipe?->publishedVersions()->withoutGlobalScopes()
            ->where('workspace_id', $recipe->workspace_id)->first();

        return $version instanceof RecipeVersion ? $this->forVersion($version, preferPackaged: true) : new Collection;
    }

    /**
     * Return the Product's first size, creating one from the Product's nominal
     * content when the Product has none yet. Callers hold the Product lock.
     */
    public function defaultForProduct(int $recipeId): ProductSize
    {
        $existing = ProductSize::query()
            ->where('recipe_id', $recipeId)
            ->whereNull('archived_at')
            ->orderBy('position')
            ->orderBy('id')
            ->first();

        if ($existing instanceof ProductSize) {
            return $existing;
        }

        $recipe = Recipe::withoutGlobalScopes()
            ->select(['id', 'nominal_content_value', 'nominal_content_unit'])
            ->findOrFail($recipeId);

        return ProductSize::query()->create([
            'recipe_id' => $recipeId,
            'declared_content_value' => $recipe->nominal_content_value,
            'declared_content_unit' => $recipe->nominal_content_value === null ? null : $recipe->nominal_content_unit,
            'position' => 1,
        ]);
    }
}
