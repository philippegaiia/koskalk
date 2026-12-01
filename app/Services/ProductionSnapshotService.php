<?php

namespace App\Services;

use App\Models\ProductionBatch;
use App\Models\ProductSize;
use App\Models\Recipe;
use App\Models\RecipeVersion;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class ProductionSnapshotService
{
    public function __construct(
        private readonly RecipeVersionCostPreviewBuilder $costPreviewBuilder,
        private readonly MassConverter $massConverter,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @param  Collection<int, ProductSize>|null  $productionSizes
     * @param  array{draft: array<string, mixed>, calculation: array<string, mixed>|null, labeling: array<string, mixed>, restrictions: array<string, mixed>}|null  $savedSnapshot
     * @return array<string, mixed>
     */
    public function preview(
        Recipe $recipe,
        RecipeVersion $version,
        User $user,
        array $input,
        ?Collection $productionSizes = null,
        ?array $savedSnapshot = null,
    ): array {
        $batchBasisValue = $this->positiveFloat($input['batch_basis'] ?? null)
            ?? $this->canonicalFormulaDisplayMass($version)
            ?? $this->positiveFloat($version->batch_size)
            ?? 0.0;
        $unitsProduced = $this->positiveInt($input['units_produced'] ?? null);

        return [
            ...$this->costPreviewBuilder->build(
                recipe: $recipe,
                version: $version,
                user: $user,
                batchBasisValue: $batchBasisValue,
                unitsProduced: $unitsProduced,
                productSizeKey: $input['product_size_key'] ?? null,
                productionSizes: $productionSizes,
                savedSnapshot: $savedSnapshot,
            ),
            'batch_basis_label' => $this->batchBasisLabel($recipe),
            'batch_basis_value' => $batchBasisValue,
            'batch_basis_unit' => $version->batch_unit ?: 'g',
            'units_produced' => $unitsProduced,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function record(Recipe $recipe, RecipeVersion $version, User $user, array $input): ProductionBatch
    {
        Gate::forUser($user)->authorize('update', $recipe);

        $ingredientLotNumbers = $input['ingredient_lot_numbers'] ?? [];

        return DB::transaction(function () use ($ingredientLotNumbers, $input, $recipe, $user, $version): ProductionBatch {
            if ($recipe->workspace_id !== null) {
                Workspace::withoutGlobalScopes()->whereKey($recipe->workspace_id)->lockForUpdate()->firstOrFail();
            }

            $recipe = Recipe::withoutGlobalScopes()->lockForUpdate()->findOrFail($recipe->id);
            $user = User::query()->findOrFail($user->id);
            Gate::forUser($user)->authorize('update', $recipe);
            $version = RecipeVersion::withoutGlobalScopes()->where('recipe_id', $recipe->id)->lockForUpdate()->findOrFail($version->id);
            abort_unless($version->workspace_id === $recipe->workspace_id, 403);
            app(EntitlementService::class)->assertCanCreateProductionBatch($user);
            // A batch is a snapshot first: it records with unpriced rows and
            // carries the marker so its partial cost never reads as complete.
            $preview = $this->preview($recipe, $version, $user, $input);

            $recipe->loadMissing('productFamily');

            $batch = ProductionBatch::query()->create([
                'user_id' => $user->id,
                'workspace_id' => $recipe->workspace_id,
                'recipe_id' => $recipe->id,
                'recipe_version_id' => $version->id,
                'product_size_id' => $preview['product_size_id'],
                'product_size_label_snapshot' => $preview['product_size_label_snapshot'],
                'recipe_name' => $recipe->name,
                'recipe_version_number' => $version->version_number,
                'product_family_slug' => $recipe->productFamily?->slug ?? '',
                'production_batch_number' => $this->nullableString($input['production_batch_number'] ?? null),
                'manufacture_date' => (string) ($input['manufacture_date'] ?? ''),
                'batch_basis_label' => $preview['batch_basis_label'],
                'batch_basis_value' => $preview['batch_basis_value'],
                'batch_basis_unit' => $preview['batch_basis_unit'],
                'units_produced' => $preview['units_produced'] ?? 0,
                'currency' => $preview['currency'],
                'ingredient_total' => $preview['ingredient_total'],
                'packaging_total' => $preview['packaging_total'],
                'total_cost' => $preview['total_cost'],
                'cost_per_unit' => $preview['cost_per_unit'] ?? 0,
                'has_unpriced_rows' => (bool) ($preview['has_unpriced_rows'] ?? false),
                'production_notes' => $this->nullableString($input['production_notes'] ?? null),
            ]);

            foreach ($preview['ingredient_rows'] as $row) {
                $lotKey = (string) $row['lot_key'];

                $batch->ingredients()->create([
                    'ingredient_id' => $row['ingredient_id'],
                    'raw_material_lot_id' => null,
                    'phase_key' => $row['phase_key'],
                    'phase_name' => $row['phase_name'],
                    'position' => $row['position'],
                    'ingredient_name' => $row['ingredient_name'],
                    'percentage' => $row['percentage'],
                    'quantity' => $row['quantity'],
                    'unit' => $row['unit'],
                    'price_per_kg' => $row['price_per_kg'],
                    'line_cost' => $row['line_cost'] ?? 0,
                    'ingredient_lot_number' => is_array($ingredientLotNumbers)
                        ? $this->nullableString($ingredientLotNumbers[$lotKey] ?? null)
                        : null,
                ]);
            }

            foreach ($preview['packaging_rows'] as $row) {
                $batch->packagingItems()->create([
                    'packaging_item_id' => $row['packaging_item_id'],
                    'position' => $row['position'],
                    'name' => $row['name'],
                    'components_per_unit' => $row['components_per_unit'],
                    'unit_cost' => $row['unit_cost'] ?? 0,
                    'cost_per_finished_unit' => $row['cost_per_finished_unit'] ?? 0,
                    'line_cost' => $row['line_cost'] ?? 0,
                    'is_unpriced' => (bool) ($row['is_unpriced'] ?? false),
                ]);
            }

            return $batch->fresh(['ingredients', 'packagingItems']) ?? $batch->load(['ingredients', 'packagingItems']);
        }, attempts: 5);
    }

    private function batchBasisLabel(Recipe $recipe): string
    {
        $recipe->loadMissing('productFamily');

        return $recipe->productFamily?->calculation_basis === 'total_formula'
            ? 'Total batch quantity'
            : 'Oil quantity';
    }

    private function positiveFloat(mixed $value): ?float
    {
        if (! is_numeric($value)) {
            return null;
        }

        $float = (float) $value;

        return $float > 0 ? $float : null;
    }

    private function positiveInt(mixed $value): ?int
    {
        if (! is_numeric($value)) {
            return null;
        }

        $int = (int) $value;

        return $int > 0 ? $int : null;
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $string = trim((string) $value);

        return $string === '' ? null : $string;
    }

    private function canonicalFormulaDisplayMass(RecipeVersion $version): ?float
    {
        if ($version->batch_mass_grams === null) {
            return null;
        }

        return (float) $this->massConverter->fromGrams(
            $version->batch_mass_grams,
            $version->batch_unit ?: 'g',
        );
    }
}
