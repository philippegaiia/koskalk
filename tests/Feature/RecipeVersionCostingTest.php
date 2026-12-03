<?php

use App\Enums\IngredientCategory;
use App\Enums\IngredientSubcategory;
use App\Enums\MaterialPriceSource;
use App\Livewire\Dashboard\RecipeWorkbench;
use App\Models\CurrentMaterialPrice;
use App\Models\Ingredient;
use App\Models\PackagingItem;
use App\Models\ProductFamily;
use App\Models\Recipe;
use App\Models\RecipeVersion;
use App\Models\RecipeVersionCosting;
use App\Models\RecipeVersionCostingItem;
use App\Models\RecipeVersionCostingPackagingItem;
use App\Models\User;
use App\Services\PackagingItemAuthoringService;
use App\Services\RecipeVersionCostingSynchronizer;
use App\Services\RecipeWorkbenchService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    foreach ([
        'CH1' => IngredientSubcategory::SodiumHydroxide,
        'CH3' => IngredientSubcategory::PotassiumHydroxide,
    ] as $catalogKey => $subcategory) {
        Ingredient::factory()->create([
            'catalog_key' => $catalogKey,
            'category' => IngredientCategory::SoapmakingAlkalis,
            'subcategory' => $subcategory,
            'display_name' => $subcategory === IngredientSubcategory::SodiumHydroxide
                ? 'Sodium hydroxide'
                : 'Potassium hydroxide',
            'is_active' => true,
        ]);
    }
});

it('prefills a costing row from the user ingredient price memory', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeSharedCarrierOilIngredient();

    rememberIngredientPriceForWorkspace($user, $ingredient, '12.3456', 'EUR');

    $service = app(RecipeWorkbenchService::class);
    $draftVersion = $service->save($user, $soapFamily, soapDraftPayload($ingredient));
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($draftVersion->recipe_id);

    $costing = $service->costingPayload($recipe, $user);

    $oilRows = collect($costing['item_prices'])->where('phase_key', 'saponified_oils')->values();

    expect($oilRows)->toHaveCount(1)
        ->and($oilRows[0]['ingredient_id'])->toBe($ingredient->id)
        ->and($oilRows[0]['price_per_kg'])->toBe(12.3456);
});

it('derives costing packaging rows from the packaging plan', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeSharedCarrierOilIngredient();
    $packagingItem = createPackagingItemForWorkspace([
        'user_id' => $user->id,
        'name' => 'Label',
        'material_code' => 'PK-LABEL-001',
        'unit_cost' => 0.08,
        'currency' => 'EUR',
    ]);

    $draftVersion = app(RecipeWorkbenchService::class)->save($user, $soapFamily, soapDraftPayload($ingredient) + [
        'packaging_items' => [
            [
                'packaging_item_id' => $packagingItem->id,
                'name' => 'Label',
                'components_per_unit' => 2,
                'notes' => null,
            ],
        ],
    ]);
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($draftVersion->recipe_id);

    $costing = app(RecipeWorkbenchService::class)->costingPayload($recipe, $user);

    expect($costing['packaging_items'])->toHaveCount(1)
        ->and($costing['packaging_items'][0]['name'])->toBe('Label')
        ->and($costing['packaging_items'][0]['material_code'])->toBe('PK-LABEL-001')
        ->and($costing['packaging_items'][0]['components_per_unit'])->toBe(2.0)
        ->and($costing['packaging_items'][0]['unit_cost'])->toBe(0.08);
});

it('adds newly planned packaging to existing costing on Save', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeSharedCarrierOilIngredient();
    $service = app(RecipeWorkbenchService::class);

    $firstVersion = $service->save($user, $soapFamily, soapDraftPayload($ingredient));
    app(RecipeVersionCostingSynchronizer::class)->ensureCosting($firstVersion, $user);

    $recipe = Recipe::withoutGlobalScopes()->findOrFail($firstVersion->recipe_id);
    $publishedVersion = $service->publish($user, $soapFamily, soapDraftPayload($ingredient) + [
        'packaging_items' => [
            [
                'packaging_item_id' => null,
                'name' => 'Curing Box',
                'components_per_unit' => 1,
                'notes' => null,
            ],
        ],
    ], $recipe);

    $costing = RecipeVersionCosting::query()
        ->where('recipe_version_id', $publishedVersion->id)
        ->where('user_id', $user->id)
        ->firstOrFail();

    expect($costing->packagingItems)->toHaveCount(1)
        ->and($costing->packagingItems->first()->name)->toBe('Curing Box');
});

it('loads an existing costing without rebuilding its rows', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeSharedCarrierOilIngredient();
    $packagingItem = createPackagingItemForWorkspace([
        'user_id' => $user->id,
        'name' => 'Label',
        'unit_cost' => 0.08,
        'currency' => 'EUR',
    ]);
    $service = app(RecipeWorkbenchService::class);
    $draftVersion = $service->save($user, $soapFamily, soapDraftPayload($ingredient) + [
        'packaging_items' => [
            [
                'packaging_item_id' => $packagingItem->id,
                'name' => 'Label',
                'components_per_unit' => 2,
                'notes' => null,
            ],
        ],
    ]);
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($draftVersion->recipe_id);

    app(RecipeVersionCostingSynchronizer::class)->ensureCosting($draftVersion, $user);

    $costing = RecipeVersionCosting::query()
        ->where('recipe_version_id', $draftVersion->id)
        ->where('user_id', $user->id)
        ->firstOrFail();
    $savedAttributes = $costing->getAttributes();
    $savedItems = $costing->items()->get()->toArray();
    $savedPackaging = $costing->packagingItems()->get()->toArray();
    $itemIds = $costing->items()->pluck('id')->all();
    $packagingItemIds = $costing->packagingItems()->pluck('id')->all();

    DB::flushQueryLog();
    DB::enableQueryLog();

    $service->costingPayload($recipe, $user);

    $costingMutations = collect(DB::getQueryLog())
        ->pluck('query')
        ->filter(fn (string $query): bool => preg_match(
            '/^(insert into|update|delete from) ["`]?recipe_version_costing/',
            strtolower($query),
        ) === 1)
        ->values()
        ->all();

    DB::disableQueryLog();

    expect($costing->items()->pluck('id')->all())->toBe($itemIds)
        ->and($costing->packagingItems()->pluck('id')->all())->toBe($packagingItemIds)
        ->and($costingMutations)->toBe([])
        ->and($costing->fresh()->getAttributes())->toBe($savedAttributes)
        ->and($costing->items()->get()->toArray())->toBe($savedItems)
        ->and($costing->packagingItems()->get()->toArray())->toBe($savedPackaging);
});

it('does not create costing while saving a formula that has never been costed', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeSharedCarrierOilIngredient();

    app(RecipeWorkbenchService::class)->save($user, $soapFamily, soapDraftPayload($ingredient));

    expect(RecipeVersionCosting::query()->count())->toBe(0);
});

it('reconciles an existing costing when the formula is saved', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $firstIngredient = makeSharedCarrierOilIngredient();
    $secondIngredient = makeSharedCarrierOilIngredient();
    $service = app(RecipeWorkbenchService::class);
    $draftVersion = $service->save($user, $soapFamily, soapDraftPayload($firstIngredient));
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($draftVersion->recipe_id);
    app(RecipeVersionCostingSynchronizer::class)->ensureCosting($draftVersion, $user);

    $service->save($user, $soapFamily, soapDraftPayload($secondIngredient), $recipe);

    $costing = RecipeVersionCosting::query()
        ->where('recipe_version_id', $draftVersion->id)
        ->where('user_id', $user->id)
        ->firstOrFail();

    $canonicalNaoh = Ingredient::query()->where('catalog_key', 'CH1')->sole();

    expect($costing->items()->pluck('ingredient_id')->sort()->values()->all())
        ->toBe([$canonicalNaoh->id, $secondIngredient->id]);
});

it('saves formula costing separately while updating the user price memory', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeSharedCarrierOilIngredient();
    $service = app(RecipeWorkbenchService::class);

    $draftVersion = $service->save($user, $soapFamily, soapDraftPayload($ingredient));
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($draftVersion->recipe_id);

    $service->saveCosting($user, $recipe, [
        'oil_weight_for_costing' => 1000,
        'oil_unit_for_costing' => 'g',
        'units_produced' => 8,
        'currency' => 'EUR',
        'items' => [
            [
                'ingredient_id' => $ingredient->id,
                'phase_key' => 'saponified_oils',
                'position' => 1,
                'price_per_kg' => 8.9123,
            ],
        ],
        'packaging_items' => [
            [
                'packaging_item_id' => null,
                'name' => 'Box',
                'unit_cost' => 1.2,
                'components_per_unit' => 2,
            ],
        ],
    ]);

    $costing = RecipeVersionCosting::query()
        ->where('recipe_version_id', $draftVersion->id)
        ->where('user_id', $user->id)
        ->firstOrFail();

    expect($costing->items)->toHaveCount(2)
        ->and((float) $costing->items->firstWhere('phase_key', 'saponified_oils')->price_per_kg)->toBe(8.9123)
        ->and($costing->packagingItems)->toHaveCount(1)
        ->and((float) $costing->packagingItems->first()->quantity)->toBe(2.0)
        ->and(bcmul(CurrentMaterialPrice::query()
            ->where('workspace_id', $user->company()?->id)
            ->where('ingredient_id', $ingredient->id)
            ->value('price_per_canonical_unit'), '1000', 4))->toBe('8.9123');
});

it('records only changed prices so an unchanged price keeps its receipt source', function (): void {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create(['slug' => 'soap', 'name' => 'Soap']);
    $ingredient = makeSharedCarrierOilIngredient();
    $service = app(RecipeWorkbenchService::class);
    $draftVersion = $service->save($user, $soapFamily, soapDraftPayload($ingredient));
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($draftVersion->recipe_id);
    $saveWithPrice = fn (float $pricePerKg, int $units) => $service->saveCosting($user, $recipe, [
        'oil_weight_for_costing' => 1000,
        'oil_unit_for_costing' => 'g',
        'units_produced' => $units,
        'items' => [['ingredient_id' => $ingredient->id, 'phase_key' => 'saponified_oils', 'position' => 1, 'price_per_kg' => $pricePerKg]],
    ]);
    $currentPrice = fn (): CurrentMaterialPrice => CurrentMaterialPrice::query()
        ->where('workspace_id', $user->company()?->id)
        ->where('ingredient_id', $ingredient->id)
        ->sole();

    $saveWithPrice(8.5, 8);
    $currentPrice()->forceFill(['source_type' => MaterialPriceSource::Receipt, 'source_id' => 4242])->save();

    $saveWithPrice(8.5, 10);

    expect($currentPrice()->source_type)->toBe(MaterialPriceSource::Receipt)
        ->and($currentPrice()->source_id)->toBe(4242);

    $saveWithPrice(9.25, 10);

    expect($currentPrice()->source_type)->toBe(MaterialPriceSource::ManualCosting)
        ->and(bcmul($currentPrice()->price_per_canonical_unit, '1000', 4))->toBe('9.2500');
});

it('propagates guarded costing prices to the other formula and advances each revision once', function (): void {
    $owner = User::factory()->create();
    $family = ProductFamily::factory()->create(['slug' => 'soap']);
    $ingredient = makeSharedCarrierOilIngredient();
    $secondIngredient = makeSharedCarrierOilIngredient();
    $service = app(RecipeWorkbenchService::class);
    $draft = soapDraftPayload($ingredient);
    $draft['phase_items']['saponified_oils'][0]['percentage'] = 50;
    $draft['phase_items']['saponified_oils'][0]['weight'] = 500;
    $draft['phase_items']['saponified_oils'][] = [
        'ingredient_id' => $secondIngredient->id, 'percentage' => 50, 'weight' => 500, 'note' => null,
    ];
    $firstVersion = $service->save($owner, $family, $draft);
    $secondVersion = $service->save($owner, $family, $draft);
    $first = Recipe::withoutGlobalScopes()->findOrFail($firstVersion->recipe_id);
    $second = Recipe::withoutGlobalScopes()->findOrFail($secondVersion->recipe_id);
    $payload = [
        'oil_weight_for_costing' => 1000,
        'oil_unit_for_costing' => 'g',
        'units_produced' => 10,
        'items' => [
            ['ingredient_id' => $ingredient->id, 'phase_key' => 'saponified_oils', 'position' => 1, 'price_per_kg' => 8.5],
            ['ingredient_id' => $secondIngredient->id, 'phase_key' => 'saponified_oils', 'position' => 2, 'price_per_kg' => 7.5],
        ],
    ];
    $service->saveCosting($owner, $first, $payload);
    $service->saveCosting($owner, $second, $payload);
    $sourceCosting = RecipeVersionCosting::query()->where('recipe_version_id', $firstVersion->id)->sole();
    $otherCosting = RecipeVersionCosting::query()->where('recipe_version_id', $secondVersion->id)->sole();
    $this->actingAs($owner);
    $workbench = Livewire::test(RecipeWorkbench::class, ['recipe' => $first])->call('beginEditing', (string) Str::uuid());

    $payload['items'][0]['price_per_kg'] = 9.25;
    $payload['items'][1]['price_per_kg'] = 8.25;
    DB::enableQueryLog();
    DB::flushQueryLog();
    $workbench->call('saveCosting', $payload)
        ->assertReturned(fn (array $response): bool => $response['ok']
            && $response['editing']['recipe_revision'] === (int) $first->edit_revision + 1
            && $response['editing']['costing_revision'] === (int) $sourceCosting->edit_revision + 1);
    $queries = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();

    $lookups = array_filter($queries, fn (string $query): bool => str_contains($query, 'case when id = (select active_workspace_id'));
    expect(count($lookups))->toBeLessThanOrEqual(2)
        ->and((int) $otherCosting->fresh()->edit_revision)->toBe((int) $otherCosting->edit_revision + 1)
        ->and((float) $otherCosting->items()->where('ingredient_id', $ingredient->id)->sole()->price_per_kg)->toBe(9.25)
        ->and((float) $otherCosting->items()->where('ingredient_id', $secondIngredient->id)->sole()->price_per_kg)->toBe(8.25)
        ->and((int) $second->fresh()->edit_revision)->toBe((int) $second->edit_revision);
});

it('stores costing mass canonically and derives its displayed quantity', function (): void {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeSharedCarrierOilIngredient();
    $service = app(RecipeWorkbenchService::class);
    $draftVersion = $service->save($user, $soapFamily, soapDraftPayload($ingredient));
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($draftVersion->recipe_id);

    $service->saveCosting($user, $recipe, [
        'oil_weight_for_costing' => 1,
        'oil_unit_for_costing' => 'kg',
        'units_produced' => 8,
        'currency' => 'EUR',
        'items' => [],
        'packaging_items' => [],
    ]);

    $costing = RecipeVersionCosting::query()
        ->where('recipe_version_id', $draftVersion->id)
        ->where('user_id', $user->id)
        ->firstOrFail();

    expect($costing->oil_mass_grams_for_costing)->toBe('1000.000000000');

    $costing->forceFill([
        'oil_weight_for_costing' => 2.205,
        'oil_unit_for_costing' => 'lb',
    ])->save();

    $payload = $service->costingPayload($recipe, $user);

    expect($payload['settings']['oilUnitForCosting'])->toBe('lb')
        ->and($payload['settings']['oilWeightForCosting'])->toBe(2.204622622);
});

it('defaults new costing from canonical formula mass in the formula display unit', function (): void {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeSharedCarrierOilIngredient();
    $service = app(RecipeWorkbenchService::class);
    $draftVersion = $service->save($user, $soapFamily, soapDraftPayload($ingredient));
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($draftVersion->recipe_id);

    $draftVersion->forceFill([
        'batch_size' => 2.205,
        'batch_unit' => 'lb',
        'batch_mass_grams' => 1000,
    ])->save();

    DB::flushQueryLog();
    DB::enableQueryLog();

    $payload = $service->costingPayload($recipe, $user);

    $writes = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $query): bool => preg_match('/^(insert|update|delete) /i', $query) === 1)->all();
    DB::disableQueryLog();

    expect($writes)->toBe([]);
    expect($payload['settings']['oilUnitForCosting'])->toBe('lb')
        ->and($payload['settings']['oilWeightForCosting'])->toBe(2.204622622)
        ->and($payload['settings']['id'])->toBeNull()
        ->and(RecipeVersionCosting::query()->count())->toBe(0);
});

it('uses the workspace currency when costing updates the remembered amount', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeSharedCarrierOilIngredient();
    $service = app(RecipeWorkbenchService::class);

    rememberIngredientPriceForWorkspace($user, $ingredient, '4', 'EUR');

    $draftVersion = $service->save($user, $soapFamily, soapDraftPayload($ingredient));
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($draftVersion->recipe_id);

    $service->saveCosting($user, $recipe, [
        'oil_weight_for_costing' => 1000,
        'oil_unit_for_costing' => 'g',
        'units_produced' => 8,
        'currency' => 'USD',
        'items' => [
            [
                'ingredient_id' => $ingredient->id,
                'phase_key' => 'saponified_oils',
                'position' => 1,
                'price_per_kg' => 8.9123,
            ],
        ],
        'packaging_items' => [],
    ]);

    $currentPrice = CurrentMaterialPrice::query()
        ->where('workspace_id', $user->company()?->id)
        ->where('ingredient_id', $ingredient->id)
        ->firstOrFail();

    expect(bcmul($currentPrice->price_per_canonical_unit, '1000', 4))->toBe('8.9123')
        ->and($currentPrice->currency)->toBe('EUR')
        ->and(RecipeVersionCosting::query()
            ->where('recipe_version_id', $draftVersion->id)
            ->where('user_id', $user->id)
            ->value('currency'))->toBe('EUR');
});

it('reports the live workspace currency in the costing payload after the workspace changes it', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeSharedCarrierOilIngredient();
    $service = app(RecipeWorkbenchService::class);

    $draftVersion = $service->save($user, $soapFamily, soapDraftPayload($ingredient));
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($draftVersion->recipe_id);

    app(RecipeVersionCostingSynchronizer::class)->ensureCosting($draftVersion, $user);

    expect($service->costingPayload($recipe, $user)['settings']['currency'])->toBe('EUR');

    $user->company()->update(['default_currency' => 'USD']);

    expect($service->costingPayload($recipe, $user)['settings']['currency'])->toBe('USD')
        ->and(RecipeVersionCosting::query()
            ->where('recipe_version_id', $draftVersion->id)
            ->where('user_id', $user->id)
            ->value('currency'))->toBe('EUR');
});

it('saves large ingredient costing prices for high denomination currencies', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeSharedCarrierOilIngredient();
    $service = app(RecipeWorkbenchService::class);
    $largePricePerKg = 10000000.1234;

    $draftVersion = $service->save($user, $soapFamily, soapDraftPayload($ingredient));
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($draftVersion->recipe_id);

    $service->saveCosting($user, $recipe, [
        'oil_weight_for_costing' => 1000,
        'oil_unit_for_costing' => 'g',
        'units_produced' => 8,
        'currency' => 'IDR',
        'items' => [
            [
                'ingredient_id' => $ingredient->id,
                'phase_key' => 'saponified_oils',
                'position' => 1,
                'price_per_kg' => $largePricePerKg,
            ],
        ],
        'packaging_items' => [],
    ]);

    $costing = RecipeVersionCosting::query()
        ->where('recipe_version_id', $draftVersion->id)
        ->where('user_id', $user->id)
        ->firstOrFail();

    expect((float) $costing->items->firstWhere('phase_key', 'saponified_oils')->price_per_kg)->toBe($largePricePerKg)
        ->and(bcmul(CurrentMaterialPrice::query()
            ->where('workspace_id', $user->company()?->id)
            ->where('ingredient_id', $ingredient->id)
            ->value('price_per_canonical_unit'), '1000', 4))->toBe('10000000.1234');
});

it('defines costing money columns with room for high denomination currencies', function () {
    $migrationSources = collect([
        database_path('migrations/2026_08_02_032250_create_current_material_prices_table.php'),
        database_path('migrations/2026_04_08_055618_create_recipe_version_costing_items_table.php'),
        database_path('migrations/2026_04_08_055619_create_recipe_version_costing_packaging_items_table.php'),
    ])->map(fn (string $path): string => file_get_contents($path) ?: '');

    expect($migrationSources[0])->toContain("decimal('price_per_canonical_unit', 24, 12)")
        ->and($migrationSources[1])->toContain("decimal('price_per_kg', total: 18, places: 4)")
        ->and($migrationSources[2])->toContain("decimal('unit_cost', total: 18, places: 4)");
});

it('keeps legacy packaging quantity input compatible while storing per-unit usage', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeSharedCarrierOilIngredient();
    $service = app(RecipeWorkbenchService::class);

    $draftVersion = $service->save($user, $soapFamily, soapDraftPayload($ingredient));
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($draftVersion->recipe_id);

    $service->saveCosting($user, $recipe, [
        'oil_weight_for_costing' => 1000,
        'oil_unit_for_costing' => 'g',
        'units_produced' => 12,
        'currency' => 'EUR',
        'items' => [],
        'packaging_items' => [
            [
                'packaging_item_id' => null,
                'name' => 'Legacy Wrap',
                'unit_cost' => 0.25,
                'quantity' => 3,
            ],
        ],
    ]);

    $costing = RecipeVersionCosting::query()
        ->where('recipe_version_id', $draftVersion->id)
        ->where('user_id', $user->id)
        ->firstOrFail();

    expect($costing->packagingItems)->toHaveCount(1)
        ->and((float) $costing->packagingItems->first()->quantity)->toBe(3.0);
});

it('updates the saved packaging item amount from costing overrides without changing its currency', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeSharedCarrierOilIngredient();
    $service = app(RecipeWorkbenchService::class);

    $draftVersion = $service->save($user, $soapFamily, soapDraftPayload($ingredient));
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($draftVersion->recipe_id);
    $packagingItem = createPackagingItemForWorkspace([
        'user_id' => $user->id,
        'name' => 'Gift Box',
        'unit_cost' => 0.4400,
        'currency' => 'EUR',
    ]);
    $secondDraftVersion = $service->save($user, $soapFamily, soapDraftPayload($ingredient, name: 'Second Packaged Recipe') + [
        'packaging_items' => [
            [
                'packaging_item_id' => $packagingItem->id,
                'name' => $packagingItem->name,
                'components_per_unit' => 2,
                'notes' => null,
            ],
        ],
    ]);
    $secondRecipe = Recipe::withoutGlobalScopes()->findOrFail($secondDraftVersion->recipe_id);
    app(RecipeVersionCostingSynchronizer::class)->ensureCosting($secondDraftVersion, $user);

    $service->saveCosting($user, $recipe, [
        'oil_weight_for_costing' => 1000,
        'oil_unit_for_costing' => 'g',
        'units_produced' => 8,
        'currency' => 'USD',
        'items' => [],
        'packaging_items' => [
            [
                'packaging_item_id' => $packagingItem->id,
                'name' => $packagingItem->name,
                'unit_cost' => 0.73,
                'components_per_unit' => 1,
            ],
        ],
    ]);

    expect($packagingItem->fresh())
        ->unit_cost->toBe('0.730000000000')
        ->currency->toBe('EUR')
        ->and(RecipeVersionCostingPackagingItem::query()
            ->where('packaging_item_id', $packagingItem->id)
            ->whereHas('costing', fn ($query) => $query->where('recipe_version_id', $secondDraftVersion->id))
            ->value('unit_cost'))->toBe('0.7300');
});

it('rejects editing another users packaging catalog item from costing', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $packagingItem = createPackagingItemForWorkspace([
        'user_id' => $otherUser->id,
        'name' => 'Other Box',
        'unit_cost' => 0.4400,
        'currency' => 'EUR',
    ]);

    app(RecipeWorkbenchService::class)->savePackagingCatalogItem($user, [
        'id' => $packagingItem->id,
        'name' => 'Hijacked Box',
        'unit_cost' => 0.7300,
        'currency' => 'EUR',
    ]);
})->throws(ValidationException::class);

it('authorizes costing records through their owning user', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeSharedCarrierOilIngredient();
    $service = app(RecipeWorkbenchService::class);

    $draftVersion = $service->save($user, $soapFamily, soapDraftPayload($ingredient));
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($draftVersion->recipe_id);
    $service->saveCosting($user, $recipe, [
        'oil_weight_for_costing' => 1000,
        'oil_unit_for_costing' => 'g',
        'units_produced' => 8,
        'currency' => 'EUR',
        'items' => [
            [
                'ingredient_id' => $ingredient->id,
                'phase_key' => 'saponified_oils',
                'position' => 1,
                'price_per_kg' => 8.9123,
            ],
        ],
        'packaging_items' => [
            [
                'packaging_item_id' => null,
                'name' => 'Box',
                'unit_cost' => 1.2,
                'components_per_unit' => 2,
            ],
        ],
    ]);

    $costing = RecipeVersionCosting::query()
        ->with(['items', 'packagingItems'])
        ->where('recipe_version_id', $draftVersion->id)
        ->where('user_id', $user->id)
        ->firstOrFail();
    $packagingItem = createPackagingItemForWorkspace([
        'user_id' => $user->id,
        'name' => 'Gift Box',
        'unit_cost' => 0.4400,
        'currency' => 'EUR',
    ]);

    expect($user->can('create', PackagingItem::class))->toBeTrue()
        ->and($user->can('update', $packagingItem))->toBeTrue()
        ->and($otherUser->can('update', $packagingItem))->toBeFalse()
        ->and($user->can('update', $costing))->toBeTrue()
        ->and($otherUser->can('update', $costing))->toBeFalse()
        ->and($user->can('update', $costing->items->first()))->toBeTrue()
        ->and($otherUser->can('update', $costing->items->first()))->toBeFalse()
        ->and($user->can('update', $costing->packagingItems->first()))->toBeTrue()
        ->and($otherUser->can('update', $costing->packagingItems->first()))->toBeFalse()
        ->and($user->can('forceDelete', $costing))->toBeFalse();
});

it('propagates the workspace ingredient price to live costing rows', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeSharedCarrierOilIngredient();
    $service = app(RecipeWorkbenchService::class);

    $draftVersion = $service->save($user, $soapFamily, soapDraftPayload($ingredient));
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($draftVersion->recipe_id);

    $service->saveCosting($user, $recipe, [
        'oil_weight_for_costing' => 1000,
        'oil_unit_for_costing' => 'g',
        'units_produced' => 10,
        'currency' => 'EUR',
        'items' => [
            [
                'ingredient_id' => $ingredient->id,
                'phase_key' => 'saponified_oils',
                'position' => 1,
                'price_per_kg' => 6.4,
            ],
        ],
        'packaging_items' => [],
    ]);

    rememberIngredientPriceForWorkspace($user, $ingredient, '19.99', 'EUR');

    $costing = $service->costingPayload($recipe->fresh(), $user);

    $oilRows = collect($costing['item_prices'])->where('phase_key', 'saponified_oils')->values();

    expect($oilRows[0]['price_per_kg'])->toBe(19.99);
});

it('preserves duplicate ingredient row prices while updating price memory', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeSharedCarrierOilIngredient();
    $payload = soapDraftPayload($ingredient);
    $payload['phase_items']['saponified_oils'] = [
        [
            'ingredient_id' => $ingredient->id,
            'percentage' => 60,
            'weight' => 600,
            'note' => null,
        ],
        [
            'ingredient_id' => $ingredient->id,
            'percentage' => 40,
            'weight' => 400,
            'note' => null,
        ],
    ];
    $service = app(RecipeWorkbenchService::class);

    $draftVersion = $service->save($user, $soapFamily, $payload);
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($draftVersion->recipe_id);

    $service->saveCosting($user, $recipe, [
        'oil_weight_for_costing' => 1000,
        'oil_unit_for_costing' => 'g',
        'units_produced' => 10,
        'currency' => 'EUR',
        'items' => [
            [
                'ingredient_id' => $ingredient->id,
                'phase_key' => 'saponified_oils',
                'position' => 1,
                'price_per_kg' => 3.1,
            ],
            [
                'ingredient_id' => $ingredient->id,
                'phase_key' => 'saponified_oils',
                'position' => 2,
                'price_per_kg' => 7.2,
            ],
        ],
        'packaging_items' => [],
    ]);

    $costing = RecipeVersionCosting::query()
        ->where('recipe_version_id', $draftVersion->id)
        ->where('user_id', $user->id)
        ->firstOrFail();

    expect(RecipeVersionCostingItem::query()
        ->where('recipe_version_costing_id', $costing->id)
        ->where('phase_key', 'saponified_oils')
        ->orderBy('position')
        ->pluck('price_per_kg')
        ->all())->toBe(['3.1000', '7.2000'])
        ->and(bcmul(CurrentMaterialPrice::query()
            ->where('workspace_id', $user->company()?->id)
            ->where('ingredient_id', $ingredient->id)
            ->value('price_per_canonical_unit'), '1000', 4))->toBe('7.2000');
});

it('preserves duplicate packaging row prices while updating the packaging catalog', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeSharedCarrierOilIngredient();
    $service = app(RecipeWorkbenchService::class);

    $draftVersion = $service->save($user, $soapFamily, soapDraftPayload($ingredient));
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($draftVersion->recipe_id);
    $packagingItem = createPackagingItemForWorkspace([
        'user_id' => $user->id,
        'name' => 'Gift Box',
        'unit_cost' => 0.44,
        'currency' => 'EUR',
    ]);

    $service->saveCosting($user, $recipe, [
        'oil_weight_for_costing' => 1000,
        'oil_unit_for_costing' => 'g',
        'units_produced' => 10,
        'currency' => 'EUR',
        'items' => [],
        'packaging_items' => [
            [
                'packaging_item_id' => $packagingItem->id,
                'name' => $packagingItem->name,
                'unit_cost' => 0.31,
                'components_per_unit' => 1,
            ],
            [
                'packaging_item_id' => $packagingItem->id,
                'name' => $packagingItem->name,
                'unit_cost' => 0.72,
                'components_per_unit' => 2,
            ],
        ],
    ]);

    $costing = RecipeVersionCosting::query()
        ->where('recipe_version_id', $draftVersion->id)
        ->where('user_id', $user->id)
        ->firstOrFail();

    expect(RecipeVersionCostingPackagingItem::query()
        ->where('recipe_version_costing_id', $costing->id)
        ->orderBy('id')
        ->pluck('unit_cost')
        ->all())->toBe(['0.3100', '0.7200'])
        ->and($packagingItem->fresh()->unit_cost)->toBe('0.720000000000');
});

it('propagates ingredient price memory changes to linked live costing rows', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeSharedCarrierOilIngredient();
    $otherIngredient = makeSharedCarrierOilIngredient();
    $service = app(RecipeWorkbenchService::class);

    $firstVersion = $service->save($user, $soapFamily, soapDraftPayload($ingredient, name: 'First Recipe'));
    $firstRecipe = Recipe::withoutGlobalScopes()->findOrFail($firstVersion->recipe_id);
    app(RecipeVersionCostingSynchronizer::class)->ensureCosting($firstVersion, $user);

    $secondVersion = $service->save($user, $soapFamily, soapDraftPayload($ingredient, name: 'Second Recipe'));
    $secondRecipe = Recipe::withoutGlobalScopes()->findOrFail($secondVersion->recipe_id);
    app(RecipeVersionCostingSynchronizer::class)->ensureCosting($secondVersion, $user);

    $otherUserVersion = $service->save($otherUser, $soapFamily, soapDraftPayload($ingredient, name: 'Other User Recipe'));
    $otherUserRecipe = Recipe::withoutGlobalScopes()->findOrFail($otherUserVersion->recipe_id);
    app(RecipeVersionCostingSynchronizer::class)->ensureCosting($otherUserVersion, $otherUser);

    $otherIngredientVersion = $service->save($user, $soapFamily, soapDraftPayload($otherIngredient, name: 'Other Ingredient Recipe'));
    $otherIngredientRecipe = Recipe::withoutGlobalScopes()->findOrFail($otherIngredientVersion->recipe_id);
    app(RecipeVersionCostingSynchronizer::class)->ensureCosting($otherIngredientVersion, $user);

    rememberIngredientPriceForWorkspace($user, $ingredient, '17.43219');

    expect(RecipeVersionCostingItem::query()
        ->where('ingredient_id', $ingredient->id)
        ->whereHas('costing', fn ($query) => $query->where('user_id', $user->id))
        ->orderBy('id')
        ->pluck('price_per_kg')
        ->all())->toBe(['17.4322', '17.4322'])
        ->and(RecipeVersionCostingItem::query()
            ->where('ingredient_id', $ingredient->id)
            ->whereHas('costing', fn ($query) => $query->where('user_id', $otherUser->id))
            ->value('price_per_kg'))->toBeNull()
        ->and(RecipeVersionCostingItem::query()
            ->where('ingredient_id', $otherIngredient->id)
            ->whereHas('costing', fn ($query) => $query->where('user_id', $user->id))
            ->value('price_per_kg'))->toBeNull();
});

it('propagates packaging catalog unit cost changes to linked live costing rows', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeSharedCarrierOilIngredient();
    $service = app(RecipeWorkbenchService::class);
    $packagingItem = createPackagingItemForWorkspace([
        'user_id' => $user->id,
        'name' => 'Gift Box',
        'unit_cost' => 0.44,
        'currency' => 'EUR',
    ]);
    $otherPackagingItem = createPackagingItemForWorkspace([
        'user_id' => $otherUser->id,
        'name' => 'Other Gift Box',
        'unit_cost' => 0.88,
        'currency' => 'EUR',
    ]);

    $firstVersion = $service->save($user, $soapFamily, soapDraftPayload($ingredient, name: 'First Recipe') + [
        'packaging_items' => [
            [
                'packaging_item_id' => $packagingItem->id,
                'name' => $packagingItem->name,
                'components_per_unit' => 1,
                'notes' => null,
            ],
        ],
    ]);
    app(RecipeVersionCostingSynchronizer::class)->ensureCosting($firstVersion, $user);

    $secondVersion = $service->save($user, $soapFamily, soapDraftPayload($ingredient, name: 'Second Recipe') + [
        'packaging_items' => [
            [
                'packaging_item_id' => $packagingItem->id,
                'name' => $packagingItem->name,
                'components_per_unit' => 2,
                'notes' => null,
            ],
        ],
    ]);
    app(RecipeVersionCostingSynchronizer::class)->ensureCosting($secondVersion, $user);

    $otherUserVersion = $service->save($otherUser, $soapFamily, soapDraftPayload($ingredient, name: 'Other User Recipe') + [
        'packaging_items' => [
            [
                'packaging_item_id' => $otherPackagingItem->id,
                'name' => $otherPackagingItem->name,
                'components_per_unit' => 1,
                'notes' => null,
            ],
        ],
    ]);
    app(RecipeVersionCostingSynchronizer::class)->ensureCosting($otherUserVersion, $otherUser);

    app(PackagingItemAuthoringService::class)->updateUnitCost($packagingItem, $user, 1.23789);

    expect(RecipeVersionCostingPackagingItem::query()
        ->where('packaging_item_id', $packagingItem->id)
        ->whereHas('costing', fn ($query) => $query->where('user_id', $user->id))
        ->orderBy('id')
        ->pluck('unit_cost')
        ->all())->toBe(['1.2379', '1.2379'])
        ->and(RecipeVersionCostingPackagingItem::query()
            ->where('packaging_item_id', $otherPackagingItem->id)
            ->whereHas('costing', fn ($query) => $query->where('user_id', $otherUser->id))
            ->value('unit_cost'))->toBe('0.8800');
});

it('preserves entered pricing and packaging when a draft is saved', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeSharedCarrierOilIngredient();
    $service = app(RecipeWorkbenchService::class);

    $draftVersion = $service->save($user, $soapFamily, soapDraftPayload($ingredient, name: 'Costed Draft'));
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($draftVersion->recipe_id);
    $packagingItem = createPackagingItemForWorkspace([
        'user_id' => $user->id,
        'name' => 'Bow 100 g',
        'unit_cost' => 0.4400,
        'currency' => 'EUR',
    ]);

    $service->saveCosting($user, $recipe, [
        'oil_weight_for_costing' => 1000,
        'oil_unit_for_costing' => 'g',
        'units_produced' => 12,
        'currency' => 'EUR',
        'items' => [
            [
                'ingredient_id' => $ingredient->id,
                'phase_key' => 'saponified_oils',
                'position' => 1,
                'price_per_kg' => 7.8,
            ],
        ],
        'packaging_items' => [
            [
                'packaging_item_id' => $packagingItem->id,
                'name' => $packagingItem->name,
                'unit_cost' => 0.44,
                'components_per_unit' => 2,
            ],
        ],
    ]);

    RecipeVersionCostingItem::query()
        ->whereHas('costing', fn ($query) => $query->where('recipe_version_id', $draftVersion->id))
        ->where('ingredient_id', $ingredient->id)
        ->update(['price_per_kg' => 6.2]);

    $newDraftVersion = $service->publish($user, $soapFamily, soapDraftPayload($ingredient, name: 'Costed Draft'), $recipe);

    $newDraftCosting = RecipeVersionCosting::query()
        ->with(['items', 'packagingItems'])
        ->where('recipe_version_id', $newDraftVersion->id)
        ->where('user_id', $user->id)
        ->firstOrFail();

    expect($newDraftCosting->units_produced)->toBe(12)
        ->and($newDraftCosting->items)->toHaveCount(2)
        ->and((float) $newDraftCosting->items->firstWhere('phase_key', 'saponified_oils')->price_per_kg)->toBe(6.2)
        ->and($newDraftCosting->packagingItems)->toHaveCount(1)
        ->and($newDraftCosting->packagingItems->first()->name)->toBe('Bow 100 g')
        ->and((float) $newDraftCosting->packagingItems->first()->quantity)->toBe(2.0);

    expect($newDraftVersion->id)->toBe($draftVersion->id);

    expect(RecipeVersionCosting::query()
        ->where('recipe_version_id', $draftVersion->id)
        ->where('user_id', $user->id)
        ->exists())->toBeTrue();
});

it('removes obsolete costing rows from the published version when formula ingredients change', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $removedIngredient = makeSharedCarrierOilIngredient();
    $retainedIngredient = makeSharedCarrierOilIngredient();
    $service = app(RecipeWorkbenchService::class);

    $draftVersion = $service->save($user, $soapFamily, soapDraftPayload($removedIngredient));
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($draftVersion->recipe_id);
    app(RecipeVersionCostingSynchronizer::class)->ensureCosting($draftVersion, $user);

    $newDraftVersion = $service->publish(
        $user,
        $soapFamily,
        soapDraftPayload($retainedIngredient),
        $recipe,
    );

    expect($newDraftVersion->id)->toBe($draftVersion->id);

    $canonicalNaoh = Ingredient::query()->where('catalog_key', 'CH1')->sole();

    expect(RecipeVersionCostingItem::query()
        ->whereHas('costing', fn ($query) => $query->where('recipe_version_id', $newDraftVersion->id))
        ->pluck('ingredient_id')
        ->sort()->values()->all())->toBe([$canonicalNaoh->id, $retainedIngredient->id]);
});

function makeSharedCarrierOilIngredient(): Ingredient
{
    return Ingredient::factory()->create([
        'category' => IngredientCategory::Lipids,
        'display_name' => 'Olive Oil',
        'inci_name' => 'OLEA EUROPAEA FRUIT OIL',
        'is_soap_saponification_trusted' => true,
        'is_active' => true,
    ]);
}

/**
 * @return array<string, mixed>
 */
function soapDraftPayload(
    Ingredient $ingredient,
    string $name = 'Recipe',
): array {
    return [
        'name' => $name,
        'product_type_id' => testProductTypeIdForFamily('soap'),
        'oil_unit' => 'g',
        'oil_weight' => 1000,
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
                    'ingredient_id' => $ingredient->id,
                    'percentage' => 100,
                    'weight' => 1000,
                    'note' => null,
                ],
            ],
            'additives' => [],
            'fragrance' => [],
        ],
    ];
}

it('keeps one canonical costing after workspace ownership transfers and attributes the saving actor', function (): void {
    $author = User::factory()->create();
    $newOwner = User::factory()->create();
    $family = ProductFamily::factory()->create(['slug' => 'soap']);
    $ingredient = makeSharedCarrierOilIngredient();
    $version = app(RecipeWorkbenchService::class)->save($author, $family, soapDraftPayload($ingredient));
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($version->recipe_id);
    $synchronizer = app(RecipeVersionCostingSynchronizer::class);
    $costing = $synchronizer->ensureCosting($version, $author);
    $packaging = createPackagingItemForWorkspace(['user_id' => $author->id, 'name' => 'Jar', 'unit_cost' => 1]);
    $packagingRow = $costing->packagingItems()->create(['packaging_item_id' => $packaging->id, 'name' => 'Jar', 'unit_cost' => 1, 'quantity' => 1]);
    $item = $costing->items()->where('ingredient_id', $ingredient->id)->sole();
    $recipe->workspace()->withoutGlobalScopes()->update(['owner_user_id' => $newOwner->id]);

    expect($synchronizer->payload($recipe, $newOwner)['settings']['id'])->toBe($costing->id);
    foreach ([$costing, $item, $packagingRow] as $record) {
        foreach (['view', 'update', 'delete'] as $ability) {
            expect($author->can($ability, $record))->toBeFalse()
                ->and($newOwner->can($ability, $record))->toBeTrue();
        }
    }
    foreach (['ensureCosting', 'reconcileExistingCosting', 'reconcileExistingFormulaCosting'] as $method) {
        expect(fn () => $synchronizer->{$method}($version, $author))->toThrow(AuthorizationException::class);
    }
    expect(fn () => $synchronizer->payload($recipe, $author))->toThrow(AuthorizationException::class);
    expect(fn () => $synchronizer->save($version, $author, []))->toThrow(AuthorizationException::class);

    $synchronizer->save($version, $newOwner, [
        'oil_weight_for_costing' => 1000,
        'units_produced' => 10,
        'items' => [['ingredient_id' => $ingredient->id, 'phase_key' => 'saponified_oils', 'position' => 1, 'price_per_kg' => 12.5]],
        'packaging_items' => [['packaging_item_id' => $packaging->id, 'name' => 'Jar', 'quantity' => 1, 'unit_cost' => 2.5]],
    ]);

    expect($costing->fresh()->user_id)->toBe($author->id)
        ->and($costing->fresh()->updatedBy->id)->toBe($newOwner->id)
        ->and(RecipeVersionCosting::where('recipe_version_id', $version->id)->count())->toBe(1);
    $this->assertDatabaseHas('current_material_prices', ['packaging_item_id' => $packaging->id, 'created_by_user_id' => $newOwner->id, 'source_id' => $costing->id]);

    $synchronizer->reconcileExistingFormulaCosting($version, $newOwner);
    expect($costing->fresh()->updated_by_user_id)->toBe($newOwner->id);

    $author->delete();
    expect($costing->fresh()->user_id)->toBeNull()
        ->and($costing->fresh()->items)->not->toBeEmpty()
        ->and($costing->fresh()->packagingItems)->toHaveCount(1);

    $synchronizer->save($version, $newOwner, [
        'packaging_items' => [['packaging_item_id' => $packaging->id, 'name' => 'Jar', 'quantity' => 1, 'unit_cost' => 3]],
    ]);
    expect($costing->fresh()->user_id)->toBeNull()
        ->and($costing->fresh()->packagingItems->sole()->unit_cost)->toBe('3.0000');
    $this->assertDatabaseHas('current_material_prices', ['packaging_item_id' => $packaging->id, 'created_by_user_id' => $newOwner->id, 'source_id' => $costing->id]);
});

it('copies canonical costing to a separate recipe with the actual copy actor', function (): void {
    $author = User::factory()->create();
    $actor = User::factory()->create();
    $family = ProductFamily::factory()->create(['slug' => 'soap']);
    $ingredient = makeSharedCarrierOilIngredient();
    $source = app(RecipeWorkbenchService::class)->save($author, $family, soapDraftPayload($ingredient));
    $service = app(RecipeVersionCostingSynchronizer::class);
    $costing = $service->ensureCosting($source, $author);
    $costing->update(['units_produced' => 15]);
    $source->recipe()->withoutGlobalScopes()->firstOrFail()->workspace()->withoutGlobalScopes()->update(['owner_user_id' => $actor->id]);
    $targetRecipe = Recipe::factory()->create([
        'workspace_id' => $source->workspace_id,
        'owner_type' => $source->owner_type,
        'owner_id' => $source->owner_id,
    ]);
    $target = RecipeVersion::factory()->create([
        'recipe_id' => $targetRecipe->id, 'workspace_id' => $source->workspace_id,
        'owner_type' => $source->owner_type, 'owner_id' => $source->owner_id,
        'is_current' => true,
    ]);

    $service->copyToVersion($source, $target, $actor);

    $copy = RecipeVersionCosting::where('recipe_version_id', $target->id)->sole();
    expect($copy->id)->not->toBe($costing->id)
        ->and($copy->user_id)->toBe($actor->id)
        ->and($copy->updated_by_user_id)->toBe($actor->id)
        ->and($copy->units_produced)->toBe(15);
    $copy->update(['units_produced' => 7]);
    expect($costing->fresh()->units_produced)->toBe(15)
        ->and($costing->fresh()->updated_by_user_id)->toBeNull();
    expect(fn () => $service->copyToVersion($source, $target, $author))->toThrow(AuthorizationException::class);
});
