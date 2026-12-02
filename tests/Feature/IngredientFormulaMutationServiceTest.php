<?php

use App\Enums\IngredientCategory;
use App\Enums\IngredientRemovalOutcome;
use App\Enums\OwnerType;
use App\Enums\Visibility;
use App\Enums\WorkspaceMemberRole;
use App\Models\Ingredient;
use App\Models\IngredientComponent;
use App\Models\IngredientSapProfile;
use App\Models\IngredientTranslation;
use App\Models\Recipe;
use App\Models\RecipeItem;
use App\Models\RecipePhase;
use App\Models\RecipeVersion;
use App\Models\RecipeVersionCosting;
use App\Models\RecipeVersionCostingItem;
use App\Models\SupportedLocale;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\FormulaMaterialMutationGuard;
use App\Services\IngredientCompositeDependencyService;
use App\Services\IngredientFormulaMutationService;
use App\Services\RetriableDatabaseTransaction;
use App\Services\WorkspaceProvisioner;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

it('indexes reverse composite dependency lookups', function (): void {
    $componentIngredientIndex = collect(Schema::getIndexes('ingredient_components'))
        ->first(fn (array $index): bool => $index['columns'] === ['component_ingredient_id']);

    expect($componentIngredientIndex)->not->toBeNull();
});

it('uses bounded deadlock retries for both ingredient mutation transactions', function (): void {
    $user = User::factory()->create();
    $replacementSource = privateMutationIngredient($user, IngredientCategory::Other, 'Replacement Source');
    $replacement = privateMutationIngredient($user, IngredientCategory::Other, 'Replacement');
    $removalSource = privateMutationIngredient($user, IngredientCategory::Other, 'Removal Source');

    $database = Mockery::mock(DatabaseManager::class);
    $database
        ->shouldReceive('transaction')
        ->twice()
        ->with(Mockery::type(Closure::class), 3)
        ->andReturn(IngredientRemovalOutcome::Deleted, null);

    $service = new IngredientFormulaMutationService(
        app(IngredientCompositeDependencyService::class),
        new RetriableDatabaseTransaction($database),
        app(FormulaMaterialMutationGuard::class),
    );
    $service->replaceEverywhereAndDelete($user, $replacementSource, $replacement);
    $service->removeEverywhereAndDelete($user, $removalSource);

    expect($replacementSource->fresh())->not->toBeNull()
        ->and($removalSource->fresh())->not->toBeNull();
});

it('eager loads localized names for visible blocked composite ingredients', function (): void {
    app()->setLocale('fr');
    SupportedLocale::factory()->create(['code' => 'fr']);

    $user = User::factory()->create();
    $source = privateMutationIngredient($user, IngredientCategory::Other, 'Source');
    $translatedNames = collect(range(1, 3))->map(function (int $number) use ($source): string {
        $parent = Ingredient::factory()->create([
            'category' => IngredientCategory::Other,
            'display_name' => 'Platform Composite '.$number,
        ]);
        IngredientComponent::factory()->create([
            'ingredient_id' => $parent->id,
            'component_ingredient_id' => $source->id,
        ]);
        $translatedName = 'Mélange plateforme '.$number;
        IngredientTranslation::factory()->for($parent)->create([
            'locale' => 'fr',
            'display_name' => $translatedName,
        ]);

        return $translatedName;
    });

    DB::flushQueryLog();
    DB::enableQueryLog();

    $impact = app(IngredientFormulaMutationService::class)->impact($user, $source);
    $queriesAfterImpact = count(DB::getQueryLog());
    $localizedNames = $impact['blocked_composites']->map->localizedDisplayName();
    $queriesAfterNames = count(DB::getQueryLog());

    DB::disableQueryLog();

    expect($impact['blocked_composites'])->toHaveCount(3)
        ->and($impact['blocked_composites']->every(fn (Ingredient $composite): bool => $composite->relationLoaded('translations')))->toBeTrue()
        ->and($localizedNames->all())->toEqualCanonicalizing($translatedNames->all())
        ->and($queriesAfterNames)->toBe($queriesAfterImpact);
});

it('counts distinct formulas across current backup and archived versions', function (): void {
    // Exercise retained formula copies on the pre-collapse schema.
    (require database_path('migrations/2026_12_02_063022_add_unique_recipe_id_to_recipe_versions.php'))->down();

    $user = User::factory()->create();
    $source = privateMutationIngredient($user, IngredientCategory::AromaticMaterials, 'Lavender');
    $recipe = privateMutationRecipe($user, 'Lavender Soap');

    $currentVersion = privateMutationVersion($user, $recipe, isCurrent: true, versionNumber: 3);
    privateMutationItem($user, $source, $currentVersion);

    $backupVersion = privateMutationVersion($user, $recipe, isCurrent: false, versionNumber: 2);
    privateMutationItem($user, $source, $backupVersion);
    privateMutationCostingItem($user, $source, $backupVersion);

    $archivedRecipe = privateMutationRecipe($user, 'Archived Lavender Soap', archived: true);
    $archivedVersion = privateMutationVersion($user, $archivedRecipe, isCurrent: false);
    privateMutationCostingItem($user, $source, $archivedVersion);

    $impact = app(IngredientFormulaMutationService::class)->impact($user, $source);

    expect($impact['formula_count'])->toBe(2)
        ->and($impact['editable_recipes']->pluck('id')->all())
        ->toEqualCanonicalizing([$recipe->id, $archivedRecipe->id])
        ->and($impact['recipes']->pluck('id')->all())
        ->toEqualCanonicalizing([$recipe->id, $archivedRecipe->id]);
});

it('separates editable and inaccessible formulas without leaking inaccessible records', function (): void {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $source = privateMutationIngredient($user, IngredientCategory::Other, 'Silk');

    $editableRecipe = privateMutationRecipe($user, 'Editable Formula');
    privateMutationItem($user, $source, privateMutationVersion($user, $editableRecipe));

    $workspaceOwner = User::factory()->create();
    $workspace = Workspace::factory()->for($workspaceOwner, 'owner')->create();
    WorkspaceMember::factory()->for($workspace)->for($user)->create([
        'role' => WorkspaceMemberRole::Viewer,
    ]);
    $visibleBlockedRecipe = Recipe::factory()->create([
        'owner_type' => OwnerType::Workspace,
        'owner_id' => $workspace->id,
        'workspace_id' => $workspace->id,
        'visibility' => Visibility::Workspace,
        'name' => 'Visible Blocked Formula',
    ]);
    $visibleBlockedVersion = RecipeVersion::factory()->create([
        'recipe_id' => $visibleBlockedRecipe->id,
        'owner_type' => OwnerType::Workspace,
        'owner_id' => $workspace->id,
        'workspace_id' => $workspace->id,
        'visibility' => Visibility::Workspace,
    ]);
    RecipeItem::factory()->create([
        'recipe_version_id' => $visibleBlockedVersion->id,
        'recipe_phase_id' => null,
        'ingredient_id' => $source->id,
        'owner_type' => OwnerType::Workspace,
        'owner_id' => $workspace->id,
        'workspace_id' => $workspace->id,
        'visibility' => Visibility::Workspace,
    ]);

    $inaccessibleRecipe = privateMutationRecipe($otherUser, 'Secret Formula');
    privateMutationItem($otherUser, $source, privateMutationVersion($otherUser, $inaccessibleRecipe));

    $impact = app(IngredientFormulaMutationService::class)->impact($user, $source);

    expect($impact['formula_count'])->toBe(3)
        ->and($impact['editable_recipes']->pluck('id')->all())->toBe([$editableRecipe->id])
        ->and($impact['blocked_recipes'])->toBeEmpty()
        ->and($impact['inaccessible_blocked_count'])->toBe(2)
        ->and($impact['editable_recipes']->contains('id', $visibleBlockedRecipe->id))->toBeFalse()
        ->and($impact['editable_recipes']->contains('id', $inaccessibleRecipe->id))->toBeFalse()
        ->and($impact['blocked_recipes']->contains('id', $inaccessibleRecipe->id))->toBeFalse();
});

it('reuses policy decisions for formulas with the same authorization context', function (): void {
    $singleUser = User::factory()->create();
    $singleWorkspace = Workspace::factory()->create();
    WorkspaceMember::factory()->for($singleWorkspace)->for($singleUser)->create([
        'role' => WorkspaceMemberRole::Viewer,
    ]);
    $singleSource = privateMutationIngredient($singleUser, IngredientCategory::Other, 'Single Source');
    workspaceMutationRecipeWithItem($singleWorkspace, $singleSource, 'Single Formula');

    $repeatedUser = User::factory()->create();
    $repeatedWorkspace = Workspace::factory()->create();
    WorkspaceMember::factory()->for($repeatedWorkspace)->for($repeatedUser)->create([
        'role' => WorkspaceMemberRole::Viewer,
    ]);
    $repeatedSource = privateMutationIngredient($repeatedUser, IngredientCategory::Other, 'Repeated Source');

    foreach (range(1, 3) as $formulaNumber) {
        workspaceMutationRecipeWithItem($repeatedWorkspace, $repeatedSource, "Repeated Formula {$formulaNumber}");
    }

    $authorizationQueries = [];
    DB::listen(function ($query) use (&$authorizationQueries): void {
        if (
            str_contains($query->sql, '"workspaces"')
            || str_contains($query->sql, '"workspace_members"')
        ) {
            $authorizationQueries[] = $query->sql;
        }
    });

    $service = app(IngredientFormulaMutationService::class);
    $singleImpact = $service->impact($singleUser, $singleSource);
    $singleContextQueryCount = count($authorizationQueries);
    $repeatedImpact = $service->impact($repeatedUser, $repeatedSource);
    $repeatedContextQueryCount = count($authorizationQueries) - $singleContextQueryCount;

    expect($singleImpact['formula_count'])->toBe(1)
        ->and($repeatedImpact['formula_count'])->toBe(3)
        ->and($repeatedImpact['editable_recipes'])->toBeEmpty()
        ->and($repeatedImpact['blocked_recipes'])->toBeEmpty()
        ->and($repeatedImpact['inaccessible_blocked_count'])->toBe(3)
        ->and($singleContextQueryCount)->toBeGreaterThan(0)
        ->and($repeatedContextQueryCount)->toBeLessThanOrEqual($singleContextQueryCount);
});

it('allows replacements across the aromatic category family', function (): void {
    $user = User::factory()->create();
    $source = privateMutationIngredient($user, IngredientCategory::AromaticMaterials, 'Lavender');
    $essentialOil = privateMutationIngredient($user, IngredientCategory::AromaticMaterials, 'Lavandin Super');
    $fragranceOil = Ingredient::factory()->create([
        'category' => IngredientCategory::AromaticMaterials,
        'display_name' => 'Lavender Fragrance',
    ]);
    $co2Extract = Ingredient::factory()->create([
        'category' => IngredientCategory::AromaticMaterials,
        'display_name' => 'Lavender CO2',
    ]);
    $clay = Ingredient::factory()->create([
        'category' => IngredientCategory::MineralsSaltsPowders,
        'display_name' => 'White Clay',
    ]);

    $candidateIds = app(IngredientFormulaMutationService::class)
        ->replacementCandidates($user, $source)
        ->pluck('id')
        ->all();

    expect($candidateIds)->toContain($essentialOil->id, $fragranceOil->id, $co2Extract->id)
        ->not->toContain($source->id, $clay->id);
});

it('loads localized replacement names without candidate-count query growth', function (): void {
    app()->setLocale('fr');
    SupportedLocale::factory()->create(['code' => 'fr']);

    $user = User::factory()->create();
    $source = privateMutationIngredient($user, IngredientCategory::AromaticMaterials, 'Original Lavender');
    $translatedNames = collect(range(1, 5))->map(function (int $number): string {
        $ingredient = Ingredient::factory()->create([
            'category' => IngredientCategory::AromaticMaterials,
            'display_name' => 'Fragrance '.$number,
        ]);
        $translatedName = 'Parfum '.$number;

        IngredientTranslation::factory()
            ->for($ingredient)
            ->create([
                'locale' => 'fr',
                'display_name' => $translatedName,
            ]);

        return $translatedName;
    });

    DB::flushQueryLog();
    DB::enableQueryLog();

    $candidates = app(IngredientFormulaMutationService::class)->replacementCandidates($user, $source);
    $queriesAfterCandidateFetch = count(DB::getQueryLog());
    $localizedNames = $candidates->map->localizedDisplayName();
    $queriesAfterRenderingNames = count(DB::getQueryLog());

    DB::disableQueryLog();

    expect($candidates)->toHaveCount(5)
        ->and($candidates->every(fn (Ingredient $candidate): bool => $candidate->relationLoaded('translations')))->toBeTrue()
        ->and($localizedNames->all())->toEqualCanonicalizing($translatedNames->all())
        ->and($queriesAfterRenderingNames)->toBe($queriesAfterCandidateFetch);
});

it('restricts ordinary replacements to the same category', function (): void {
    $user = User::factory()->create();
    $source = privateMutationIngredient($user, IngredientCategory::MineralsSaltsPowders, 'Rose Clay');
    $clay = Ingredient::factory()->create(['category' => IngredientCategory::MineralsSaltsPowders]);
    $additive = Ingredient::factory()->create(['category' => IngredientCategory::Other]);

    $candidateIds = app(IngredientFormulaMutationService::class)
        ->replacementCandidates($user, $source)
        ->pluck('id')
        ->all();

    expect($candidateIds)->toContain($clay->id)
        ->not->toContain($additive->id);
});

it('requires a soap eligible carrier replacement when the source is used in saponified oils', function (IngredientCategory $category, string $name): void {
    $user = User::factory()->create();
    $source = privateMutationIngredient($user, $category, $name);
    $recipe = privateMutationRecipe($user, 'Soap Formula');
    $version = privateMutationVersion($user, $recipe);
    privateMutationItem($user, $source, $version, phaseSlug: 'saponified_oils');

    $carrierWithoutSap = Ingredient::factory()->create([
        'category' => $category,
        'is_soap_saponification_trusted' => true,
    ]);
    $carrierWithSap = Ingredient::factory()->create([
        'category' => $category,
        'is_soap_saponification_trusted' => true,
    ]);
    IngredientSapProfile::factory()->for($carrierWithSap)->create(['koh_sap_value' => 0.19]);

    $service = app(IngredientFormulaMutationService::class);
    $impact = $service->impact($user, $source);
    $candidateIds = $service->replacementCandidates($user, $source)->pluck('id')->all();

    expect($impact['requires_soap_carrier'])->toBeTrue()
        ->and($candidateIds)->toContain($carrierWithSap->id)
        ->not->toContain($carrierWithoutSap->id);
})->with([
    'carrier oil' => [IngredientCategory::Lipids, 'Olive Oil'],
    'liquid wax' => [IngredientCategory::Waxes, 'Jojoba Oil'],
]);

it('allows a non sap carrier replacement outside saponified oils', function (): void {
    $user = User::factory()->create();
    $source = privateMutationIngredient($user, IngredientCategory::Lipids, 'Jojoba Oil');
    $recipe = privateMutationRecipe($user, 'Anhydrous Formula');
    $version = privateMutationVersion($user, $recipe);
    privateMutationItem($user, $source, $version, phaseSlug: 'additives');

    $carrierWithoutSap = Ingredient::factory()->create([
        'category' => IngredientCategory::Lipids,
        'is_soap_saponification_trusted' => false,
    ]);
    $nonCarrier = Ingredient::factory()->create([
        'category' => IngredientCategory::Other,
    ]);

    $service = app(IngredientFormulaMutationService::class);
    $impact = $service->impact($user, $source);
    $candidateIds = $service->replacementCandidates($user, $source)->pluck('id')->all();

    expect($impact['requires_soap_carrier'])->toBeFalse()
        ->and($candidateIds)->toContain($carrierWithoutSap->id)
        ->not->toContain($nonCarrier->id);
});

it('returns only active accessible replacement candidates', function (): void {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $source = privateMutationIngredient($user, IngredientCategory::Other, 'Source Additive');
    $ownedCandidate = privateMutationIngredient($user, IngredientCategory::Other, 'Owned Candidate');
    $platformCandidate = Ingredient::factory()->create([
        'category' => IngredientCategory::Other,
        'display_name' => 'Platform Candidate',
    ]);
    $inactiveCandidate = privateMutationIngredient($user, IngredientCategory::Other, 'Inactive Candidate', false);
    $inaccessibleCandidate = privateMutationIngredient($otherUser, IngredientCategory::Other, 'Other Private Candidate');

    $candidateIds = app(IngredientFormulaMutationService::class)
        ->replacementCandidates($user, $source)
        ->pluck('id')
        ->all();

    expect($candidateIds)->toContain($ownedCandidate->id, $platformCandidate->id)
        ->not->toContain($source->id, $inactiveCandidate->id, $inaccessibleCandidate->id);
});

it('replaces direct composite components while preserving metadata and invalidating nested formula versions', function (): void {
    $user = User::factory()->create();
    $source = privateMutationIngredient($user, IngredientCategory::Other, 'Old Extract');
    $replacement = privateMutationIngredient($user, IngredientCategory::Other, 'New Extract');
    $directParent = privateMutationIngredient($user, IngredientCategory::Other, 'Direct Blend');
    $nestedParent = privateMutationIngredient($user, IngredientCategory::Other, 'Nested Blend');
    $component = IngredientComponent::factory()->create([
        'ingredient_id' => $directParent->id,
        'component_ingredient_id' => $source->id,
        'percentage_in_parent' => 37.125,
        'sort_order' => 4,
        'source_notes' => 'Supplier declaration',
        'source_data' => ['document' => 'spec-42'],
    ]);
    IngredientComponent::factory()->create([
        'ingredient_id' => $nestedParent->id,
        'component_ingredient_id' => $directParent->id,
    ]);
    $version = privateMutationVersion($user, privateMutationRecipe($user, 'Nested Composite Formula'));
    $version->update(generatedIngredientListState());
    $parentFormulaItem = privateMutationItem($user, $nestedParent, $version);
    $parentCostingItem = privateMutationCostingItem($user, $nestedParent, $version);

    $impact = app(IngredientFormulaMutationService::class)->impact($user, $source);

    expect($impact['formula_count'])->toBe(1)
        ->and($impact['composite_count'])->toBe(2)
        ->and($impact['editable_composites']->modelKeys())->toEqualCanonicalizing([$directParent->id, $nestedParent->id]);

    app(IngredientFormulaMutationService::class)
        ->replaceEverywhereAndDelete($user, $source, $replacement);

    $component->refresh();

    expect($source->fresh())->toBeNull()
        ->and($component->ingredient_id)->toBe($directParent->id)
        ->and($component->component_ingredient_id)->toBe($replacement->id)
        ->and((float) $component->percentage_in_parent)->toBe(37.125)
        ->and($component->sort_order)->toBe(4)
        ->and($component->source_notes)->toBe('Supplier declaration')
        ->and($component->source_data)->toBe(['document' => 'spec-42'])
        ->and($parentFormulaItem->fresh()->ingredient_id)->toBe($nestedParent->id)
        ->and($parentCostingItem->fresh()->ingredient_id)->toBe($nestedParent->id)
        ->and($version->fresh()->final_ingredient_list)->toBeNull();
});

it('requires a soap eligible carrier when an ancestor composite is used in saponified oils', function (): void {
    $user = User::factory()->create();
    $source = privateMutationIngredient($user, IngredientCategory::Lipids, 'Old Carrier');
    $parent = privateMutationIngredient($user, IngredientCategory::Lipids, 'Carrier Blend');
    IngredientComponent::factory()->create([
        'ingredient_id' => $parent->id,
        'component_ingredient_id' => $source->id,
    ]);
    $version = privateMutationVersion($user, privateMutationRecipe($user, 'Composite Soap'));
    privateMutationItem($user, $parent, $version, phaseSlug: 'saponified_oils');
    $carrierWithoutSap = privateMutationIngredient($user, IngredientCategory::Lipids, 'Wax Carrier');
    $carrierWithSap = privateMutationIngredient($user, IngredientCategory::Lipids, 'Soap Carrier');
    $carrierWithSap->update(['is_soap_saponification_trusted' => true]);
    IngredientSapProfile::factory()->for($carrierWithSap)->create(['koh_sap_value' => 0.19]);

    $service = app(IngredientFormulaMutationService::class);
    $impact = $service->impact($user, $source);
    $candidateIds = $service->replacementCandidates($user, $source)->modelKeys();

    expect($impact['requires_soap_carrier'])->toBeTrue()
        ->and($candidateIds)->toContain($carrierWithSap->id)
        ->not->toContain($carrierWithoutSap->id, $parent->id);
});

it('removes direct composite rows while retaining ancestor ingredients and unrelated components', function (): void {
    $user = User::factory()->create();
    $source = privateMutationIngredient($user, IngredientCategory::Other, 'Obsolete Extract');
    $other = privateMutationIngredient($user, IngredientCategory::Other, 'Stable Extract');
    $directParent = privateMutationIngredient($user, IngredientCategory::Other, 'Direct Blend');
    $nestedParent = privateMutationIngredient($user, IngredientCategory::Other, 'Nested Blend');
    $removedComponent = IngredientComponent::factory()->create([
        'ingredient_id' => $directParent->id,
        'component_ingredient_id' => $source->id,
    ]);
    $retainedComponent = IngredientComponent::factory()->create([
        'ingredient_id' => $directParent->id,
        'component_ingredient_id' => $other->id,
    ]);
    IngredientComponent::factory()->create([
        'ingredient_id' => $nestedParent->id,
        'component_ingredient_id' => $directParent->id,
    ]);
    $version = privateMutationVersion($user, privateMutationRecipe($user, 'Nested Composite Formula'));
    $version->update(generatedIngredientListState());
    $parentFormulaItem = privateMutationItem($user, $nestedParent, $version);

    app(IngredientFormulaMutationService::class)->removeEverywhereAndDelete($user, $source);

    expect($source->fresh())->toBeNull()
        ->and($removedComponent->fresh())->toBeNull()
        ->and($retainedComponent->fresh())->not->toBeNull()
        ->and($directParent->fresh())->not->toBeNull()
        ->and($nestedParent->fresh())->not->toBeNull()
        ->and($parentFormulaItem->fresh()->ingredient_id)->toBe($nestedParent->id)
        ->and($version->fresh()->final_ingredient_list)->toBeNull();
});

it('rejects an ancestor composite as replacement and rolls back all state', function (): void {
    $user = User::factory()->create();
    $source = privateMutationIngredient($user, IngredientCategory::Other, 'Source');
    $directParent = privateMutationIngredient($user, IngredientCategory::Other, 'Direct Blend');
    $nestedParent = privateMutationIngredient($user, IngredientCategory::Other, 'Nested Blend');
    $component = IngredientComponent::factory()->create([
        'ingredient_id' => $directParent->id,
        'component_ingredient_id' => $source->id,
    ]);
    IngredientComponent::factory()->create([
        'ingredient_id' => $nestedParent->id,
        'component_ingredient_id' => $directParent->id,
    ]);
    $version = privateMutationVersion($user, privateMutationRecipe($user, 'Protected Formula'));
    $version->update(generatedIngredientListState());
    $formulaItem = privateMutationItem($user, $nestedParent, $version);

    $candidateIds = app(IngredientFormulaMutationService::class)
        ->replacementCandidates($user, $source)
        ->modelKeys();

    expect($candidateIds)->not->toContain($directParent->id, $nestedParent->id);

    expect(fn () => app(IngredientFormulaMutationService::class)
        ->replaceEverywhereAndDelete($user, $source, $nestedParent))
        ->toThrow(ValidationException::class);

    expect($source->fresh())->not->toBeNull()
        ->and($component->fresh()->component_ingredient_id)->toBe($source->id)
        ->and($formulaItem->fresh()->ingredient_id)->toBe($nestedParent->id)
        ->and($version->fresh()->final_ingredient_list)->toBe('Generated INCI');
});

it('blocks inaccessible composite dependencies without leaking names or mutating related data', function (): void {
    Storage::fake('public');
    config(['media.disk' => 'public']);

    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $source = privateMutationIngredient($user, IngredientCategory::Other, 'Private Source');
    $source->update(['featured_image_path' => 'ingredients/private-source.webp']);
    Storage::disk('public')->put($source->featured_image_path, 'image');
    $replacement = privateMutationIngredient($user, IngredientCategory::Other, 'Replacement');
    $secretParent = privateMutationIngredient($otherUser, IngredientCategory::Other, 'Secret Composite Name');
    $component = IngredientComponent::factory()->create([
        'ingredient_id' => $secretParent->id,
        'component_ingredient_id' => $source->id,
    ]);
    $version = privateMutationVersion($user, privateMutationRecipe($user, 'Affected Formula'));
    $version->update(generatedIngredientListState());
    $formulaItem = privateMutationItem($user, $secretParent, $version);
    $costingItem = privateMutationCostingItem($user, $source, $version);

    $impact = app(IngredientFormulaMutationService::class)->impact($user, $source);

    expect($impact['composite_count'])->toBe(1)
        ->and($impact['editable_composites'])->toBeEmpty()
        ->and($impact['blocked_composites'])->toBeEmpty()
        ->and($impact['inaccessible_blocked_composite_count'])->toBe(1);

    foreach (['replace', 'remove'] as $operation) {
        $exception = captureMutationValidationException(fn () => $operation === 'replace'
            ? app(IngredientFormulaMutationService::class)->replaceEverywhereAndDelete($user, $source, $replacement)
            : app(IngredientFormulaMutationService::class)->removeEverywhereAndDelete($user, $source));

        expect(implode(' ', $exception->errors()['ingredient']))
            ->not->toContain($secretParent->display_name);
    }

    expect($source->fresh())->not->toBeNull()
        ->and($component->fresh()->component_ingredient_id)->toBe($source->id)
        ->and($formulaItem->fresh()->ingredient_id)->toBe($secretParent->id)
        ->and($costingItem->fresh()->ingredient_id)->toBe($source->id)
        ->and($version->fresh()->final_ingredient_list)->toBe('Generated INCI')
        ->and(Storage::disk('public')->exists($source->featured_image_path))->toBeTrue();
});

it('replaces an ingredient across current backup archived and costing-only versions without changing formula rows', function (): void {
    // Exercise retained formula copies on the pre-collapse schema.
    (require database_path('migrations/2026_12_02_063022_add_unique_recipe_id_to_recipe_versions.php'))->down();

    $user = User::factory()->create();
    $source = privateMutationIngredient($user, IngredientCategory::AromaticMaterials, 'Lavender');
    $replacement = privateMutationIngredient($user, IngredientCategory::AromaticMaterials, 'Lavender CO2');
    rememberIngredientPriceForWorkspace($user, $replacement, 84.75);

    $recipe = privateMutationRecipe($user, 'Lavender Soap');
    $currentVersion = privateMutationVersion($user, $recipe, isCurrent: true, versionNumber: 3);
    $currentVersion->update(generatedIngredientListState());
    $currentItem = privateMutationItem($user, $source, $currentVersion, phaseSlug: 'additives');
    $currentItem->update([
        'percentage' => 3.125,
        'weight' => 31.25,
        'position' => 4,
        'note' => 'Add below 40 C',
    ]);
    $currentCostingItem = privateMutationCostingItem($user, $source, $currentVersion);
    $currentCostingItem->update(['price_per_kg' => 12.34]);

    $backupVersion = privateMutationVersion($user, $recipe, isCurrent: false, versionNumber: 2);
    $backupVersion->update(generatedIngredientListState());
    $backupSourceItem = privateMutationItem($user, $source, $backupVersion);
    $backupSourceItem->update(['percentage' => 2.5, 'weight' => 25, 'position' => 2, 'note' => 'Backup note']);
    $existingReplacementItem = privateMutationItem($user, $replacement, $backupVersion);
    $existingReplacementItem->update(['percentage' => 1.5, 'weight' => 15, 'position' => 3]);

    $archivedRecipe = privateMutationRecipe($user, 'Archived Lavender Soap', archived: true);
    $archivedVersion = privateMutationVersion($user, $archivedRecipe, isCurrent: false);
    $archivedVersion->update(generatedIngredientListState());
    $archivedCostingItem = privateMutationCostingItem($user, $source, $archivedVersion);
    $archivedCostingItem->update(['price_per_kg' => 9.99]);

    app(IngredientFormulaMutationService::class)
        ->replaceEverywhereAndDelete($user, $source, $replacement);

    expect($source->fresh())->toBeNull()
        ->and($replacement->fresh())->not->toBeNull()
        ->and($currentItem->fresh()->ingredient_id)->toBe($replacement->id)
        ->and((float) $currentItem->fresh()->percentage)->toBe(3.125)
        ->and((float) $currentItem->fresh()->weight)->toBe(31.25)
        ->and($currentItem->fresh()->recipe_phase_id)->not->toBeNull()
        ->and($currentItem->fresh()->position)->toBe(4)
        ->and($currentItem->fresh()->note)->toBe('Add below 40 C')
        ->and($backupSourceItem->fresh()->ingredient_id)->toBe($replacement->id)
        ->and((float) $backupSourceItem->fresh()->percentage)->toBe(2.5)
        ->and((float) $backupSourceItem->fresh()->weight)->toBe(25.0)
        ->and($backupSourceItem->fresh()->position)->toBe(2)
        ->and($backupSourceItem->fresh()->note)->toBe('Backup note')
        ->and($existingReplacementItem->fresh()->ingredient_id)->toBe($replacement->id)
        ->and(RecipeItem::withoutGlobalScopes()->where('recipe_version_id', $backupVersion->id)->where('ingredient_id', $replacement->id)->count())->toBe(2)
        ->and($currentCostingItem->fresh()->ingredient_id)->toBe($replacement->id)
        ->and((float) $currentCostingItem->fresh()->price_per_kg)->toBe(84.75)
        ->and($archivedCostingItem->fresh()->ingredient_id)->toBe($replacement->id)
        ->and((float) $archivedCostingItem->fresh()->price_per_kg)->toBe(84.75);

    foreach ([$currentVersion, $backupVersion, $archivedVersion] as $version) {
        expect($version->fresh()->only(array_keys(generatedIngredientListState())))->toBe([
            'final_ingredient_list' => null,
            'final_ingredient_list_basis_hash' => null,
            'final_plain_ingredient_list' => null,
            'final_plain_ingredient_list_basis_hash' => null,
        ]);
    }
});

it('clears costing prices when the user has no remembered replacement price', function (): void {
    $user = User::factory()->create();
    $source = privateMutationIngredient($user, IngredientCategory::Other, 'Old Additive');
    $replacement = privateMutationIngredient($user, IngredientCategory::Other, 'New Additive');
    $version = privateMutationVersion($user, privateMutationRecipe($user, 'Costed Formula'));
    $costingItem = privateMutationCostingItem($user, $source, $version);
    $costingItem->update(['price_per_kg' => 22.50]);

    app(IngredientFormulaMutationService::class)
        ->replaceEverywhereAndDelete($user, $source, $replacement);

    expect($costingItem->fresh()->ingredient_id)->toBe($replacement->id)
        ->and($costingItem->fresh()->price_per_kg)->toBeNull();
});

it('uses the formula workspace replacement price regardless of costing author', function (): void {
    // Exercise retained formula copies on the pre-collapse schema.
    (require database_path('migrations/2026_12_02_063022_add_unique_recipe_id_to_recipe_versions.php'))->down();

    $formulaOwner = User::factory()->create();
    $otherCostingAuthor = User::factory()->create();
    $source = privateMutationIngredient($formulaOwner, IngredientCategory::Other, 'Old Additive');
    $replacement = Ingredient::factory()->create([
        'category' => IngredientCategory::Other,
        'display_name' => 'Platform Replacement',
    ]);
    $recipe = privateMutationRecipe($formulaOwner, 'Shared Costed Formula');
    $version = privateMutationVersion($formulaOwner, $recipe);
    $backupVersion = privateMutationVersion($formulaOwner, $recipe, isCurrent: false, versionNumber: 2);
    $formulaOwnerCostingItem = privateMutationCostingItem($formulaOwner, $source, $version);
    $otherAuthorCostingItem = privateMutationCostingItem($otherCostingAuthor, $source, $backupVersion);
    rememberIngredientPriceForWorkspace($formulaOwner, $replacement, 11.25);
    rememberIngredientPriceForWorkspace($otherCostingAuthor, $replacement, 99.50);

    app(IngredientFormulaMutationService::class)
        ->replaceEverywhereAndDelete($formulaOwner, $source, $replacement);

    expect($formulaOwnerCostingItem->fresh()->ingredient_id)->toBe($replacement->id)
        ->and((float) $formulaOwnerCostingItem->fresh()->price_per_kg)->toBe(11.25)
        ->and($otherAuthorCostingItem->fresh()->ingredient_id)->toBe($replacement->id)
        ->and((float) $otherAuthorCostingItem->fresh()->price_per_kg)->toBe(11.25);
});

it('rolls back every change and keeps media when the replacement is incompatible', function (): void {
    Storage::fake('public');
    config(['media.disk' => 'public']);

    $user = User::factory()->create();
    $source = privateMutationIngredient($user, IngredientCategory::MineralsSaltsPowders, 'Rose Clay');
    $source->update([
        'featured_image_path' => 'ingredients/featured-images/rose-clay.webp',
        'icon_image_path' => 'ingredients/icons/rose-clay.webp',
    ]);
    Storage::disk('public')->put($source->featured_image_path, 'featured');
    Storage::disk('public')->put($source->icon_image_path, 'icon');
    $replacement = privateMutationIngredient($user, IngredientCategory::Other, 'Silk');
    $version = privateMutationVersion($user, privateMutationRecipe($user, 'Clay Soap'));
    $version->update(generatedIngredientListState());
    $item = privateMutationItem($user, $source, $version);
    $costingItem = privateMutationCostingItem($user, $source, $version);
    $costingItem->update(['price_per_kg' => 18.5]);

    expect(fn () => app(IngredientFormulaMutationService::class)
        ->replaceEverywhereAndDelete($user, $source, $replacement))
        ->toThrow(ValidationException::class);

    expect($source->fresh())->not->toBeNull()
        ->and($item->fresh()->ingredient_id)->toBe($source->id)
        ->and($costingItem->fresh()->ingredient_id)->toBe($source->id)
        ->and((float) $costingItem->fresh()->price_per_kg)->toBe(18.5)
        ->and($version->fresh()->final_ingredient_list)->toBe('Generated INCI')
        ->and(Storage::disk('public')->exists($source->featured_image_path))->toBeTrue()
        ->and(Storage::disk('public')->exists($source->icon_image_path))->toBeTrue();
});

it('keeps database state and media when ingredient deletion fails before commit', function (): void {
    Storage::fake('public');
    config(['media.disk' => 'public']);

    $user = User::factory()->create();
    $source = privateMutationIngredient($user, IngredientCategory::Other, 'Undeletable Additive');
    $source->update([
        'featured_image_path' => 'ingredients/featured-images/undeletable.webp',
        'icon_image_path' => 'ingredients/icons/undeletable.webp',
    ]);
    Storage::disk('public')->put($source->featured_image_path, 'featured');
    Storage::disk('public')->put($source->icon_image_path, 'icon');
    $replacement = privateMutationIngredient($user, IngredientCategory::Other, 'Replacement Additive');
    $version = privateMutationVersion($user, privateMutationRecipe($user, 'Protected Formula'));
    $version->update(generatedIngredientListState());
    $item = privateMutationItem($user, $source, $version);
    $costingItem = privateMutationCostingItem($user, $source, $version);

    Ingredient::deleting(function (Ingredient $deletingIngredient) use ($source): void {
        if ($deletingIngredient->is($source)) {
            throw new RuntimeException('Forced ingredient deletion failure.');
        }
    });

    expect(fn () => app(IngredientFormulaMutationService::class)
        ->replaceEverywhereAndDelete($user, $source, $replacement))
        ->toThrow(RuntimeException::class, 'Forced ingredient deletion failure.');

    expect($source->fresh())->not->toBeNull()
        ->and($item->fresh()->ingredient_id)->toBe($source->id)
        ->and($costingItem->fresh()->ingredient_id)->toBe($source->id)
        ->and($version->fresh()->final_ingredient_list)->toBe('Generated INCI')
        ->and(Storage::disk('public')->exists($source->featured_image_path))->toBeTrue()
        ->and(Storage::disk('public')->exists($source->icon_image_path))->toBeTrue();
});

it('refuses replacement for a non-owner workspace formula without reporting its name', function (): void {
    $user = User::factory()->create();
    $source = privateMutationIngredient($user, IngredientCategory::Other, 'Silk');
    $replacement = privateMutationIngredient($user, IngredientCategory::Other, 'Tussah Silk');
    $workspace = Workspace::factory()->create();
    WorkspaceMember::factory()->for($workspace)->for($user)->create(['role' => WorkspaceMemberRole::Viewer]);
    $blockedRecipe = workspaceMutationRecipeWithItem($workspace, $source, 'Blocked Workspace Formula');

    $exception = captureMutationValidationException(fn () => app(IngredientFormulaMutationService::class)
        ->replaceEverywhereAndDelete($user, $source, $replacement));

    expect($exception->errors()['ingredient'][0])->not->toContain($blockedRecipe->name)
        ->and($exception->errors()['ingredient'][0])->toContain('1 additional formula')
        ->and($source->fresh())->not->toBeNull()
        ->and(RecipeItem::withoutGlobalScopes()->where('ingredient_id', $source->id)->exists())->toBeTrue();
});

it('refuses replacement for an inaccessible formula without leaking its name', function (): void {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $source = privateMutationIngredient($user, IngredientCategory::Other, 'Silk');
    $replacement = privateMutationIngredient($user, IngredientCategory::Other, 'Tussah Silk');
    $secretRecipe = privateMutationRecipe($otherUser, 'Secret Competitor Formula');
    privateMutationItem($otherUser, $source, privateMutationVersion($otherUser, $secretRecipe));

    $exception = captureMutationValidationException(fn () => app(IngredientFormulaMutationService::class)
        ->replaceEverywhereAndDelete($user, $source, $replacement));
    $messages = implode(' ', $exception->errors()['ingredient']);

    expect($messages)->not->toContain($secretRecipe->name)
        ->and($messages)->toContain('1')
        ->and($source->fresh())->not->toBeNull();
});

it('allows a workspace owner to replace an owned ingredient in their formula', function (): void {
    $user = User::factory()->create();
    $source = privateMutationIngredient($user, IngredientCategory::Other, 'Silk');
    $replacement = privateMutationIngredient($user, IngredientCategory::Other, 'Tussah Silk');
    $workspace = Workspace::factory()->for($user, 'owner')->create();
    $recipe = workspaceMutationRecipeWithItem($workspace, $source, 'Editable Workspace Formula');

    app(IngredientFormulaMutationService::class)
        ->replaceEverywhereAndDelete($user, $source, $replacement);

    expect($source->fresh())->toBeNull()
        ->and(RecipeItem::withoutGlobalScopes()
            ->whereHas('recipeVersion', fn (Builder $query): Builder => $query->withoutGlobalScopes()->whereBelongsTo($recipe))
            ->where('ingredient_id', $replacement->id)
            ->exists())->toBeTrue();
});

it('refuses replacing a platform ingredient or an ingredient owned by another user', function (string $ownership): void {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $source = $ownership === 'platform'
        ? Ingredient::factory()->create(['category' => IngredientCategory::Other])
        : privateMutationIngredient($otherUser, IngredientCategory::Other, 'Other User Ingredient');
    $replacement = privateMutationIngredient($user, IngredientCategory::Other, 'Replacement');
    $version = privateMutationVersion($user, privateMutationRecipe($user, 'Formula'));
    $item = privateMutationItem($user, $source, $version);

    expect(fn () => app(IngredientFormulaMutationService::class)
        ->replaceEverywhereAndDelete($user, $source, $replacement))
        ->toThrow(ValidationException::class);

    expect($source->fresh())->not->toBeNull()
        ->and($item->fresh()->ingredient_id)->toBe($source->id);
})->with(['platform', 'other user']);

it('revalidates replacement activity accessibility and identity inside the transaction', function (string $invalidReplacement): void {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $source = privateMutationIngredient($user, IngredientCategory::Other, 'Source');
    $replacement = match ($invalidReplacement) {
        'inactive' => privateMutationIngredient($user, IngredientCategory::Other, 'Inactive', false),
        'inaccessible' => privateMutationIngredient($otherUser, IngredientCategory::Other, 'Inaccessible'),
        'source' => $source,
    };
    $version = privateMutationVersion($user, privateMutationRecipe($user, 'Formula'));
    $item = privateMutationItem($user, $source, $version);

    $exception = captureMutationValidationException(fn () => app(IngredientFormulaMutationService::class)
        ->replaceEverywhereAndDelete($user, $source, $replacement));

    expect($exception->errors())->toHaveKey('replacementIngredientId')
        ->and($source->fresh())->not->toBeNull()
        ->and($item->fresh()->ingredient_id)->toBe($source->id);
})->with(['inactive', 'inaccessible', 'source']);

it('deletes ingredient media after a successful replacement', function (): void {
    Storage::fake('public');
    config(['media.disk' => 'public']);

    $user = User::factory()->create();
    $source = privateMutationIngredient($user, IngredientCategory::Other, 'Old Additive');
    $source->update([
        'featured_image_path' => 'ingredients/featured-images/old.webp',
        'icon_image_path' => 'ingredients/icons/old.webp',
    ]);
    Storage::disk('public')->put($source->featured_image_path, 'featured');
    Storage::disk('public')->put($source->icon_image_path, 'icon');
    $replacement = privateMutationIngredient($user, IngredientCategory::Other, 'New Additive');

    app(IngredientFormulaMutationService::class)
        ->replaceEverywhereAndDelete($user, $source, $replacement);

    expect($source->fresh())->toBeNull()
        ->and(Storage::disk('public')->exists('ingredients/featured-images/old.webp'))->toBeFalse()
        ->and(Storage::disk('public')->exists('ingredients/icons/old.webp'))->toBeFalse();
});

it('removes an ingredient from current backup archived and costing-only versions while preserving formulas and unrelated rows', function (): void {
    // Exercise retained formula copies on the pre-collapse schema.
    (require database_path('migrations/2026_12_02_063022_add_unique_recipe_id_to_recipe_versions.php'))->down();

    $user = User::factory()->create();
    $source = privateMutationIngredient($user, IngredientCategory::Other, 'Old Additive');
    $unrelatedIngredient = privateMutationIngredient($user, IngredientCategory::Other, 'Kept Additive');

    $recipe = privateMutationRecipe($user, 'Current Formula');
    $currentVersion = privateMutationVersion($user, $recipe, isCurrent: true, versionNumber: 3);
    $currentVersion->update(generatedIngredientListState());
    $currentSourceItem = privateMutationItem($user, $source, $currentVersion);
    $currentUnrelatedItem = privateMutationItem($user, $unrelatedIngredient, $currentVersion);
    $currentSourceCostingItem = privateMutationCostingItem($user, $source, $currentVersion);
    $currentUnrelatedCostingItem = RecipeVersionCostingItem::query()->create([
        'recipe_version_costing_id' => $currentSourceCostingItem->recipe_version_costing_id,
        'ingredient_id' => $unrelatedIngredient->id,
        'phase_key' => 'main',
        'position' => 2,
    ]);

    $backupVersion = privateMutationVersion($user, $recipe, isCurrent: false, versionNumber: 2);
    $backupVersion->update(generatedIngredientListState());
    $backupSourceItem = privateMutationItem($user, $source, $backupVersion);

    $archivedRecipe = privateMutationRecipe($user, 'Archived Formula', archived: true);
    $archivedVersion = privateMutationVersion($user, $archivedRecipe, isCurrent: false);
    $archivedVersion->update(generatedIngredientListState());
    $archivedSourceCostingItem = privateMutationCostingItem($user, $source, $archivedVersion);

    app(IngredientFormulaMutationService::class)->removeEverywhereAndDelete($user, $source);

    expect($source->fresh())->toBeNull()
        ->and($recipe->fresh())->not->toBeNull()
        ->and($archivedRecipe->fresh())->not->toBeNull()
        ->and($currentVersion->fresh())->not->toBeNull()
        ->and($backupVersion->fresh())->not->toBeNull()
        ->and($archivedVersion->fresh())->not->toBeNull()
        ->and($currentSourceItem->fresh())->toBeNull()
        ->and($backupSourceItem->fresh())->toBeNull()
        ->and($currentSourceCostingItem->fresh())->toBeNull()
        ->and($archivedSourceCostingItem->fresh())->toBeNull()
        ->and($currentUnrelatedItem->fresh()?->ingredient_id)->toBe($unrelatedIngredient->id)
        ->and($currentUnrelatedCostingItem->fresh()?->ingredient_id)->toBe($unrelatedIngredient->id);

    foreach ([$currentVersion, $backupVersion, $archivedVersion] as $version) {
        expect($version->fresh()->only(array_keys(generatedIngredientListState())))->toBe([
            'final_ingredient_list' => null,
            'final_ingredient_list_basis_hash' => null,
            'final_plain_ingredient_list' => null,
            'final_plain_ingredient_list_basis_hash' => null,
        ]);
    }
});

it('keeps a formula and version when the removed ingredient was their only row', function (): void {
    $user = User::factory()->create();
    $source = privateMutationIngredient($user, IngredientCategory::Other, 'Only Additive');
    $recipe = privateMutationRecipe($user, 'Single Row Formula');
    $version = privateMutationVersion($user, $recipe);
    privateMutationItem($user, $source, $version);

    app(IngredientFormulaMutationService::class)->removeEverywhereAndDelete($user, $source);

    expect($recipe->fresh())->not->toBeNull()
        ->and($version->fresh())->not->toBeNull()
        ->and(RecipeItem::withoutGlobalScopes()->whereBelongsTo($version, 'recipeVersion')->exists())->toBeFalse();
});

it('refuses removal for a non-owner workspace formula without reporting its name', function (): void {
    Storage::fake('public');
    config(['media.disk' => 'public']);

    $user = User::factory()->create();
    $source = privateMutationIngredient($user, IngredientCategory::Other, 'Silk');
    $source->update([
        'featured_image_path' => 'ingredients/featured-images/blocked-removal.webp',
        'icon_image_path' => 'ingredients/icons/blocked-removal.webp',
    ]);
    Storage::disk('public')->put($source->featured_image_path, 'featured');
    Storage::disk('public')->put($source->icon_image_path, 'icon');
    $workspace = Workspace::factory()->create();
    WorkspaceMember::factory()->for($workspace)->for($user)->create(['role' => WorkspaceMemberRole::Viewer]);
    $blockedRecipe = workspaceMutationRecipeWithItem($workspace, $source, 'Blocked Removal Formula');
    $blockedVersion = RecipeVersion::withoutGlobalScopes()
        ->whereBelongsTo($blockedRecipe)
        ->firstOrFail();
    $blockedVersion->update(generatedIngredientListState());
    $costingItem = privateMutationCostingItem($user, $source, $blockedVersion);

    $exception = captureMutationValidationException(fn () => app(IngredientFormulaMutationService::class)
        ->removeEverywhereAndDelete($user, $source));

    expect($exception->errors()['ingredient'][0])->not->toContain($blockedRecipe->name)
        ->and($exception->errors()['ingredient'][0])->toContain('1 additional formula')
        ->and($source->fresh())->not->toBeNull()
        ->and(RecipeItem::withoutGlobalScopes()->where('ingredient_id', $source->id)->exists())->toBeTrue()
        ->and($costingItem->fresh())->not->toBeNull()
        ->and($blockedVersion->fresh()->only(array_keys(generatedIngredientListState())))->toBe(generatedIngredientListState())
        ->and(Storage::disk('public')->exists($source->featured_image_path))->toBeTrue()
        ->and(Storage::disk('public')->exists($source->icon_image_path))->toBeTrue();
});

it('refuses removal for an inaccessible formula without leaking its name', function (): void {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $source = privateMutationIngredient($user, IngredientCategory::Other, 'Silk');
    $secretRecipe = privateMutationRecipe($otherUser, 'Secret Removal Formula');
    privateMutationItem($otherUser, $source, privateMutationVersion($otherUser, $secretRecipe));

    $exception = captureMutationValidationException(fn () => app(IngredientFormulaMutationService::class)
        ->removeEverywhereAndDelete($user, $source));
    $messages = implode(' ', $exception->errors()['ingredient']);

    expect($messages)->not->toContain($secretRecipe->name)
        ->and($messages)->toContain('1')
        ->and($source->fresh())->not->toBeNull();
});

it('allows a workspace owner to remove an owned ingredient from their formula', function (): void {
    $user = User::factory()->create();
    $source = privateMutationIngredient($user, IngredientCategory::Other, 'Silk');
    $workspace = Workspace::factory()->for($user, 'owner')->create();
    $recipe = workspaceMutationRecipeWithItem($workspace, $source, 'Editable Removal Formula');

    app(IngredientFormulaMutationService::class)->removeEverywhereAndDelete($user, $source);

    expect($source->fresh())->toBeNull()
        ->and($recipe->fresh())->not->toBeNull()
        ->and(RecipeItem::withoutGlobalScopes()->where('ingredient_id', $source->id)->exists())->toBeFalse();
});

it('refuses removing a platform ingredient another users ingredient or a stale ingredient', function (string $ownership): void {
    Storage::fake('public');
    config(['media.disk' => 'public']);

    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $source = match ($ownership) {
        'platform' => Ingredient::factory()->create(['category' => IngredientCategory::Other]),
        'other user' => privateMutationIngredient($otherUser, IngredientCategory::Other, 'Other User Ingredient'),
        'stale' => tap(privateMutationIngredient($user, IngredientCategory::Other, 'Deleted Ingredient'))->delete(),
    };
    $item = null;
    $costingItem = null;
    $version = null;

    if ($ownership !== 'stale') {
        $source->update([
            'featured_image_path' => "ingredients/featured-images/{$ownership}-protected.webp",
            'icon_image_path' => "ingredients/icons/{$ownership}-protected.webp",
        ]);
        Storage::disk('public')->put($source->featured_image_path, 'featured');
        Storage::disk('public')->put($source->icon_image_path, 'icon');
        $version = privateMutationVersion($user, privateMutationRecipe($user, 'Ownership Protected Formula'));
        $version->update(generatedIngredientListState());
        $item = privateMutationItem($user, $source, $version);
        $costingItem = privateMutationCostingItem($user, $source, $version);
    }

    expect(fn () => app(IngredientFormulaMutationService::class)->removeEverywhereAndDelete($user, $source))
        ->toThrow(ValidationException::class);

    if ($ownership !== 'stale') {
        expect($source->fresh())->not->toBeNull()
            ->and($item?->fresh())->not->toBeNull()
            ->and($costingItem?->fresh())->not->toBeNull()
            ->and($version?->fresh()->only(array_keys(generatedIngredientListState())))->toBe(generatedIngredientListState())
            ->and(Storage::disk('public')->exists($source->featured_image_path))->toBeTrue()
            ->and(Storage::disk('public')->exists($source->icon_image_path))->toBeTrue();
    }
})->with(['platform', 'other user', 'stale']);

it('deletes ingredient media after a successful remove everywhere operation', function (): void {
    Storage::fake('public');
    config(['media.disk' => 'public']);

    $user = User::factory()->create();
    $source = privateMutationIngredient($user, IngredientCategory::Other, 'Old Additive');
    $source->update([
        'featured_image_path' => 'ingredients/featured-images/remove-old.webp',
        'icon_image_path' => 'ingredients/icons/remove-old.webp',
    ]);
    Storage::disk('public')->put($source->featured_image_path, 'featured');
    Storage::disk('public')->put($source->icon_image_path, 'icon');

    app(IngredientFormulaMutationService::class)->removeEverywhereAndDelete($user, $source);

    expect($source->fresh())->toBeNull()
        ->and(Storage::disk('public')->exists('ingredients/featured-images/remove-old.webp'))->toBeFalse()
        ->and(Storage::disk('public')->exists('ingredients/icons/remove-old.webp'))->toBeFalse();
});

it('waits for the outer transaction to commit before deleting ingredient media', function (): void {
    Storage::fake('public');
    config(['media.disk' => 'public']);

    $user = User::factory()->create();
    $source = privateMutationIngredient($user, IngredientCategory::Other, 'Nested Transaction Additive');
    $source->update([
        'featured_image_path' => 'ingredients/featured-images/nested-transaction.webp',
        'icon_image_path' => 'ingredients/icons/nested-transaction.webp',
    ]);
    Storage::disk('public')->put($source->featured_image_path, 'featured');
    Storage::disk('public')->put($source->icon_image_path, 'icon');

    DB::transaction(function () use ($user, $source): void {
        app(IngredientFormulaMutationService::class)->removeEverywhereAndDelete($user, $source);

        expect($source->fresh())->toBeNull()
            ->and(Storage::disk('public')->exists($source->featured_image_path))->toBeTrue()
            ->and(Storage::disk('public')->exists($source->icon_image_path))->toBeTrue();
    });

    expect(Storage::disk('public')->exists($source->featured_image_path))->toBeFalse()
        ->and(Storage::disk('public')->exists($source->icon_image_path))->toBeFalse();
});

it('rolls back remove everywhere changes and retains media when ingredient deletion fails', function (): void {
    Storage::fake('public');
    config(['media.disk' => 'public']);

    $user = User::factory()->create();
    $source = privateMutationIngredient($user, IngredientCategory::Other, 'Undeletable Additive');
    $source->update([
        'featured_image_path' => 'ingredients/featured-images/remove-undeletable.webp',
        'icon_image_path' => 'ingredients/icons/remove-undeletable.webp',
    ]);
    Storage::disk('public')->put($source->featured_image_path, 'featured');
    Storage::disk('public')->put($source->icon_image_path, 'icon');
    $version = privateMutationVersion($user, privateMutationRecipe($user, 'Protected Removal Formula'));
    $version->update(generatedIngredientListState());
    $item = privateMutationItem($user, $source, $version);
    $costingItem = privateMutationCostingItem($user, $source, $version);

    Ingredient::deleting(function (Ingredient $deletingIngredient) use ($source): void {
        if ($deletingIngredient->is($source)) {
            throw new RuntimeException('Forced remove ingredient deletion failure.');
        }
    });

    expect(fn () => app(IngredientFormulaMutationService::class)->removeEverywhereAndDelete($user, $source))
        ->toThrow(RuntimeException::class, 'Forced remove ingredient deletion failure.');

    expect($source->fresh())->not->toBeNull()
        ->and($item->fresh())->not->toBeNull()
        ->and($costingItem->fresh())->not->toBeNull()
        ->and($version->fresh()->final_ingredient_list)->toBe('Generated INCI')
        ->and(Storage::disk('public')->exists($source->featured_image_path))->toBeTrue()
        ->and(Storage::disk('public')->exists($source->icon_image_path))->toBeTrue();
});

it('retains ingredient data and media when an outer transaction rolls back the removal', function (): void {
    Storage::fake('public');
    config(['media.disk' => 'public']);

    $user = User::factory()->create();
    $source = privateMutationIngredient($user, IngredientCategory::Other, 'Outer Rollback Additive');
    $source->update(['featured_image_path' => 'ingredients/featured-images/outer-rollback.webp']);
    Storage::disk('public')->put($source->featured_image_path, 'featured');
    $version = privateMutationVersion($user, privateMutationRecipe($user, 'Outer Rollback Formula'));
    $item = privateMutationItem($user, $source, $version);

    expect(fn () => DB::transaction(function () use ($user, $source): void {
        app(IngredientFormulaMutationService::class)->removeEverywhereAndDelete($user, $source);

        throw new RuntimeException('Force outer rollback.');
    }))->toThrow(RuntimeException::class, 'Force outer rollback.');

    expect($source->fresh())->not->toBeNull()
        ->and($item->fresh())->not->toBeNull()
        ->and(Storage::disk('public')->exists($source->featured_image_path))->toBeTrue();
});

/** @return array<string, string> */
function generatedIngredientListState(): array
{
    return [
        'final_ingredient_list' => 'Generated INCI',
        'final_ingredient_list_basis_hash' => 'inci-hash',
        'final_plain_ingredient_list' => 'Generated plain list',
        'final_plain_ingredient_list_basis_hash' => 'plain-hash',
    ];
}

/** @param  Closure(): void  $callback */
function captureMutationValidationException(Closure $callback): ValidationException
{
    try {
        $callback();
    } catch (ValidationException $exception) {
        return $exception;
    }

    throw new RuntimeException('Expected a validation exception.');
}

function privateMutationIngredient(
    User $user,
    IngredientCategory $category,
    string $name,
    bool $isActive = true,
): Ingredient {
    return Ingredient::factory()->create([
        'category' => $category,
        'display_name' => $name,
        'owner_type' => OwnerType::User,
        'owner_id' => $user->id,
        'visibility' => Visibility::Private,
        'is_active' => $isActive,
    ]);
}

function privateMutationRecipe(User $user, string $name, bool $archived = false): Recipe
{
    return Recipe::factory()->create([
        'owner_type' => OwnerType::User,
        'owner_id' => $user->id,
        'created_by' => $user->id,
        'visibility' => Visibility::Private,
        'name' => $name,
        'archived_at' => $archived ? now() : null,
    ]);
}

function privateMutationVersion(
    User $user,
    Recipe $recipe,
    bool $isCurrent = true,
    int $versionNumber = 1,
): RecipeVersion {
    $workspace = app(WorkspaceProvisioner::class)->ensureCompanyWorkspace($user);

    return RecipeVersion::factory()->create([
        'recipe_id' => $recipe->id,
        'workspace_id' => $workspace->id,
        'owner_type' => OwnerType::User,
        'owner_id' => $user->id,
        'visibility' => Visibility::Private,
        'is_current' => $isCurrent,
        'version_number' => $versionNumber,
    ]);
}

function privateMutationItem(
    User $user,
    Ingredient $ingredient,
    RecipeVersion $version,
    ?string $phaseSlug = null,
): RecipeItem {
    $phase = $phaseSlug === null ? null : RecipePhase::factory()->create([
        'recipe_version_id' => $version->id,
        'owner_type' => OwnerType::User,
        'owner_id' => $user->id,
        'visibility' => Visibility::Private,
        'slug' => $phaseSlug,
    ]);

    return RecipeItem::factory()->create([
        'recipe_version_id' => $version->id,
        'recipe_phase_id' => $phase?->id,
        'ingredient_id' => $ingredient->id,
        'owner_type' => OwnerType::User,
        'owner_id' => $user->id,
        'visibility' => Visibility::Private,
    ]);
}

function privateMutationCostingItem(
    User $user,
    Ingredient $ingredient,
    RecipeVersion $version,
): RecipeVersionCostingItem {
    $costing = RecipeVersionCosting::query()->create([
        'recipe_version_id' => $version->id,
        'user_id' => $user->id,
        'currency' => 'EUR',
    ]);

    return RecipeVersionCostingItem::query()->create([
        'recipe_version_costing_id' => $costing->id,
        'ingredient_id' => $ingredient->id,
        'phase_key' => 'main',
        'position' => 1,
    ]);
}

function workspaceMutationRecipeWithItem(
    Workspace $workspace,
    Ingredient $ingredient,
    string $name,
): Recipe {
    $recipe = Recipe::factory()->create([
        'owner_type' => OwnerType::Workspace,
        'owner_id' => $workspace->id,
        'workspace_id' => $workspace->id,
        'visibility' => Visibility::Workspace,
        'name' => $name,
    ]);
    $version = RecipeVersion::factory()->create([
        'recipe_id' => $recipe->id,
        'owner_type' => OwnerType::Workspace,
        'owner_id' => $workspace->id,
        'workspace_id' => $workspace->id,
        'visibility' => Visibility::Workspace,
    ]);
    RecipeItem::factory()->create([
        'recipe_version_id' => $version->id,
        'recipe_phase_id' => null,
        'ingredient_id' => $ingredient->id,
        'owner_type' => OwnerType::Workspace,
        'owner_id' => $workspace->id,
        'workspace_id' => $workspace->id,
        'visibility' => Visibility::Workspace,
    ]);

    return $recipe;
}
