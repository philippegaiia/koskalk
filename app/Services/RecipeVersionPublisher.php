<?php

namespace App\Services;

use App\Models\ProductFamily;
use App\Models\Recipe;
use App\Models\RecipeVersion;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;

class RecipeVersionPublisher
{
    public function __construct(
        private readonly RecipeVersionRecordService $recipeVersionRecordService,
        private readonly RecipeVersionStructureSynchronizer $recipeVersionStructureSynchronizer,
        private readonly RecipeVersionCostingSynchronizer $recipeVersionCostingSynchronizer,
        private readonly RecipeSopSnapshotService $recipeSopSnapshotService,
        private readonly RecipeSopMediaAssetSynchronizer $recipeSopMediaAssetSynchronizer,
        private readonly RecipeMediaRollbackGuard $recipeMediaRollbackGuard,
    ) {}

    /**
     * @param  array<string, mixed>  $normalizedPayload
     */
    public function publish(
        User $user,
        ProductFamily $productFamily,
        array $normalizedPayload,
        ?Recipe $recipe = null,
        ?Closure $preparePayloadForRecipe = null,
        ?Closure $onRecipeCreated = null,
    ): RecipeVersion {
        $isNewRecipe = ! $recipe instanceof Recipe;

        return $this->recipeMediaRollbackGuard->run(
            $isNewRecipe,
            function () use (&$recipe): ?Recipe {
                return $recipe;
            },
            function () use (&$recipe, $isNewRecipe, $normalizedPayload, $onRecipeCreated, $preparePayloadForRecipe, $productFamily, $user): RecipeVersion {
                return DB::transaction(function () use (&$recipe, $isNewRecipe, $normalizedPayload, $onRecipeCreated, $preparePayloadForRecipe, $productFamily, $user): RecipeVersion {
                    $recipe ??= $this->recipeVersionRecordService->createRecipe(
                        $user,
                        $productFamily,
                        $normalizedPayload['name'],
                        $normalizedPayload['product_type_id'] ?? null,
                    );

                    if ($isNewRecipe && $onRecipeCreated instanceof Closure) {
                        $onRecipeCreated($recipe);
                    }

                    if ($preparePayloadForRecipe instanceof Closure) {
                        $normalizedPayload = $preparePayloadForRecipe($recipe, $normalizedPayload);
                    }

                    $this->recipeSopMediaAssetSynchronizer->syncRecipeUsages(
                        $user,
                        $recipe,
                        $normalizedPayload['manufacturing_instructions'] ?? null,
                    );

                    $version = RecipeVersion::withoutGlobalScopes()
                        ->where('recipe_id', $recipe->id)
                        ->where('is_current', true)
                        ->first();

                    if (! $version instanceof RecipeVersion) {
                        $version = new RecipeVersion;
                        $version->recipe()->associate($recipe);
                        $version->version_number = $this->recipeVersionRecordService->nextVersionNumber($recipe);
                    }

                    $this->recipeVersionRecordService->fillVersion(
                        $version,
                        $recipe,
                        $user,
                        $normalizedPayload,
                        markSaved: true,
                    );
                    $version->save();
                    $this->recipeVersionStructureSynchronizer->sync($version, $user, $normalizedPayload);
                    $this->recipeVersionCostingSynchronizer->reconcileExistingFormulaCosting($version, $user);
                    $this->recipeSopSnapshotService->copySopMediaAssets($recipe, $version);

                    return $version->fresh($this->recipeVersionRecordService->freshWorkbenchRelations());
                });
            },
        );
    }
}
