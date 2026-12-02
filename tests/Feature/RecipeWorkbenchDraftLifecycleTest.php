<?php

use App\Enums\IngredientCategory;
use App\Livewire\Dashboard\RecipeWorkbench;
use App\Models\Ingredient;
use App\Models\IngredientSapProfile;
use App\Models\Plan;
use App\Models\ProductFamily;
use App\Models\Recipe;
use App\Models\RecipeVersion;
use App\Models\RecipeVersionCosting;
use App\Models\RecipeVersionCostingItem;
use App\Models\RecipeVersionCostingPackagingItem;
use App\Models\User;
use App\Services\RecipeContentPersistenceService;
use App\Services\RecipeContentUpdater;
use App\Services\RecipeWorkbenchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('saves the existing draft in place', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $oil = recipeWorkbenchLifecycleOil();

    IngredientSapProfile::factory()->create([
        'ingredient_id' => $oil->id,
        'koh_sap_value' => 0.188,
    ]);

    $service = app(RecipeWorkbenchService::class);
    $draftVersion = $service->save($user, $soapFamily, recipeWorkbenchLifecyclePayload($oil, [
        'name' => 'Working Draft',
    ]));

    $recipe = Recipe::withoutGlobalScopes()->findOrFail($draftVersion->recipe_id);

    $newDraft = $service->publish($user, $soapFamily, recipeWorkbenchLifecyclePayload($oil, [
        'name' => 'Published Formula',
        'water_value' => 33,
    ]), $recipe);

    expect($newDraft->id)->toBe($draftVersion->id)
        ->and($newDraft->saved_at)->not->toBeNull()
        ->and($newDraft->version_number)->toBe($draftVersion->version_number)
        ->and($newDraft->is_current)->toBeTrue()
        ->and($newDraft->name)->toBe('Published Formula')
        ->and($recipe->fresh()->name)->toBe('Published Formula');
});

it('persists the visible instructions when saving a formula', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $oil = recipeWorkbenchLifecycleOil();

    IngredientSapProfile::factory()->create([
        'ingredient_id' => $oil->id,
        'koh_sap_value' => 0.188,
    ]);

    $service = app(RecipeWorkbenchService::class);
    $draftVersion = $service->save($user, $soapFamily, recipeWorkbenchLifecyclePayload($oil));
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($draftVersion->recipe_id);

    $this->actingAs($user);

    $component = app(RecipeWorkbench::class);
    $component->mount($recipe);
    $component->beginEditing((string) Str::uuid());
    $component->data['manufacturing_instructions'] = '<p>Visible publish procedure.</p>';

    $result = $component->publish(
        recipeWorkbenchLifecyclePayload($oil),
        $service,
        app(RecipeContentUpdater::class),
    );

    $versions = RecipeVersion::withoutGlobalScopes()
        ->where('recipe_id', $recipe->id)
        ->orderBy('version_number')
        ->get();
    $remountedComponent = app(RecipeWorkbench::class);
    $remountedComponent->mount($recipe->fresh());

    expect($result['ok'])->toBeTrue()
        ->and($result['message'])->toBe(__('workbench.status.saved_detail'))
        ->and($result['saved_formula_url'])->toBe(route('recipes.saved', $recipe))
        ->and($versions)->toHaveCount(1)
        ->and($versions->sole()->manufacturing_instructions)->toBe('<p>Visible publish procedure.</p>')
        ->and($recipe->fresh()->manufacturing_instructions)->toBe('<p>Visible publish procedure.</p>')
        ->and($remountedComponent->data['manufacturing_instructions'])->toBeArray()
        ->and(json_encode($remountedComponent->data['manufacturing_instructions'], JSON_THROW_ON_ERROR))
        ->toContain('Visible publish procedure.');
});

it('round trips saved instructions when duplicating a recipe', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $oil = recipeWorkbenchLifecycleOil();

    IngredientSapProfile::factory()->create([
        'ingredient_id' => $oil->id,
        'koh_sap_value' => 0.188,
    ]);

    $service = app(RecipeWorkbenchService::class);
    $sourceVersion = $service->save($user, $soapFamily, recipeWorkbenchLifecyclePayload($oil, [
        'name' => 'Source Formula',
        'manufacturing_instructions' => '<p>Duplicate this procedure.</p>',
    ]));
    $sourceRecipe = Recipe::withoutGlobalScopes()->findOrFail($sourceVersion->recipe_id);

    $duplicateVersion = $service->duplicateRecipe($user, $sourceRecipe);
    $duplicateRecipe = Recipe::withoutGlobalScopes()->findOrFail($duplicateVersion->recipe_id);

    expect($duplicateRecipe->id)->not->toBe($sourceRecipe->id)
        ->and($duplicateRecipe->manufacturing_instructions)->toBe('<p>Duplicate this procedure.</p>')
        ->and($duplicateVersion->manufacturing_instructions)->toBe('<p>Duplicate this procedure.</p>');
});

it('keeps procedure editing available after Save', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $oil = recipeWorkbenchLifecycleOil();

    IngredientSapProfile::factory()->create([
        'ingredient_id' => $oil->id,
        'koh_sap_value' => 0.188,
    ]);

    $service = app(RecipeWorkbenchService::class);
    $payload = recipeWorkbenchLifecyclePayload($oil, [
        'manufacturing_instructions' => '<p>Original procedure</p>',
    ]);
    $draftVersion = $service->save($user, $soapFamily, $payload);
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($draftVersion->recipe_id);

    $service->publish(
        $user,
        $soapFamily,
        $payload,
        $recipe,
    );

    $this->actingAs($user);

    $component = app(RecipeWorkbench::class);
    $component->mount($recipe);
    $component->beginEditing((string) Str::uuid());
    $component->data['manufacturing_instructions'] = '<p>Revised procedure</p>';
    $contentResult = $component->saveRecipeContent(app(RecipeContentPersistenceService::class));

    expect($contentResult['ok'])->toBeTrue()
        ->and($draftVersion->fresh()->manufacturing_instructions)->toBe('<p>Revised procedure</p>');
});

it('does not save through a mounted component after the auth session is gone', function () {
    $user = User::factory()->create();
    ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $oil = recipeWorkbenchLifecycleOil();

    $this->actingAs($user);

    $component = app(RecipeWorkbench::class);
    $component->mount();

    auth()->logout();

    $result = $component->save(
        recipeWorkbenchLifecyclePayload($oil, [
            'name' => 'Fallback Draft',
        ]),
        app(RecipeWorkbenchService::class),
        app(RecipeContentUpdater::class),
    );

    expect($result['ok'])->toBeFalse()
        ->and($result['message'])->toContain('signed in')
        ->and(Recipe::withoutGlobalScopes()->where('name', 'Fallback Draft')->exists())->toBeFalse();
});

it('returns a validation response instead of crashing when saving NaOH soap below the superfat floor', function () {
    $user = User::factory()->create();
    ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $oil = recipeWorkbenchLifecycleOil();

    IngredientSapProfile::factory()->create([
        'ingredient_id' => $oil->id,
        'koh_sap_value' => 0.188,
    ]);

    $this->actingAs($user);

    $component = app(RecipeWorkbench::class);
    $component->mount();

    $result = $component->save(
        recipeWorkbenchLifecyclePayload($oil, [
            'name' => 'Invalid NaOH Negative Superfat',
            'lye_type' => 'naoh',
            'superfat' => -12,
        ]),
        app(RecipeWorkbenchService::class),
        app(RecipeContentUpdater::class),
    );

    expect($result['ok'])->toBeFalse()
        ->and($result['message'])->toBe('Bar soap superfat cannot be below -10%.')
        ->and(Recipe::withoutGlobalScopes()->where('name', 'Invalid NaOH Negative Superfat')->exists())->toBeFalse();
});

it('keeps liquid formulas saved below the current superfat floor readable', function () {
    $user = User::factory()->create();
    ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $oil = recipeWorkbenchLifecycleOil();

    IngredientSapProfile::factory()->create([
        'ingredient_id' => $oil->id,
        'koh_sap_value' => 0.188,
    ]);

    $this->actingAs($user);

    $component = app(RecipeWorkbench::class);
    $component->mount();
    $result = $component->save(
        recipeWorkbenchLifecyclePayload($oil, [
            'name' => 'Historical Liquid Soap',
            'lye_type' => 'koh',
            'koh_purity_percentage' => 100,
            'superfat' => -8,
        ]),
        app(RecipeWorkbenchService::class),
        app(RecipeContentUpdater::class),
    );

    expect($result['ok'])->toBeTrue($result['message'] ?? '');

    $recipe = Recipe::withoutGlobalScopes()->where('name', 'Historical Liquid Soap')->firstOrFail();
    $version = $recipe->currentVersion()->withoutGlobalScopes()->firstOrFail();
    $version->forceFill(['calculation_context' => [...$version->calculation_context, 'superfat' => -22]])->saveQuietly();

    $snapshot = app(RecipeWorkbenchService::class)->currentVersionSnapshot($recipe->refresh());

    expect($snapshot['draft']['superfat'])->toBe(-22.0)
        ->and($snapshot['calculation']['lye']['superfat_percentage'])->toBe(-22.0);
});

/** @return array{0: User, 1: ProductFamily, 2: Ingredient} */
function recipeHistoryLifecycleContext(): array
{
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap-'.fake()->unique()->slug(),
        'name' => 'Soap',
    ]);
    $oil = recipeWorkbenchLifecycleOil();

    IngredientSapProfile::factory()->create([
        'ingredient_id' => $oil->id,
        'koh_sap_value' => 0.188,
    ]);

    return [$user, $soapFamily, $oil];
}

function attachRecipeLifecycleCosting(
    User $user,
    RecipeVersion $version,
    Ingredient $ingredient,
): RecipeVersionCosting {
    $costing = RecipeVersionCosting::query()->create([
        'recipe_version_id' => $version->id,
        'user_id' => $user->id,
        'oil_weight_for_costing' => 1250,
        'oil_unit_for_costing' => 'g',
        'units_produced' => 24,
        'currency' => 'EUR',
    ]);

    RecipeVersionCostingItem::query()->create([
        'recipe_version_costing_id' => $costing->id,
        'ingredient_id' => $ingredient->id,
        'phase_key' => 'saponified_oils',
        'position' => 1,
        'price_per_kg' => 8.5,
    ]);

    RecipeVersionCostingPackagingItem::query()->create([
        'recipe_version_costing_id' => $costing->id,
        'name' => 'Bottle',
        'unit_cost' => 1.2,
        'quantity' => 10,
    ]);

    return $costing;
}

function grantLifecycleSavedFormulaHistory(User $user, int $limit): void
{
    $plan = Plan::factory()
        ->hasLimit('saved_formula_history', $limit)
        ->create();

    $user->entitlements()->create([
        'plan_id' => $plan->id,
        'status' => 'active',
        'starts_at' => now(),
    ]);
}

function recipeWorkbenchLifecycleOil(array $overrides = []): Ingredient
{
    return Ingredient::factory()->create(array_merge([
        'category' => IngredientCategory::Lipids,
        'display_name' => 'Olive Oil',
        'inci_name' => 'OLEA EUROPAEA FRUIT OIL',
        'soap_inci_naoh_name' => 'SODIUM OLIVATE',
        'soap_inci_koh_name' => 'POTASSIUM OLIVATE',
        'is_soap_saponification_trusted' => true,
        'is_active' => true,
    ], $overrides));
}

/**
 * @return array<string, mixed>
 */
function recipeWorkbenchLifecyclePayload(Ingredient $oil, array $overrides = []): array
{
    $oilWeight = (float) ($overrides['oil_weight'] ?? 1000);
    $phaseItemsOverrides = is_array($overrides['phase_items'] ?? null) ? $overrides['phase_items'] : [];
    unset($overrides['phase_items']);

    $payload = array_merge([
        'name' => 'Recipe',
        'product_type_id' => testProductTypeIdForFamily('soap'),
        'oil_unit' => 'g',
        'oil_weight' => $oilWeight,
        'manufacturing_mode' => 'saponify_in_formula',
        'exposure_mode' => 'rinse_off',
        'regulatory_regime' => 'eu',
        'editing_mode' => 'percentage',
        'lye_type' => 'naoh',
        'koh_purity_percentage' => 90,
        'dual_lye_koh_percentage' => 40,
        'water_mode' => 'percent_of_oils',
        'water_value' => 38,
        'superfat' => 5,
        'ifra_product_category_id' => null,
        'phase_items' => [
            'saponified_oils' => [
                [
                    'ingredient_id' => $oil->id,
                    'percentage' => 100,
                    'weight' => $oilWeight,
                    'note' => null,
                ],
            ],
            'additives' => [],
            'fragrance' => [],
        ],
    ], $overrides);

    foreach (['saponified_oils', 'additives', 'fragrance'] as $phaseKey) {
        if (array_key_exists($phaseKey, $phaseItemsOverrides)) {
            $payload['phase_items'][$phaseKey] = $phaseItemsOverrides[$phaseKey];
        }
    }

    return $payload;
}

/**
 * @param  array<string, mixed>  $payload
 * @return array<string, mixed>
 */
function recipeWorkbenchComparableDraftPayload(array $payload): array
{
    $comparable = Arr::except($payload, ['recipe', 'catalogReview']);

    foreach (['saponified_oils', 'additives', 'fragrance'] as $phaseKey) {
        $comparable['phaseItems'][$phaseKey] = collect($comparable['phaseItems'][$phaseKey] ?? [])
            ->map(fn (array $row): array => Arr::except($row, ['id']))
            ->values()
            ->all();
    }

    return $comparable;
}
