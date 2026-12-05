<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreProductionBatchRequest;
use App\Http\Requests\UpdateProductionBatchAnnotationsRequest;
use App\Models\ProductionBatch;
use App\Models\Recipe;
use App\Models\RecipeVersion;
use App\Models\Workspace;
use App\Services\CurrentAppUserResolver;
use App\Services\EntitlementService;
use App\Services\ProductionSnapshotService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProductionBatchController extends Controller
{
    public function store(
        string $recipe,
        StoreProductionBatchRequest $request,
        CurrentAppUserResolver $currentAppUserResolver,
        EntitlementService $entitlementService,
        ProductionSnapshotService $productionSnapshotService,
    ): RedirectResponse {
        $user = $currentAppUserResolver->resolve();

        abort_unless($user !== null, 403);

        $recipe = Recipe::withoutGlobalScopes()
            ->with('productFamily')
            ->where('public_id', $recipe)
            ->firstOrFail();

        abort_unless($recipe->isAccessibleBy($user), 404);

        $this->authorize('update', $recipe);
        $entitlementService->assertCanCreateProductionBatch($user);

        $validated = $request->validated();

        $version = RecipeVersion::withoutGlobalScopes()
            ->whereKey((int) $validated['recipe_version_id'])
            ->where('recipe_id', $recipe->id)
            ->firstOrFail();

        $productionBatch = $productionSnapshotService->record($recipe, $version, $user, $validated);

        return redirect()
            ->route('production-batches.show', $productionBatch)
            ->with('status', __('batch_log.status.recorded'));
    }

    public function show(ProductionBatch $productionBatch): View
    {
        $this->authorize('view', $productionBatch);

        $productionBatch->load(['recipe', 'recipeVersion', 'ingredients.ingredient', 'packagingItems']);

        return view('production-batches.show', [
            'productionBatch' => $productionBatch,
        ]);
    }

    public function update(
        ProductionBatch $productionBatch,
        UpdateProductionBatchAnnotationsRequest $request,
    ): RedirectResponse {
        $this->authorize('update', $productionBatch);

        $validated = $request->validated();
        DB::transaction(function () use ($productionBatch, $validated): void {
            $productionBatch = $this->lockBatch($productionBatch);
            $this->authorize('update', $productionBatch);
            $updates = [];

            foreach (['production_batch_number', 'production_notes'] as $field) {
                if (array_key_exists($field, $validated)) {
                    $updates[$field] = $validated[$field];
                }
            }

            if ($updates !== []) {
                $productionBatch->update($updates);
            }

            $ingredientLotNumbers = $validated['ingredient_lot_numbers'] ?? [];

            if (is_array($ingredientLotNumbers)) {
                $productionBatch->ingredients()->get()->each(function ($ingredient) use ($ingredientLotNumbers): void {
                    $lotKey = implode(':', [
                        $ingredient->ingredient_id,
                        $ingredient->phase_key,
                        $ingredient->position,
                    ]);

                    if (array_key_exists($lotKey, $ingredientLotNumbers)) {
                        $lotNumber = trim((string) $ingredientLotNumbers[$lotKey]);

                        $ingredient->update([
                            'ingredient_lot_number' => $lotNumber === '' ? null : $lotNumber,
                        ]);
                    }
                });
            }
        }, attempts: 5);

        return redirect()
            ->route('production-batches.show', $productionBatch)
            ->with('status', __('batch_log.status.notes_updated'));
    }

    public function print(ProductionBatch $productionBatch): View
    {
        $this->authorize('view', $productionBatch);

        $productionBatch->load(['ingredients.ingredient', 'packagingItems']);

        return view('production-batches.print', [
            'productionBatch' => $productionBatch,
        ]);
    }

    public function destroy(ProductionBatch $productionBatch, Request $request): RedirectResponse
    {
        $this->authorize('delete', $productionBatch);

        $recipe = $productionBatch->recipe;
        $batchLabel = $productionBatch->production_batch_number ?: $productionBatch->recipe_name;

        DB::transaction(function () use ($productionBatch): void {
            $productionBatch = $this->lockBatch($productionBatch);
            $this->authorize('delete', $productionBatch);
            $productionBatch->delete();
        }, attempts: 5);

        $redirect = match (true) {
            $request->string('return')->toString() === 'index' => redirect()->route('production-batches.index'),
            $recipe instanceof Recipe => redirect()->route('recipes.saved', ['recipe' => $recipe, 'tab' => 'batches']),
            default => redirect()->route('production-batches.index'),
        };

        return $redirect->with('status', __('batch_log.status.deleted', ['batch' => $batchLabel]));
    }

    private function lockBatch(ProductionBatch $batch): ProductionBatch
    {
        if ($batch->workspace_id !== null) {
            Workspace::withoutGlobalScopes()->whereKey($batch->workspace_id)->lockForUpdate()->firstOrFail();
        }

        return ProductionBatch::query()->lockForUpdate()->findOrFail($batch->id);
    }
}
