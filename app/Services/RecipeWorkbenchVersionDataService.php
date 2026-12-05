<?php

namespace App\Services;

use App\Models\Ingredient;
use App\Models\ProductSize;
use App\Models\Recipe;
use App\Models\RecipePhase;
use App\Models\RecipeVersion;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class RecipeWorkbenchVersionDataService
{
    public function __construct(
        private readonly RecipeWorkbenchVersionPayloadMapper $recipeWorkbenchVersionPayloadMapper,
        private readonly RecipeWorkbenchPreviewService $recipeWorkbenchPreviewService,
        private readonly RecipeWorkbenchPhaseBlueprints $recipeWorkbenchPhaseBlueprints,
    ) {}

    /**
     * @return array<string, mixed>|null
     */
    public function currentVersionPayload(?Recipe $recipe): ?array
    {
        $version = $this->currentOrLatestVersion($recipe);

        return $version instanceof RecipeVersion
            ? $this->payloadForVersion($version)
            : null;
    }

    /**
     * Builds the initial workbench payload from the catalog that the page already
     * loaded, avoiding a second copy of the ingredient chemistry graph.
     *
     * @param  array<int, array<string, mixed>>  $ingredientCatalog
     * @return array<string, mixed>|null
     */
    public function currentVersionPayloadUsingCatalog(?Recipe $recipe, array $ingredientCatalog): ?array
    {
        $version = $this->currentOrLatestVersionUsingCatalog($recipe);

        if (! $version instanceof RecipeVersion) {
            return null;
        }

        $catalogByIngredientId = collect($ingredientCatalog)
            ->keyBy('ingredient_id')
            ->all();
        $ingredientIds = $version->phases
            ->flatMap(fn ($phase) => $phase->items)
            ->pluck('ingredient_id')
            ->filter()
            ->unique()
            ->values();
        $missingIngredientIds = $ingredientIds
            ->diff(array_keys($catalogByIngredientId))
            ->values();

        if ($missingIngredientIds->isNotEmpty()) {
            Ingredient::withoutGlobalScopes()
                ->with(['sapProfile', 'fattyAcidEntries.fattyAcid'])
                ->whereKey($missingIngredientIds->all())
                ->get()
                ->each(function (Ingredient $ingredient) use (&$catalogByIngredientId): void {
                    $catalogByIngredientId[$ingredient->id] = $this->fallbackCatalogIngredient($ingredient);
                });
        }

        return $this->recipeWorkbenchVersionPayloadMapper->toWorkbenchPayload(
            $version,
            $this->recipeWorkbenchPhaseBlueprints->all($recipe?->productFamily),
            $this->catalogReviewStateForIngredientIds($version, $ingredientIds->all(), $catalogByIngredientId),
            $catalogByIngredientId,
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function currentVersionOnlyPayload(?Recipe $recipe): ?array
    {
        $version = $this->currentVersion($recipe);

        return $version instanceof RecipeVersion
            ? $this->payloadForVersion($version)
            : null;
    }

    /**
     * @return array{draft: array<string, mixed>, calculation: array<string, mixed>|null, labeling: array<string, mixed>, restrictions: array<string, mixed>}|null
     */
    public function currentVersionSnapshot(?Recipe $recipe): ?array
    {
        $version = $this->currentOrLatestVersion($recipe);

        return $version instanceof RecipeVersion
            ? $this->snapshotForVersion($version)
            : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function latestPublishedPayload(?Recipe $recipe): ?array
    {
        $version = $this->latestPublishedVersion($recipe);

        return $version instanceof RecipeVersion
            ? $this->payloadForVersion($version)
            : null;
    }

    /**
     * @return array{draft: array<string, mixed>, calculation: array<string, mixed>|null, labeling: array<string, mixed>, restrictions: array<string, mixed>}|null
     */
    public function latestPublishedSnapshot(?Recipe $recipe): ?array
    {
        $version = $this->latestPublishedVersion($recipe);

        return $version instanceof RecipeVersion
            ? $this->snapshotForVersion($version)
            : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function versionPayload(?Recipe $recipe, int $versionId): ?array
    {
        $version = $this->versionForRecipe($recipe, $versionId);

        return $version instanceof RecipeVersion
            ? $this->payloadForVersion($version)
            : null;
    }

    /**
     * @return array{draft: array<string, mixed>, calculation: array<string, mixed>|null, labeling: array<string, mixed>, restrictions: array<string, mixed>}|null
     */
    public function versionSnapshot(?Recipe $recipe, int $versionId): ?array
    {
        $version = $this->versionForRecipe($recipe, $versionId);

        return $version instanceof RecipeVersion
            ? $this->snapshotForVersion($version)
            : null;
    }

    /**
     * @param  Collection<int, ProductSize>|null  $versionSizes
     * @return array{draft: array<string, mixed>, calculation: array<string, mixed>|null, labeling: array<string, mixed>, restrictions: array<string, mixed>}
     */
    public function snapshotFromVersion(RecipeVersion $version, bool $includeProductSizeUsage = true, ?Collection $versionSizes = null, bool $includeRestrictions = true): array
    {
        $version->loadMissing($this->versionWorkbenchRelations());

        return $this->snapshotForDraft($version, $this->payloadForVersion($version, $includeProductSizeUsage, $versionSizes), $includeRestrictions);
    }

    private function currentOrLatestVersion(?Recipe $recipe): ?RecipeVersion
    {
        if (! $recipe instanceof Recipe) {
            return null;
        }

        return $this->currentVersion($recipe)
            ?? $this->latestPublishedVersion($recipe);
    }

    private function currentOrLatestVersionUsingCatalog(?Recipe $recipe): ?RecipeVersion
    {
        if (! $recipe instanceof Recipe) {
            return null;
        }

        $version = RecipeVersion::withoutGlobalScopes()
            ->where('recipe_id', $recipe->id)
            ->where('is_current', true)
            ->with($this->catalogBackedVersionRelations())
            ->first();

        $version ??= RecipeVersion::withoutGlobalScopes()
            ->where('recipe_id', $recipe->id)
            ->whereNotNull('saved_at')
            ->with($this->catalogBackedVersionRelations())
            ->orderByDesc('saved_at')->orderByDesc('id')
            ->first();

        $version?->setRelation('recipe', $recipe);

        return $version;
    }

    private function currentVersion(?Recipe $recipe): ?RecipeVersion
    {
        if (! $recipe instanceof Recipe) {
            return null;
        }

        $version = RecipeVersion::withoutGlobalScopes()
            ->where('recipe_id', $recipe->id)
            ->where('is_current', true)
            ->with($this->versionWorkbenchRelations())
            ->first();

        $version?->setRelation('recipe', $recipe);

        return $version;
    }

    private function latestPublishedVersion(?Recipe $recipe): ?RecipeVersion
    {
        if (! $recipe instanceof Recipe) {
            return null;
        }

        $version = RecipeVersion::withoutGlobalScopes()
            ->where('recipe_id', $recipe->id)
            ->whereNotNull('saved_at')
            ->with($this->versionWorkbenchRelations())
            ->orderByDesc('saved_at')->orderByDesc('id')
            ->first();

        $version?->setRelation('recipe', $recipe);

        return $version;
    }

    private function versionForRecipe(?Recipe $recipe, int $versionId): ?RecipeVersion
    {
        if (! $recipe instanceof Recipe) {
            return null;
        }

        $version = RecipeVersion::withoutGlobalScopes()
            ->where('recipe_id', $recipe->id)
            ->whereKey($versionId)
            ->with($this->versionWorkbenchRelations())
            ->first();

        $version?->setRelation('recipe', $recipe);

        return $version;
    }

    /**
     * @param  Collection<int, ProductSize>|null  $versionSizes
     * @return array<string, mixed>
     */
    private function payloadForVersion(RecipeVersion $version, bool $includeProductSizeUsage = true, ?Collection $versionSizes = null): array
    {
        return $this->recipeWorkbenchVersionPayloadMapper->toWorkbenchPayload(
            $version,
            $this->recipeWorkbenchPhaseBlueprints->all($version->recipe?->productFamily),
            $this->catalogReviewState($version),
            includeProductSizeUsage: $includeProductSizeUsage,
            versionSizes: $versionSizes,
        );
    }

    /**
     * @param  Collection<int, ProductSize>|null  $versionSizes
     * @return array{draft: array<string, mixed>, calculation: array<string, mixed>|null, labeling: array<string, mixed>, restrictions: array<string, mixed>}
     */
    private function snapshotForVersion(RecipeVersion $version, bool $includeProductSizeUsage = true, ?Collection $versionSizes = null): array
    {
        return $this->snapshotForDraft($version, $this->payloadForVersion($version, $includeProductSizeUsage, $versionSizes));
    }

    /**
     * @param  array<string, mixed>  $draft
     * @return array{draft: array<string, mixed>, calculation: array<string, mixed>|null, labeling: array<string, mixed>, restrictions: array<string, mixed>}
     */
    public function snapshotForDraft(RecipeVersion $version, array $draft, bool $includeRestrictions = true): array
    {
        $ingredientsById = $version->phases
            ->flatMap(fn (RecipePhase $phase) => $phase->items)
            ->pluck('ingredient')
            ->filter()
            ->keyBy('id');

        return $this->recipeWorkbenchPreviewService->snapshotFromPersistedWorkbenchDraft(
            $draft,
            $ingredientsById,
            $includeRestrictions,
        );
    }

    /**
     * @return array<int, string|callable>
     */
    private function versionWorkbenchRelations(): array
    {
        return [
            'regulatoryRegime',
            'phases' => fn ($query) => $query->withoutGlobalScopes()->orderBy('sort_order'),
            'phases.items' => fn ($query) => $query->withoutGlobalScopes()->orderBy('position'),
            'phases.items.ingredient',
            'phases.items.ingredient.sapProfile',
            'phases.items.ingredient.fattyAcidEntries.fattyAcid',
            'phases.items.ingredient.allergenEntries',
            'phases.items.ingredient.ifraCertificates.limits',
            'packagingItems.packagingItem',
        ];
    }

    /**
     * @return array<int, string|callable>
     */
    private function catalogBackedVersionRelations(): array
    {
        return [
            'regulatoryRegime',
            'phases' => fn ($query) => $query->withoutGlobalScopes()->orderBy('sort_order'),
            'phases.items' => fn ($query) => $query->withoutGlobalScopes()->orderBy('position'),
            'packagingItems.packagingItem',
        ];
    }

    /**
     * Review state for the version's linked ingredients, read straight from the
     * database. Used after a review is recorded, when no catalog is at hand.
     *
     * @return array<string, mixed>
     */
    public function catalogReviewStateForVersion(RecipeVersion $version): array
    {
        $ingredientIds = DB::table('recipe_items')
            ->where('recipe_version_id', $version->id)
            ->distinct()
            ->pluck('ingredient_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        return $this->catalogReviewStateForIngredientIds($version, $ingredientIds);
    }

    /**
     * @return array<string, mixed>
     */
    private function catalogReviewState(RecipeVersion $version): array
    {
        $changes = [];

        foreach ($version->phases->flatMap(fn (RecipePhase $phase) => $phase->items) as $item) {
            $changedAt = $item->ingredient?->output_changed_at;

            if (! $changedAt instanceof Carbon) {
                continue;
            }

            $ingredientId = (int) $item->ingredient_id;

            if (! isset($changes[$ingredientId]) || $changedAt->gt($changes[$ingredientId]['changed_at'])) {
                $changes[$ingredientId] = [
                    'name' => $item->ingredient->localizedDisplayName(),
                    'changed_at' => $changedAt,
                ];
            }
        }

        return $this->catalogReviewStateFromChanges($version, $changes);
    }

    /**
     * @param  array<int, int>  $ingredientIds
     * @param  array<int, array<string, mixed>>  $catalogByIngredientId
     * @return array<string, mixed>
     */
    private function catalogReviewStateForIngredientIds(RecipeVersion $version, array $ingredientIds, array $catalogByIngredientId = []): array
    {
        $changedAtByIngredientId = $this->latestCatalogChangesByIngredient($ingredientIds);
        $reviewedAt = $version->catalog_reviewed_at;
        $unnamedChangedIds = collect($changedAtByIngredientId)
            ->filter(fn (Carbon $changedAt, int $ingredientId): bool => $reviewedAt !== null
                && $changedAt->gt($reviewedAt)
                && ! isset($catalogByIngredientId[$ingredientId]['name']))
            ->keys();
        $names = $unnamedChangedIds->isEmpty()
            ? collect()
            : Ingredient::withoutGlobalScopes()
                ->whereKey($unnamedChangedIds->all())
                ->get()
                ->mapWithKeys(fn (Ingredient $ingredient): array => [$ingredient->id => $ingredient->localizedDisplayName()]);

        $changes = collect($changedAtByIngredientId)
            ->map(fn (Carbon $changedAt, int $ingredientId): array => [
                'name' => $catalogByIngredientId[$ingredientId]['name'] ?? $names->get($ingredientId),
                'changed_at' => $changedAt,
            ])
            ->all();

        return $this->catalogReviewStateFromChanges($version, $changes);
    }

    /**
     * When each ingredient's label, chemistry or compliance data last changed,
     * as tracked by IngredientOutputFingerprint.
     *
     * @param  array<int, int>  $ingredientIds
     * @return array<int, Carbon>
     */
    private function latestCatalogChangesByIngredient(array $ingredientIds): array
    {
        if ($ingredientIds === []) {
            return [];
        }

        return DB::table('ingredients')
            ->whereIn('id', $ingredientIds)
            ->whereNotNull('output_changed_at')
            ->pluck('output_changed_at', 'id')
            ->mapWithKeys(fn (string $changedAt, int|string $ingredientId): array => [(int) $ingredientId => Carbon::parse($changedAt)])
            ->all();
    }

    /**
     * @param  array<int, array{name: string|null, changed_at: Carbon}>  $changes
     * @return array{needs_review: bool, reviewed_at: string|null, latest_ingredient_change_at: string|null, changed_ingredients: list<array{ingredient_id: int, name: string|null, changed_at: string}>, message: string}
     */
    private function catalogReviewStateFromChanges(RecipeVersion $version, array $changes): array
    {
        $reviewedAt = $version->catalog_reviewed_at;
        $latestIngredientChangeAt = collect($changes)->pluck('changed_at')->sortDesc()->first();
        $needsReview = $reviewedAt === null
            || ($latestIngredientChangeAt !== null && $latestIngredientChangeAt->gt($reviewedAt));
        $changedIngredients = $reviewedAt === null
            ? []
            : collect($changes)
                ->filter(fn (array $change): bool => $change['changed_at']->gt($reviewedAt))
                ->sortByDesc(fn (array $change): int => $change['changed_at']->getTimestamp())
                ->map(fn (array $change, int $ingredientId): array => [
                    'ingredient_id' => $ingredientId,
                    'name' => $change['name'],
                    'changed_at' => $change['changed_at']->toIso8601String(),
                ])
                ->values()
                ->all();

        return [
            'needs_review' => $needsReview,
            'reviewed_at' => $reviewedAt?->toIso8601String(),
            'latest_ingredient_change_at' => $latestIngredientChangeAt?->toIso8601String(),
            'changed_ingredients' => $changedIngredients,
            'message' => match (true) {
                $reviewedAt === null => __('workbench.catalog_review.never_reviewed'),
                $needsReview => __('workbench.catalog_review.needs_review'),
                default => __('workbench.catalog_review.up_to_date'),
            },
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function fallbackCatalogIngredient(Ingredient $ingredient): array
    {
        $sapProfile = $ingredient->sapProfile;

        return [
            'ingredient_id' => $ingredient->id,
            'name' => $ingredient->display_name,
            'is_user_owned' => $ingredient->owner_type !== null,
            'inci_name' => $ingredient->inci_name,
            'category' => $ingredient->category?->value,
            'soap_inci_naoh_name' => $ingredient->soap_inci_naoh_name,
            'soap_inci_koh_name' => $ingredient->soap_inci_koh_name,
            'koh_sap_value' => $sapProfile?->koh_sap_value === null ? null : (float) $sapProfile->koh_sap_value,
            'naoh_sap_value' => $sapProfile?->naoh_sap_value,
            'fatty_acid_profile' => $ingredient->normalizedFattyAcidProfile(),
        ];
    }
}
