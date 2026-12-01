<?php

use App\Actions\Ingredients\CreateManufacturedIngredient;
use App\Enums\IngredientCategory;
use App\Enums\MediaAssetUsageRole;
use App\Enums\OwnerType;
use App\Enums\ProductionOutputType;
use App\Enums\Visibility;
use App\Livewire\Dashboard\RecipeWorkbench;
use App\Models\FattyAcid;
use App\Models\IfraAmendment;
use App\Models\IfraProductCategory;
use App\Models\Ingredient;
use App\Models\IngredientFattyAcid;
use App\Models\IngredientSapProfile;
use App\Models\MediaAsset;
use App\Models\PackagingItem;
use App\Models\Plan;
use App\Models\ProductFamily;
use App\Models\ProductType;
use App\Models\ProductTypeIfraCategory;
use App\Models\Recipe;
use App\Models\RecipeItem;
use App\Models\RecipePhase;
use App\Models\RecipeVersion;
use App\Models\RegulatoryRegime;
use App\Models\SupplierListing;
use App\Models\User;
use App\Models\UserEntitlement;
use App\Models\Workspace;
use App\Services\EntitlementService;
use App\Services\MediaAssetUsageService;
use App\Services\MediaStorage;
use App\Services\ProductTypeIfraOptionsBuilder;
use App\Services\RecipeContentUpdater;
use App\Services\RecipeVersionStructureSynchronizer;
use App\Services\RecipeVersionViewDataBuilder;
use App\Services\RecipeWorkbenchService;
use App\Services\RecipeWorkbenchViewDataBuilder;
use App\Support\RichContentAttachmentPaths;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\Process\Process;

use function Pest\Laravel\mock;

uses(RefreshDatabase::class);

it('persists lye liquid substitutions as a share of the calculated dilution liquid', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create(['slug' => 'soap', 'name' => 'Soap']);
    $hydrosol = Ingredient::factory()->create([
        'display_name' => 'Rose hydrosol',
        'inci_name' => 'ROSA DAMASCENA FLOWER WATER',
        'owner_type' => OwnerType::User,
        'owner_id' => $user->id,
        'visibility' => Visibility::Private,
        'is_active' => true,
    ]);
    $payload = workbenchSoapDraftPayload(makeCarrierOilIngredient());
    $payload['phase_items']['lye_water'] = [[
        'ingredient_id' => $hydrosol->id,
        'percentage' => 25,
        'weight' => 0,
        'note' => 'Add chilled',
    ]];

    $version = app(RecipeWorkbenchService::class)->save($user, $soapFamily, $payload);
    $phase = RecipePhase::withoutGlobalScopes()
        ->where('recipe_version_id', $version->id)
        ->where('slug', 'lye_water')
        ->firstOrFail();
    $item = RecipeItem::withoutGlobalScopes()
        ->where('recipe_phase_id', $phase->id)
        ->first();

    expect($item)->not->toBeNull()
        ->and((float) $item->percentage)->toBe(25.0)
        ->and((float) $item->weight)->toBe(95.0)
        ->and($item->note)->toBe('Add chilled');

    $snapshot = app(RecipeWorkbenchService::class)->currentVersionSnapshot(
        Recipe::withoutGlobalScopes()->findOrFail($version->recipe_id),
    );

    expect($snapshot['calculation']['lye']['liquid_composition']['water_weight'])->toBe(285.0)
        ->and($snapshot['calculation']['lye']['liquid_composition']['substitutions'][0]['weight'])->toBe(95.0);

    $ingredientRows = collect($snapshot['labeling']['ingredient_rows'])->keyBy('label');

    expect($ingredientRows['AQUA']['weight'])->toBe(285.0)
        ->and($ingredientRows['ROSA DAMASCENA FLOWER WATER']['weight'])->toBe(95.0)
        ->and($ingredientRows['ROSA DAMASCENA FLOWER WATER']['kind'])->toBe('lye_liquid');
});

it('accepts four dilution liquid additions and persists each row', function (): void {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create(['slug' => 'soap', 'name' => 'Soap']);
    $liquids = Ingredient::factory()->count(4)->create(['is_active' => true]);
    $payload = workbenchSoapDraftPayload(makeCarrierOilIngredient());
    $payload['phase_items']['lye_water'] = $liquids->map(fn (Ingredient $liquid): array => [
        'ingredient_id' => $liquid->id,
        'percentage' => 25,
        'weight' => 0,
    ])->all();

    $version = app(RecipeWorkbenchService::class)->save($user, $soapFamily, $payload);
    $phase = RecipePhase::withoutGlobalScopes()
        ->where('recipe_version_id', $version->id)
        ->where('slug', 'lye_water')
        ->firstOrFail();
    $items = RecipeItem::withoutGlobalScopes()
        ->where('recipe_phase_id', $phase->id)
        ->get();

    expect($items)->toHaveCount(4);
});

it('rejects five raw dilution liquid rows before preview or save processing', function (): void {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create(['slug' => 'soap', 'name' => 'Soap']);
    $payload = workbenchSoapDraftPayload(makeCarrierOilIngredient());
    $payload['phase_items']['saponified_oils'] = [];
    $payload['phase_items']['lye_water'] = array_fill(0, 5, [
        'ingredient_id' => null,
        'percentage' => 0,
        'weight' => 0,
    ]);
    $message = __('workbench.validation.lye_liquid_max_rows', ['max' => 4]);

    expect(fn () => app(RecipeWorkbenchService::class)->previewSoapCalculation($payload, $user))
        ->toThrow(ValidationException::class, $message)
        ->and(function () use ($payload, $user, $message): void {
            $payload['manufacturing_mode'] = 'blend_only';

            expect(fn () => app(RecipeWorkbenchService::class)->previewSoapCalculation($payload, $user))
                ->toThrow(ValidationException::class, $message);
        })
        ->and(fn () => app(RecipeWorkbenchService::class)->save($user, $soapFamily, $payload))
        ->toThrow(ValidationException::class, $message);
});

it('rejects lye liquid substitutions above one hundred percent', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create(['slug' => 'soap', 'name' => 'Soap']);
    $hydrosol = Ingredient::factory()->create(['is_active' => true]);
    $milk = Ingredient::factory()->create(['is_active' => true]);
    $payload = workbenchSoapDraftPayload(makeCarrierOilIngredient());
    $payload['phase_items']['lye_water'] = [
        ['ingredient_id' => $hydrosol->id, 'percentage' => 60, 'weight' => 0],
        ['ingredient_id' => $milk->id, 'percentage' => 41, 'weight' => 0],
    ];

    app(RecipeWorkbenchService::class)->save($user, $soapFamily, $payload);
})->throws(ValidationException::class);

it('rejects soapmaking alkalis as lye liquid replacements in preview and persistence', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create(['slug' => 'soap', 'name' => 'Soap']);
    $alkali = Ingredient::factory()->create([
        'category' => IngredientCategory::SoapmakingAlkalis,
        'display_name' => 'Sodium hydroxide',
        'is_active' => true,
    ]);
    $payload = workbenchSoapDraftPayload(makeCarrierOilIngredient());
    $payload['phase_items']['lye_water'] = [[
        'ingredient_id' => $alkali->id,
        'percentage' => 25,
        'weight' => 0,
    ]];
    $message = 'Soapmaking alkalis cannot be used as dilution-liquid replacements.';

    expect(fn () => app(RecipeWorkbenchService::class)->previewSoapCalculation($payload, $user))
        ->toThrow(ValidationException::class, $message)
        ->and(fn () => app(RecipeWorkbenchService::class)->save($user, $soapFamily, $payload))
        ->toThrow(ValidationException::class, $message);
});

it('rejects positive lye liquid replacements without an active accessible ingredient', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create(['slug' => 'soap', 'name' => 'Soap']);
    $inaccessibleIngredient = Ingredient::factory()->create([
        'owner_type' => OwnerType::User,
        'owner_id' => $otherUser->id,
        'visibility' => Visibility::Private,
        'is_active' => true,
    ]);
    $message = 'Select an active, accessible ingredient for each dilution-liquid replacement.';

    foreach ([null, 999999, $inaccessibleIngredient->id] as $ingredientId) {
        $payload = workbenchSoapDraftPayload(makeCarrierOilIngredient());
        $payload['phase_items']['lye_water'] = [[
            'ingredient_id' => $ingredientId,
            'percentage' => 25,
            'weight' => 0,
        ]];

        expect(fn () => app(RecipeWorkbenchService::class)->previewSoapCalculation($payload, $user))
            ->toThrow(ValidationException::class, $message)
            ->and(fn () => app(RecipeWorkbenchService::class)->save($user, $soapFamily, $payload))
            ->toThrow(ValidationException::class, $message);
    }
});

it('ignores blank zero percentage lye liquid placeholders in preview and persistence', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create(['slug' => 'soap', 'name' => 'Soap']);
    $payload = workbenchSoapDraftPayload(makeCarrierOilIngredient());
    $payload['phase_items']['lye_water'] = [[
        'ingredient_id' => null,
        'percentage' => '',
        'weight' => 0,
    ]];

    $preview = app(RecipeWorkbenchService::class)->previewSoapCalculation($payload, $user);
    $version = app(RecipeWorkbenchService::class)->save($user, $soapFamily, $payload);
    $lyeLiquidPhase = RecipePhase::withoutGlobalScopes()
        ->where('recipe_version_id', $version->id)
        ->where('slug', 'lye_water')
        ->firstOrFail();

    expect($preview['lye']['liquid_composition']['substitutions'])->toBe([])
        ->and($lyeLiquidPhase->items)->toHaveCount(0);
});

it('limits null user lye liquid previews to public ingredients', function () {
    $owner = User::factory()->create();
    $workspace = Workspace::factory()->create(['owner_user_id' => $owner->id]);
    $privateIngredient = Ingredient::factory()->create([
        'owner_type' => OwnerType::Workspace,
        'owner_id' => $workspace->id,
        'workspace_id' => $workspace->id,
        'visibility' => Visibility::Private,
        'is_active' => true,
    ]);
    $publicIngredient = Ingredient::factory()->create([
        'visibility' => Visibility::Public,
        'is_active' => true,
    ]);
    $message = 'Select an active, accessible ingredient for each dilution-liquid replacement.';

    $privatePayload = workbenchSoapDraftPayload(makeCarrierOilIngredient());
    $privatePayload['phase_items']['lye_water'] = [[
        'ingredient_id' => $privateIngredient->id,
        'percentage' => 25,
    ]];
    $publicPayload = workbenchSoapDraftPayload(makeCarrierOilIngredient());
    $publicPayload['phase_items']['lye_water'] = [[
        'ingredient_id' => $publicIngredient->id,
        'percentage' => 25,
    ]];

    expect(fn () => app(RecipeWorkbenchService::class)->previewSoapCalculation($privatePayload))
        ->toThrow(ValidationException::class, $message)
        ->and(app(RecipeWorkbenchService::class)->previewSoapCalculation($privatePayload, $owner))
        ->toHaveKey('lye.liquid_composition.substitutions.0.ingredient_id', $privateIngredient->id)
        ->and(app(RecipeWorkbenchService::class)->previewSoapCalculation($publicPayload))
        ->toHaveKey('lye.liquid_composition.substitutions.0.ingredient_id', $publicIngredient->id);
});

it('does not repeat lye ingredient validation queries while saving', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create(['slug' => 'soap', 'name' => 'Soap']);
    $hydrosol = Ingredient::factory()->create(['is_active' => true]);
    $payload = workbenchSoapDraftPayload(makeCarrierOilIngredient());
    $payload['phase_items']['lye_water'] = [[
        'ingredient_id' => $hydrosol->id,
        'percentage' => 25,
    ]];
    $ingredientQueries = [];

    DB::listen(function ($query) use (&$ingredientQueries): void {
        if (str_contains($query->sql, 'from "ingredients"')) {
            $ingredientQueries[] = $query->sql;
        }
    });

    app(RecipeWorkbenchService::class)->save($user, $soapFamily, $payload);

    expect($ingredientQueries)->toHaveCount(4);
});

it('creates an active workspace manufactured ingredient for inline recipe output setup', function () {
    $user = User::factory()->create();

    $ingredient = app(CreateManufacturedIngredient::class)->handle($user, 'Turmeric oil macerate');

    expect($ingredient->fresh())
        ->display_name->toBe('Turmeric oil macerate')
        ->is_manufactured->toBeTrue()
        ->is_active->toBeTrue()
        ->owner_type->toBe(OwnerType::Workspace)
        ->owner_id->toBe($user->company()->id)
        ->workspace_id->toBe($user->company()->id)
        ->visibility->toBe(Visibility::Private)
        ->and(SupplierListing::query()->where('ingredient_id', $ingredient->id)->count())->toBe(0);
});

it('exposes product or ingredient identity at the start of formula settings', function (): void {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $productType = ProductType::factory()->create(['product_family_id' => $soapFamily->id]);
    app(CreateManufacturedIngredient::class)->handle($user, 'Turmeric oil macerate');

    $this->actingAs($user)
        ->get(route('recipes.create', ['family' => 'soap', 'type' => $productType->slug]))
        ->assertSuccessful()
        ->assertSee('data-formula-output-type', false)
        ->assertSee('id="setting-formula-output-type"', false)
        ->assertSee('This formula produces')
        ->assertSee('Product')
        ->assertSee('Ingredient')
        ->assertSee('Turmeric oil macerate');
});

it('keeps product identity in formula settings and composition output in its own tab', function (): void {
    $formulaSettings = file_get_contents(resource_path('views/livewire/dashboard/partials/recipe-workbench/formula-settings.blade.php'));
    $formulaOutputType = file_get_contents(resource_path('views/livewire/dashboard/partials/recipe-workbench/formula-output-type.blade.php'));
    $outputTab = file_get_contents(resource_path('views/livewire/dashboard/partials/recipe-workbench/output-tab.blade.php'));
    $publicFormulaSettings = view('livewire.dashboard.partials.recipe-workbench.formula-settings', [
        'isPublicCalculator' => true,
    ])->render();

    expect($formulaSettings)
        ->toContain('recipe-workbench.formula-output-type')
        ->and($formulaOutputType)
        ->toContain('data-formula-output-type')
        ->toContain('role="radiogroup"')
        ->toContain(':aria-checked="productionOutputType === \'finished_product\'"')
        ->toContain(':aria-checked="productionOutputType === \'manufactured_ingredient\'"')
        ->not->toContain('readyDelayDays')
        ->not->toContain('productReference')
        ->not->toContain('nominalContentValue')
        ->not->toContain('duplicateFormula()')
        ->and($outputTab)
        ->not->toContain('production-output-settings')
        ->not->toContain('formula-output-type')
        ->and($publicFormulaSettings)
        ->not->toContain('data-formula-output-type');
});

it('persists manufactured ingredient output configuration through recipe save, reload, and duplication', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $carrierOil = makeCarrierOilIngredient();
    $outputIngredient = app(CreateManufacturedIngredient::class)->handle($user, 'Turmeric oil macerate');
    $payload = workbenchSoapDraftPayload($carrierOil, name: 'Turmeric macerate');
    $payload['production_output_type'] = ProductionOutputType::ManufacturedIngredient->value;
    $payload['output_ingredient_id'] = $outputIngredient->id;
    $payload['ready_delay_days'] = 12;

    $service = app(RecipeWorkbenchService::class);
    $savedVersion = $service->save($user, $soapFamily, $payload);
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($savedVersion->recipe_id);
    $workbenchPayload = $service->currentVersionPayload($recipe);
    $duplicateVersion = $service->duplicateRecipe($user, $recipe);
    $duplicate = Recipe::withoutGlobalScopes()->findOrFail($duplicateVersion->recipe_id);

    expect($recipe->production_output_type)->toBe(ProductionOutputType::ManufacturedIngredient)
        ->and($recipe->output_ingredient_id)->toBe($outputIngredient->id)
        ->and($recipe->ready_delay_days)->toBe(12)
        ->and($workbenchPayload['productionOutputType'])->toBe(ProductionOutputType::ManufacturedIngredient->value)
        ->and($workbenchPayload['outputIngredientId'])->toBe($outputIngredient->id)
        ->and($workbenchPayload['readyDelayDays'])->toBe(12)
        ->and($duplicate->production_output_type)->toBe(ProductionOutputType::ManufacturedIngredient)
        ->and($duplicate->output_ingredient_id)->toBe($outputIngredient->id)
        ->and($duplicate->ready_delay_days)->toBe(12);
});

it('persists optional finished product reference and nominal content through save and reload', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $payload = workbenchSoapDraftPayload(makeCarrierOilIngredient(), name: 'Lavender soap 100 g');
    $payload['product_reference'] = ' lav-100 ';
    $payload['nominal_content_value'] = 100;
    $payload['nominal_content_unit'] = 'g';

    $service = app(RecipeWorkbenchService::class);
    $savedVersion = $service->save($user, $soapFamily, $payload);
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($savedVersion->recipe_id);
    $workbenchPayload = $service->currentVersionPayload($recipe);

    expect($recipe->product_reference)->toBe('LAV-100')
        ->and((float) $recipe->nominal_content_value)->toBe(100.0)
        ->and($recipe->nominal_content_unit?->value)->toBe('g')
        ->and($workbenchPayload['productReference'])->toBe('LAV-100')
        ->and($workbenchPayload['nominalContentValue'])->toBe(100.0)
        ->and($workbenchPayload['nominalContentUnit'])->toBe('g');
});

it('allows finished product reference and nominal content to be omitted', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);

    $savedVersion = app(RecipeWorkbenchService::class)->save(
        $user,
        $soapFamily,
        workbenchSoapDraftPayload(makeCarrierOilIngredient()),
    );
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($savedVersion->recipe_id);

    expect($recipe->product_reference)->toBeNull()
        ->and($recipe->nominal_content_value)->toBeNull()
        ->and($recipe->nominal_content_unit)->toBeNull();
});

it('duplicates a product for another size while clearing its unique reference', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $payload = workbenchSoapDraftPayload(makeCarrierOilIngredient(), name: 'Lavender soap 100 g');
    $payload['product_reference'] = 'LAV-100';
    $payload['nominal_content_value'] = 100;
    $payload['nominal_content_unit'] = 'g';
    $payload['ready_delay_days'] = 42;
    $payload['packaging_items'] = [[
        'packaging_item_id' => null,
        'name' => '100 g soap box',
        'components_per_unit' => 1,
        'notes' => 'Primary packaging',
    ]];

    $service = app(RecipeWorkbenchService::class);
    $savedVersion = $service->save($user, $soapFamily, $payload);
    $source = Recipe::withoutGlobalScopes()->findOrFail($savedVersion->recipe_id);
    $duplicateVersion = $service->duplicateRecipe($user, $source);
    $duplicate = Recipe::withoutGlobalScopes()->findOrFail($duplicateVersion->recipe_id);

    expect($duplicate->name)->toBe('Copy of Lavender soap 100 g')
        ->and($duplicate->product_reference)->toBeNull()
        ->and((float) $duplicate->nominal_content_value)->toBe(100.0)
        ->and($duplicate->nominal_content_unit?->value)->toBe('g')
        ->and($duplicate->ready_delay_days)->toBe(42)
        ->and($duplicateVersion->packagingItems)->toHaveCount(1)
        ->and($duplicateVersion->packagingItems->first()?->name)->toBe('100 g soap box')
        ->and((float) $duplicateVersion->packagingItems->first()?->components_per_unit)->toBe(1.0);
});

it('requires a finished product reference to be unique within its workspace', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $service = app(RecipeWorkbenchService::class);
    $firstPayload = workbenchSoapDraftPayload(makeCarrierOilIngredient(), name: 'Lavender soap');
    $firstPayload['product_reference'] = 'LAV-100';
    $service->save($user, $soapFamily, $firstPayload);

    $secondPayload = workbenchSoapDraftPayload(makeCarrierOilIngredient(), name: 'Another lavender soap');
    $secondPayload['product_reference'] = ' lav-100 ';

    expect(fn () => $service->save($user, $soapFamily, $secondPayload))
        ->toThrow(ValidationException::class, 'product reference');
});

it('requires a valid manufactured ingredient when a recipe output is configured as manufactured', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $payload = workbenchSoapDraftPayload(makeCarrierOilIngredient());
    $payload['production_output_type'] = ProductionOutputType::ManufacturedIngredient->value;

    expect(fn () => app(RecipeWorkbenchService::class)->save($user, $soapFamily, $payload))
        ->toThrow(ValidationException::class);
});

it('does not allow a finished product recipe to point at an output ingredient', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $outputIngredient = app(CreateManufacturedIngredient::class)->handle($user, 'Turmeric oil macerate');
    $payload = workbenchSoapDraftPayload(makeCarrierOilIngredient());
    $payload['production_output_type'] = ProductionOutputType::FinishedProduct->value;
    $payload['output_ingredient_id'] = $outputIngredient->id;

    expect(fn () => app(RecipeWorkbenchService::class)->save($user, $soapFamily, $payload))
        ->toThrow(ValidationException::class);
});

beforeEach(function () {
    Storage::fake(MediaStorage::recipeDisk());
});

it('syncs the parent recipe name when a saved draft is renamed', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeCarrierOilIngredient();
    $service = app(RecipeWorkbenchService::class);

    $draftVersion = $service->save(
        $user,
        $soapFamily,
        workbenchSoapDraftPayload($ingredient, name: 'Recipe A'),
    );
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($draftVersion->recipe_id);

    $service->save(
        $user,
        $soapFamily,
        workbenchSoapDraftPayload($ingredient, name: 'Recipe B'),
        $recipe,
    );

    $recipe = $recipe->fresh();
    $workspace = $user->company();

    expect($recipe->name)->toBe('Recipe B')
        ->and($workspace)->not->toBeNull()
        ->and($workspace->owner_user_id)->toBe($user->id)
        ->and($recipe->workspace_id)->toBe($workspace->id)
        ->and($recipe->owner_type)->toBe(OwnerType::Workspace)
        ->and($recipe->owner_id)->toBe($workspace->id)
        ->and($recipe->created_by)->toBe($user->id)
        ->and(RecipeVersion::withoutGlobalScopes()
            ->where('recipe_id', $draftVersion->recipe_id)
            ->where('is_current', true)
            ->count())->toBe(1);
});

it('returns a structured error instead of throwing when oil weight is invalid', function () {
    $user = User::factory()->create();
    ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeCarrierOilIngredient();

    $this->actingAs($user);

    $component = app(RecipeWorkbench::class);
    $component->mount();

    $result = $component->save(
        workbenchSoapDraftPayload($ingredient, oilWeight: 0),
        app(RecipeWorkbenchService::class),
        app(RecipeContentUpdater::class),
    );

    expect($result['ok'])->toBeFalse()
        ->and($result['errors'])->toHaveKey('oil_weight')
        ->and($result['errors']['oil_weight'][0])->toContain('oil weight');
});

it('does not save a draft from a mounted component after the auth session is gone', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeCarrierOilIngredient();

    $this->actingAs($user);

    $component = app(RecipeWorkbench::class);
    $component->mount();

    auth()->logout();

    $result = $component->save(
        workbenchSoapDraftPayload($ingredient, name: 'Fallback Draft'),
        app(RecipeWorkbenchService::class),
        app(RecipeContentUpdater::class),
    );

    expect($result['ok'])->toBeFalse()
        ->and($result['message'])->toContain('signed in')
        ->and(Recipe::withoutGlobalScopes()->where('name', 'Fallback Draft')->exists())->toBeFalse()
        ->and($soapFamily->exists)->toBeTrue();
});

it('establishes editing protection after creation without reopening the workbench', function (string $method): void {
    $workspace = Workspace::factory()->create();
    UserEntitlement::factory()->for($workspace->owner, 'user')->for(Plan::factory()->create(['allows_collaboration' => true]))->create();
    ProductFamily::factory()->create(['slug' => 'soap', 'name' => 'Soap']);
    $ingredient = makeCarrierOilIngredient();
    $this->actingAs($workspace->owner);
    $component = app(RecipeWorkbench::class);
    $component->mount();
    $draft = workbenchSoapDraftPayload($ingredient, name: 'New formula');
    $service = app(RecipeWorkbenchService::class);
    $content = app(RecipeContentUpdater::class);

    $result = $component->{$method}($draft, $service, $content);

    expect($result['ok'])->toBeTrue();
    expect($result)->toHaveKey('editing');
    expect($result['editing']['status'])->toBe('available');
    expect($component->expectedVersionId)->toBe($result['editing']['current_version_id']);
    $this->assertDatabaseCount('recipe_edit_leases', 0);

    $reservation = $component->beginEditing((string) Str::uuid());
    expect($reservation['editing']['status'])->toBe('acquired');
    $draft['name'] = 'Continued formula';
    $continued = $component->save($draft, $service, $content);
    expect($continued['ok'])->toBeTrue();
    expect($continued['editing']['recipe_revision'])->toBe($result['editing']['recipe_revision'] + 1);
})->with(['save', 'publish']);

it('returns a saved snapshot and revisions without rendering an already published formula', function (string $method): void {
    $user = User::factory()->create();
    $family = ProductFamily::factory()->create(['slug' => 'soap', 'name' => 'Soap']);
    $ingredient = makeCarrierOilIngredient();
    $draft = workbenchSoapDraftPayload($ingredient, name: 'Original formula');
    $version = app(RecipeWorkbenchService::class)->save($user, $family, $draft);
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($version->recipe_id);
    $this->actingAs($user);

    $component = Livewire::test(RecipeWorkbench::class, ['recipe' => $recipe])
        ->call('beginEditing', (string) Str::uuid())
        ->call('publish', $draft)
        ->assertRenderNotSkipped()
        ->assertSee(__('workbench.header.product_sheet'));
    $revision = $component->get('expectedRecipeRevision');

    $component->call($method, workbenchSoapDraftPayload($ingredient, name: 'Changed formula'))
        ->assertRenderSkipped()
        ->assertReturned(fn (array $response): bool => $response['ok']
            && $response['snapshot']['draft']['formulaName'] === 'Changed formula'
            && $response['editing']['recipe_revision'] === $revision + 1)
        ->assertSet('expectedRecipeRevision', $revision + 1);

    $component->set('data.manufacturing_instructions', '<p>Prepare the mould.</p>')
        ->call('publish', workbenchSoapDraftPayload($ingredient, name: 'Changed formula'))
        ->assertRenderNotSkipped()
        ->assertReturned(fn (array $response): bool => $response['ok']
            && $response['snapshot']['draft']['manufacturingInstructions'] === '<p>Prepare the mould.</p>');

    $component->update(calls: [
        ['method' => $method, 'params' => [workbenchSoapDraftPayload($ingredient, name: 'Bundled save')]],
        ['method' => 'saveRecipeContent', 'params' => []],
    ])->assertRenderNotSkipped();

    $mountedRevision = $component->get('expectedRecipeRevision');
    $recipe->increment('edit_revision');
    $component->call($method, workbenchSoapDraftPayload($ingredient, name: 'Stale edit'))
        ->assertRenderNotSkipped()
        ->assertHasErrors('edit_revision')
        ->assertSet('expectedRecipeRevision', $mountedRevision);
})->with(['save', 'publish']);

it('returns the saved recipe state with each save because the bench does not re-render', function (): void {
    $user = User::factory()->create();
    ProductFamily::factory()->create(['slug' => 'soap', 'name' => 'Soap']);
    $ingredient = makeCarrierOilIngredient();
    $this->actingAs($user);
    $service = app(RecipeWorkbenchService::class);
    $content = app(RecipeContentUpdater::class);

    // Livewire leaves the bench root's attributes alone, so a save never
    // re-evaluates x-data and re-initializes the Alpine state.
    $document = new DOMDocument;
    $document->loadHTML(Livewire::test(RecipeWorkbench::class)->html(), LIBXML_NOERROR | LIBXML_NOWARNING);
    $root = (new DOMXPath($document))->query('//*[@x-data]')->item(0);
    expect($root->hasAttribute('wire:ignore.self'))->toBeTrue();

    $workbench = app(RecipeWorkbench::class);
    $workbench->mount();
    $saved = $workbench->save(workbenchSoapDraftPayload($ingredient, name: 'Saved state'), $service, $content);
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($saved['snapshot']['draft']['recipe']['id']);

    expect($saved['recipe'])->toMatchArray([
        'id' => $recipe->id,
        'public_id' => $recipe->public_id,
        'is_locked' => false,
        'has_saved_formula' => false,
        'saved_formula_url' => null,
    ]);

    $workbench->beginEditing((string) Str::uuid());
    $published = $workbench->publish(workbenchSoapDraftPayload($ingredient, name: 'Saved state'), $service, $content);

    expect($published['recipe'])->toMatchArray([
        'id' => $recipe->id,
        'has_saved_formula' => true,
        'saved_formula_url' => route('recipes.saved', $recipe),
    ]);
});

it('stores instructions entered before the first draft on the new current version', function () {
    $user = User::factory()->create();
    ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeCarrierOilIngredient();

    $this->actingAs($user);

    $component = app(RecipeWorkbench::class);
    $component->mount();
    $component->data['description'] = '<p>Presentation ready before the first save.</p>';
    $component->data['manufacturing_instructions'] = '<p>Step 1: Prepare the mould.</p>';

    $result = $component->save(
        workbenchSoapDraftPayload($ingredient, name: 'Draft With Content'),
        app(RecipeWorkbenchService::class),
        app(RecipeContentUpdater::class),
    );

    expect($result['ok'])->toBeTrue();

    $recipe = Recipe::withoutGlobalScopes()->findOrFail($result['snapshot']['draft']['recipe']['id']);
    $currentVersion = RecipeVersion::withoutGlobalScopes()
        ->where('recipe_id', $recipe->id)
        ->where('is_current', true)
        ->firstOrFail();

    expect($recipe->description)->toContain('Presentation ready before the first save')
        ->and($recipe->manufacturing_instructions)->toContain('Prepare the mould')
        ->and($currentVersion->manufacturing_instructions)->toBe('<p>Step 1: Prepare the mould.</p>')
        ->and($recipe->featured_image_path)->toBeNull();
});

it('keeps an existing recipe aligned with its current version after a formula save and remount', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeCarrierOilIngredient();
    $service = app(RecipeWorkbenchService::class);
    $draftVersion = $service->save(
        $user,
        $soapFamily,
        workbenchSoapDraftPayload($ingredient, name: 'Existing Formula'),
    );
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($draftVersion->recipe_id);

    $this->actingAs($user);

    $component = app(RecipeWorkbench::class);
    $component->mount($recipe);
    $component->beginEditing((string) Str::uuid());
    $component->data['manufacturing_instructions'] = '<p>Saved from the formula action.</p>';
    $result = $component->save(
        workbenchSoapDraftPayload($ingredient, name: 'Existing Formula'),
        $service,
        app(RecipeContentUpdater::class),
    );

    $remountedComponent = app(RecipeWorkbench::class);
    $remountedComponent->mount($recipe->fresh());

    expect($result['ok'])->toBeTrue()
        ->and($recipe->fresh()->manufacturing_instructions)->toBe('<p>Saved from the formula action.</p>')
        ->and($draftVersion->fresh()->manufacturing_instructions)->toBe('<p>Saved from the formula action.</p>')
        ->and($remountedComponent->data['manufacturing_instructions'])->toBeArray()
        ->and(json_encode($remountedComponent->data['manufacturing_instructions'], JSON_THROW_ON_ERROR))
        ->toContain('Saved from the formula action.');
});

it('synchronizes inline SOP media before an immediate formula save snapshots the current version', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeCarrierOilIngredient();
    $service = app(RecipeWorkbenchService::class);
    $currentVersion = $service->save(
        $user,
        $soapFamily,
        workbenchSoapDraftPayload($ingredient, name: 'Inline SOP Save'),
    );
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($currentVersion->recipe_id);
    $workspace = $user->company();
    $staleAsset = MediaAsset::factory()->ready()->create(['workspace_id' => $workspace->id]);
    $inlineAsset = MediaAsset::factory()->ready()->create(['workspace_id' => $workspace->id]);
    $usages = app(MediaAssetUsageService::class);
    $usages->syncSingle($user, $recipe, MediaAssetUsageRole::RecipeSop, $staleAsset->id);
    $usages->syncSingle($user, $currentVersion, MediaAssetUsageRole::RecipeSop, $staleAsset->id);

    $this->actingAs($user);

    Livewire::test(RecipeWorkbench::class, ['recipe' => $recipe])
        ->call('beginEditing', (string) Str::uuid())
        ->set('data.manufacturing_instructions', recipeWorkbenchTipTapMediaAssets($inlineAsset))
        ->call('save', workbenchSoapDraftPayload($ingredient, name: 'Inline SOP Save'))
        ->assertReturned(fn (array $response): bool => $response['ok'] === true);

    expect($usages->idsFor($recipe, MediaAssetUsageRole::RecipeSop))->toBe([$inlineAsset->id])
        ->and($usages->idsFor($currentVersion, MediaAssetUsageRole::RecipeSop))->toBe([$inlineAsset->id])
        ->and(MediaAsset::query()->whereKey($staleAsset->id)->exists())->toBeTrue();
});

it('rolls back inline SOP usage synchronization when the formula snapshot fails', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeCarrierOilIngredient();
    $currentVersion = app(RecipeWorkbenchService::class)->save(
        $user,
        $soapFamily,
        workbenchSoapDraftPayload($ingredient, name: 'SOP Rollback'),
    );
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($currentVersion->recipe_id);
    $workspace = $user->company();
    $staleAsset = MediaAsset::factory()->ready()->create(['workspace_id' => $workspace->id]);
    $inlineAsset = MediaAsset::factory()->ready()->create(['workspace_id' => $workspace->id]);
    $originalInstructions = recipeWorkbenchInlineMediaHtml($staleAsset);
    $recipe->update(['manufacturing_instructions' => $originalInstructions]);
    $currentVersion->update(['manufacturing_instructions' => $originalInstructions]);
    $usages = app(MediaAssetUsageService::class);
    $usages->syncSingle($user, $recipe, MediaAssetUsageRole::RecipeSop, $staleAsset->id);
    $usages->syncSingle($user, $currentVersion, MediaAssetUsageRole::RecipeSop, $staleAsset->id);
    mock(RecipeVersionStructureSynchronizer::class)
        ->shouldReceive('sync')
        ->once()
        ->andThrow(new RuntimeException('Snapshot failed.'));
    $payload = workbenchSoapDraftPayload($ingredient, name: 'SOP Rollback');
    $payload['manufacturing_instructions'] = recipeWorkbenchInlineMediaHtml($inlineAsset);

    expect(fn () => app(RecipeWorkbenchService::class)->save(
        $user,
        $soapFamily,
        $payload,
        $recipe,
    ))->toThrow(RuntimeException::class, 'Snapshot failed.');

    expect($usages->idsFor($recipe, MediaAssetUsageRole::RecipeSop))->toBe([$staleAsset->id])
        ->and($usages->idsFor($currentVersion, MediaAssetUsageRole::RecipeSop))->toBe([$staleAsset->id])
        ->and($recipe->fresh()->manufacturing_instructions)->toBe($originalInstructions)
        ->and($currentVersion->fresh()->manufacturing_instructions)->toBe($originalInstructions);
});

it('persists a pending procedure image before an immediate formula save', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeCarrierOilIngredient();
    $service = app(RecipeWorkbenchService::class);
    $draftVersion = $service->save(
        $user,
        $soapFamily,
        workbenchSoapDraftPayload($ingredient, name: 'Immediate Media Save'),
    );
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($draftVersion->recipe_id);
    $temporaryId = '018fa7f2-91aa-74a5-a665-18f8f3bf42d1';

    $this->actingAs($user);

    Livewire::test(RecipeWorkbench::class, ['recipe' => $recipe])
        ->call('beginEditing', (string) Str::uuid())
        ->set(
            'componentFileAttachments.data.manufacturing_instructions.'.$temporaryId,
            UploadedFile::fake()->image('procedure.jpg', 1200, 600),
        )
        ->set('data.manufacturing_instructions', recipeWorkbenchTipTapProcedure($temporaryId))
        ->call('save', workbenchSoapDraftPayload($ingredient, name: 'Immediate Media Save'))
        ->assertReturned(fn (array $response): bool => $response['ok'] === true);

    $recipe = $recipe->fresh();
    $currentVersion = $draftVersion->fresh();
    $storedPath = $recipe->richContentAttachmentPaths('manufacturing_instructions')->sole();

    expect($storedPath)->not->toBe($temporaryId)
        ->and(MediaStorage::isRecipePath($recipe, $storedPath))->toBeTrue()
        ->and(Storage::disk(MediaStorage::recipeDisk())->exists($storedPath))->toBeTrue()
        ->and($recipe->manufacturing_instructions)->toContain($storedPath)
        ->and($currentVersion->manufacturing_instructions)->toContain($storedPath)
        ->and($recipe->manufacturing_instructions)->not->toContain($temporaryId)
        ->and($currentVersion->manufacturing_instructions)->not->toContain($temporaryId);
})->skip('Direct rich-content uploads were replaced by reusable Media Library selections.');

it('persists a pending procedure image atomically for an unsaved formula action', function (
    string $action,
    string $expectedName,
    int $expectedVersionCount,
) {
    $user = User::factory()->create();
    ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeCarrierOilIngredient();
    $temporaryId = '018fa7f2-91aa-74a5-a665-18f8f3bf4301';

    $this->actingAs($user);

    Livewire::test(RecipeWorkbench::class, ['productFamilySlug' => 'soap'])
        ->set(
            'componentFileAttachments.data.manufacturing_instructions.'.$temporaryId,
            UploadedFile::fake()->image('first-procedure.jpg', 1200, 600),
        )
        ->set('data.manufacturing_instructions', recipeWorkbenchTipTapProcedure($temporaryId))
        ->call($action, workbenchSoapDraftPayload($ingredient, name: 'First Media Formula'))
        ->assertReturned(fn (array $response): bool => $response['ok'] === true);

    $recipe = Recipe::withoutGlobalScopes()->where('name', $expectedName)->sole();
    $versions = RecipeVersion::withoutGlobalScopes()->where('recipe_id', $recipe->id)->get();
    $storedPath = $recipe->richContentAttachmentPaths('manufacturing_instructions')->sole();

    expect(Recipe::withoutGlobalScopes()->count())->toBe(1)
        ->and($versions)->toHaveCount($expectedVersionCount)
        ->and($versions->pluck('manufacturing_instructions')->filter()->count())->toBe($expectedVersionCount)
        ->and($versions->pluck('manufacturing_instructions')->implode(' '))->toContain($storedPath)
        ->and($storedPath)->not->toBe($temporaryId)
        ->and(MediaStorage::isRecipePath($recipe, $storedPath))->toBeTrue()
        ->and(Storage::disk(MediaStorage::recipeDisk())->exists($storedPath))->toBeTrue()
        ->and($recipe->manufacturing_instructions)->not->toContain($temporaryId);
})->with([
    'first save' => ['save', 'First Media Formula', 1],
    'first publish' => ['publish', 'First Media Formula', 2],
    'unsaved duplicate' => ['duplicateFormula', 'Copy of First Media Formula', 1],
])->skip('Direct rich-content uploads were replaced by reusable Media Library selections.');

it('rolls back an unsaved formula action when the procedure exceeds eight images', function (string $action) {
    $user = User::factory()->create();
    ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeCarrierOilIngredient();
    $temporaryIds = collect(range(1, 9))
        ->map(fn (int $index): string => '018fa7f2-91aa-74a5-a665-'.str_pad((string) $index, 12, '0', STR_PAD_LEFT))
        ->all();

    $this->actingAs($user);

    Livewire::test(RecipeWorkbench::class, ['productFamilySlug' => 'soap'])
        ->set('data.manufacturing_instructions', recipeWorkbenchTipTapProcedure($temporaryIds))
        ->call($action, workbenchSoapDraftPayload($ingredient, name: 'Invalid First Formula'))
        ->assertReturned(fn (array $response): bool => $response['ok'] === false
            && str_contains($response['message'], 'up to 8 images'));

    expect(Recipe::withoutGlobalScopes()->count())->toBe(0)
        ->and(RecipeVersion::withoutGlobalScopes()->count())->toBe(0)
        ->and(Storage::disk(MediaStorage::recipeDisk())->allFiles('recipes'))->toBe([]);
})->with([
    'first save' => ['save'],
    'first publish' => ['publish'],
    'unsaved duplicate' => ['duplicateFormula'],
])->skip('Direct rich-content uploads were replaced by reusable Media Library selections.');

it('rolls back an unsaved formula action containing a cross-recipe procedure image', function (string $action) {
    $user = User::factory()->create();
    ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeCarrierOilIngredient();
    $otherRecipe = Recipe::factory()->create(['owner_id' => $user->id]);
    $otherPath = 'recipes/'.$otherRecipe->public_id.'/rich-content/private.webp';
    $temporaryId = '018fa7f2-91aa-74a5-a665-18f8f3bf4302';
    Storage::disk(MediaStorage::recipeDisk())->put($otherPath, 'other-recipe-image');

    $this->actingAs($user);

    $component = Livewire::test(RecipeWorkbench::class, ['productFamilySlug' => 'soap'])
        ->set(
            'componentFileAttachments.data.manufacturing_instructions.'.$temporaryId,
            UploadedFile::fake()->image('rolled-back-procedure.jpg', 1200, 600),
        )
        ->set('data.manufacturing_instructions', recipeWorkbenchTipTapProcedure([$temporaryId, $otherPath]))
        ->call($action, workbenchSoapDraftPayload($ingredient, name: 'Cross Reference Formula'))
        ->assertReturned(fn (array $response): bool => $response['ok'] === false);

    $manufacturingInstructions = $component->instance()->form->getComponent('manufacturing_instructions');

    expect(Recipe::withoutGlobalScopes()->count())->toBe(1)
        ->and(RecipeVersion::withoutGlobalScopes()->count())->toBe(0)
        ->and(Storage::disk(MediaStorage::recipeDisk())->allFiles('recipes'))->toBe([$otherPath])
        ->and($component->instance()->form->getRecord())->not->toBeInstanceOf(Recipe::class)
        ->and(collect($manufacturingInstructions->getToolbarButtons())->flatten()->all())
        ->not->toContain('attachFiles');
})->with([
    'first save' => ['save'],
    'first publish' => ['publish'],
    'unsaved duplicate' => ['duplicateFormula'],
])->skip('Direct rich-content uploads were replaced by reusable Media Library selections.');

it('persists a pending procedure image before an immediate formula publish', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeCarrierOilIngredient();
    $service = app(RecipeWorkbenchService::class);
    $draftVersion = $service->save(
        $user,
        $soapFamily,
        workbenchSoapDraftPayload($ingredient, name: 'Immediate Media Publish'),
    );
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($draftVersion->recipe_id);
    $temporaryId = '018fa7f2-91aa-74a5-a665-18f8f3bf42d2';

    $this->actingAs($user);

    Livewire::test(RecipeWorkbench::class, ['recipe' => $recipe])
        ->call('beginEditing', (string) Str::uuid())
        ->set(
            'componentFileAttachments.data.manufacturing_instructions.'.$temporaryId,
            UploadedFile::fake()->image('published-procedure.jpg', 1200, 600),
        )
        ->set('data.manufacturing_instructions', recipeWorkbenchTipTapProcedure($temporaryId))
        ->call('publish', workbenchSoapDraftPayload($ingredient, name: 'Immediate Media Publish'))
        ->assertReturned(fn (array $response): bool => $response['ok'] === true);

    $recipe = $recipe->fresh();
    $versions = RecipeVersion::withoutGlobalScopes()
        ->where('recipe_id', $recipe->id)
        ->orderBy('version_number')
        ->get();
    $storedPath = $recipe->richContentAttachmentPaths('manufacturing_instructions')->sole();

    expect($versions)->toHaveCount(2)
        ->and($storedPath)->not->toBe($temporaryId)
        ->and(MediaStorage::isRecipePath($recipe, $storedPath))->toBeTrue()
        ->and(Storage::disk(MediaStorage::recipeDisk())->exists($storedPath))->toBeTrue()
        ->and($versions->first()->manufacturing_instructions)->toContain($storedPath)
        ->and($versions->last()->manufacturing_instructions)->toContain($storedPath)
        ->and($versions->pluck('manufacturing_instructions')->implode(' '))->not->toContain($temporaryId);
})->skip('Direct rich-content uploads were replaced by reusable Media Library selections.');

it('clears inline SOP media before an immediate formula publish snapshots both versions', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeCarrierOilIngredient();
    $service = app(RecipeWorkbenchService::class);
    $currentVersion = $service->save(
        $user,
        $soapFamily,
        workbenchSoapDraftPayload($ingredient, name: 'Inline SOP Publish'),
    );
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($currentVersion->recipe_id);
    $workspace = $user->company();
    $removedAsset = MediaAsset::factory()->ready()->create(['workspace_id' => $workspace->id]);
    $instructions = recipeWorkbenchInlineMediaHtml($removedAsset);
    $recipe->update(['manufacturing_instructions' => $instructions]);
    $currentVersion->update(['manufacturing_instructions' => $instructions]);
    $usages = app(MediaAssetUsageService::class);
    $usages->syncSingle($user, $recipe, MediaAssetUsageRole::RecipeSop, $removedAsset->id);
    $usages->syncSingle($user, $currentVersion, MediaAssetUsageRole::RecipeSop, $removedAsset->id);

    $this->actingAs($user);

    Livewire::test(RecipeWorkbench::class, ['recipe' => $recipe])
        ->call('beginEditing', (string) Str::uuid())
        ->set('data.manufacturing_instructions', '<p>Procedure image removed.</p>')
        ->call('publish', workbenchSoapDraftPayload($ingredient, name: 'Inline SOP Publish'))
        ->assertReturned(fn (array $response): bool => $response['ok'] === true);

    $versions = RecipeVersion::withoutGlobalScopes()
        ->where('recipe_id', $recipe->id)
        ->orderBy('version_number')
        ->get();

    expect($versions)->toHaveCount(2)
        ->and($usages->idsFor($recipe, MediaAssetUsageRole::RecipeSop))->toBe([])
        ->and($usages->idsFor($versions->first(), MediaAssetUsageRole::RecipeSop))->toBe([])
        ->and($usages->idsFor($versions->last(), MediaAssetUsageRole::RecipeSop))->toBe([])
        ->and(MediaAsset::query()->whereKey($removedAsset->id)->exists())->toBeTrue();
});

it('cleans first-action media when the outer quota transaction fails', function (string $action) {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create(['owner_user_id' => $user->id]);
    ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeCarrierOilIngredient();
    $events = [];
    $entitlementService = mock(EntitlementService::class);

    $entitlementService->shouldReceive('withinCompanyQuotaLock')
        ->once()
        ->andReturnUsing(function (User $lockedUser, Closure $callback, int $attempts) use (&$events, $workspace): mixed {
            expect($attempts)->toBe(1);

            return DB::transaction(function () use ($callback, &$events, $workspace): never {
                $events[] = 'quota-started';
                $callback($workspace);
                $events[] = 'formula-saved';

                throw new RuntimeException('Outer quota transaction failed.');
            });
        });
    $entitlementService->shouldReceive('assertCanCreateRecipeInWorkspace')->once();
    $entitlementService->shouldReceive('savedFormulaHistoryLimitFor')
        ->zeroOrMoreTimes()
        ->andReturn(0);

    $this->actingAs($user);
    $temporaryId = '018fa7f2-91aa-74a5-a665-18f8f3bf42d6';
    $component = Livewire::test(RecipeWorkbench::class, ['productFamilySlug' => 'soap'])
        ->set(
            'componentFileAttachments.data.manufacturing_instructions.'.$temporaryId,
            UploadedFile::fake()->image('outer-rollback.jpg', 1200, 600),
        )
        ->set('data.manufacturing_instructions', recipeWorkbenchTipTapProcedure($temporaryId));

    expect(fn () => $component->call(
        $action,
        workbenchSoapDraftPayload($ingredient, name: 'Rolled Back Formula'),
    ))->toThrow(RuntimeException::class, 'Outer quota transaction failed.')
        ->and(Recipe::withoutGlobalScopes()->where('name', 'Rolled Back Formula')->exists())->toBeFalse()
        ->and($events)->toBe(['quota-started', 'formula-saved'])
        ->and(Storage::disk(MediaStorage::recipeDisk())->allFiles('recipes'))->toBe([]);
})->with([
    'first save' => ['save'],
    'first publish' => ['publish'],
])->skip('Direct rich-content uploads were replaced by reusable Media Library selections.');

it('copies a pending procedure image into the destination namespace on immediate duplication', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeCarrierOilIngredient();
    $service = app(RecipeWorkbenchService::class);
    $sourceVersion = $service->save(
        $user,
        $soapFamily,
        workbenchSoapDraftPayload($ingredient, name: 'Immediate Media Duplicate'),
    );
    $sourceRecipe = Recipe::withoutGlobalScopes()->findOrFail($sourceVersion->recipe_id);
    $temporaryId = '018fa7f2-91aa-74a5-a665-18f8f3bf42d3';

    $this->actingAs($user);

    Livewire::test(RecipeWorkbench::class, ['recipe' => $sourceRecipe])
        ->call('beginEditing', (string) Str::uuid())
        ->set(
            'componentFileAttachments.data.manufacturing_instructions.'.$temporaryId,
            UploadedFile::fake()->image('duplicated-procedure.jpg', 1200, 600),
        )
        ->set('data.manufacturing_instructions', recipeWorkbenchTipTapProcedure($temporaryId))
        ->call('duplicateFormula', workbenchSoapDraftPayload($ingredient, name: 'Immediate Media Duplicate'))
        ->assertReturned(fn (array $response): bool => $response['ok'] === true);

    $destinationRecipe = Recipe::withoutGlobalScopes()
        ->where('name', 'Copy of Immediate Media Duplicate')
        ->firstOrFail();
    $destinationVersion = RecipeVersion::withoutGlobalScopes()
        ->where('recipe_id', $destinationRecipe->id)
        ->where('is_current', true)
        ->firstOrFail();
    $destinationPath = $destinationRecipe
        ->richContentAttachmentPaths('manufacturing_instructions')
        ->sole();

    expect($destinationPath)->not->toBe($temporaryId)
        ->and(MediaStorage::isRecipePath($destinationRecipe, $destinationPath))->toBeTrue()
        ->and(MediaStorage::isRecipePath($sourceRecipe, $destinationPath))->toBeFalse()
        ->and(Storage::disk(MediaStorage::recipeDisk())->exists($destinationPath))->toBeTrue()
        ->and($destinationRecipe->manufacturing_instructions)->toContain($destinationPath)
        ->and($destinationVersion->manufacturing_instructions)->toContain($destinationPath)
        ->and($destinationRecipe->manufacturing_instructions)->not->toContain($temporaryId)
        ->and(Storage::disk(MediaStorage::recipeDisk())->allFiles('recipes/'.$sourceRecipe->public_id))
        ->toBe([]);
})->skip('Direct rich-content uploads were replaced by reusable Media Library selections.');

it('copies saved and pending procedure images together without source orphans', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeCarrierOilIngredient();
    $service = app(RecipeWorkbenchService::class);
    $sourceVersion = $service->save(
        $user,
        $soapFamily,
        workbenchSoapDraftPayload($ingredient, name: 'Mixed Media Duplicate'),
    );
    $sourceRecipe = Recipe::withoutGlobalScopes()->findOrFail($sourceVersion->recipe_id);
    $sourcePath = MediaStorage::recipeDirectory($sourceRecipe, 'rich-content').'/saved.webp';
    $temporaryId = '018fa7f2-91aa-74a5-a665-18f8f3bf42d5';
    Storage::disk(MediaStorage::recipeDisk())->put($sourcePath, 'saved-image');
    app(RecipeContentUpdater::class)->update($sourceRecipe, [
        'description' => null,
        'manufacturing_instructions' => '<p><img data-id="'.$sourcePath.'"></p>',
        'featured_image_path' => null,
        'featured_image_original_name' => null,
    ]);

    $this->actingAs($user);

    Livewire::test(RecipeWorkbench::class, ['recipe' => $sourceRecipe->fresh()])
        ->call('beginEditing', (string) Str::uuid())
        ->set(
            'componentFileAttachments.data.manufacturing_instructions.'.$temporaryId,
            UploadedFile::fake()->image('pending.jpg', 1200, 600),
        )
        ->set('data.manufacturing_instructions', recipeWorkbenchTipTapProcedure([$sourcePath, $temporaryId]))
        ->call('duplicateFormula', workbenchSoapDraftPayload($ingredient, name: 'Mixed Media Duplicate'))
        ->assertReturned(fn (array $response): bool => $response['ok'] === true);

    $destinationRecipe = Recipe::withoutGlobalScopes()
        ->where('name', 'Copy of Mixed Media Duplicate')
        ->firstOrFail();
    $destinationPaths = $destinationRecipe->richContentAttachmentPaths('manufacturing_instructions');

    expect($destinationPaths)->toHaveCount(2)
        ->and($destinationPaths->every(
            fn (string $path): bool => MediaStorage::isRecipePath($destinationRecipe, $path)
                && Storage::disk(MediaStorage::recipeDisk())->exists($path),
        ))->toBeTrue()
        ->and(Storage::disk(MediaStorage::recipeDisk())->allFiles('recipes/'.$sourceRecipe->public_id))
        ->toBe([$sourcePath]);
})->skip('Direct rich-content uploads were replaced by reusable Media Library selections.');

it('cleans pending source media when an existing formula duplicate is rejected', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeCarrierOilIngredient();
    $service = app(RecipeWorkbenchService::class);
    $sourceVersion = $service->save(
        $user,
        $soapFamily,
        workbenchSoapDraftPayload($ingredient, name: 'Rejected Media Duplicate'),
    );
    $sourceRecipe = Recipe::withoutGlobalScopes()->findOrFail($sourceVersion->recipe_id);
    $otherRecipe = Recipe::factory()->create(['owner_id' => $user->id]);
    $otherPath = MediaStorage::recipeDirectory($otherRecipe, 'rich-content').'/private.webp';
    $temporaryId = '018fa7f2-91aa-74a5-a665-18f8f3bf42d4';
    Storage::disk(MediaStorage::recipeDisk())->put($otherPath, 'other-recipe-image');

    $this->actingAs($user);

    Livewire::test(RecipeWorkbench::class, ['recipe' => $sourceRecipe])
        ->call('beginEditing', (string) Str::uuid())
        ->set(
            'componentFileAttachments.data.manufacturing_instructions.'.$temporaryId,
            UploadedFile::fake()->image('rejected-duplicate.jpg', 1200, 600),
        )
        ->set('data.manufacturing_instructions', recipeWorkbenchTipTapProcedure([$temporaryId, $otherPath]))
        ->call('duplicateFormula', workbenchSoapDraftPayload($ingredient, name: 'Rejected Media Duplicate'))
        ->assertReturned(fn (array $response): bool => $response['ok'] === false);

    expect(Recipe::withoutGlobalScopes()->where('name', 'Copy of Rejected Media Duplicate')->exists())->toBeFalse()
        ->and(Storage::disk(MediaStorage::recipeDisk())->allFiles('recipes/'.$sourceRecipe->public_id))
        ->toBe([])
        ->and(Storage::disk(MediaStorage::recipeDisk())->allFiles('recipes'))
        ->toBe([$otherPath]);
})->skip('Direct rich-content uploads were replaced by reusable Media Library selections.');

it('rejects more than eight pending procedure images during a formula action', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeCarrierOilIngredient();
    $service = app(RecipeWorkbenchService::class);
    $draftVersion = $service->save($user, $soapFamily, workbenchSoapDraftPayload($ingredient));
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($draftVersion->recipe_id);
    $temporaryIds = collect(range(1, 9))
        ->map(fn (int $index): string => '018fa7f2-91aa-74a5-a665-'.str_pad((string) $index, 12, '0', STR_PAD_LEFT))
        ->all();

    $this->actingAs($user);

    Livewire::test(RecipeWorkbench::class, ['recipe' => $recipe])
        ->call('beginEditing', (string) Str::uuid())
        ->set('data.manufacturing_instructions', recipeWorkbenchTipTapProcedure($temporaryIds))
        ->call('save', workbenchSoapDraftPayload($ingredient))
        ->assertReturned(fn (array $response): bool => $response['ok'] === false
            && str_contains($response['message'], 'up to 8 images'));

    expect($recipe->fresh()->manufacturing_instructions)->toBeNull()
        ->and($draftVersion->fresh()->manufacturing_instructions)->toBeNull();
})->skip('Direct rich-content uploads were replaced by reusable Media Library selections.');

it('rejects a procedure image from another recipe during a formula action', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeCarrierOilIngredient();
    $service = app(RecipeWorkbenchService::class);
    $draftVersion = $service->save($user, $soapFamily, workbenchSoapDraftPayload($ingredient));
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($draftVersion->recipe_id);
    $otherRecipe = Recipe::factory()->create(['owner_id' => $user->id]);
    $otherPath = 'recipes/'.$otherRecipe->public_id.'/rich-content/private.webp';
    Storage::disk(MediaStorage::recipeDisk())->put($otherPath, 'other-recipe-image');

    $this->actingAs($user);

    Livewire::test(RecipeWorkbench::class, ['recipe' => $recipe])
        ->call('beginEditing', (string) Str::uuid())
        ->set('data.manufacturing_instructions', recipeWorkbenchTipTapProcedure($otherPath))
        ->call('save', workbenchSoapDraftPayload($ingredient))
        ->assertReturned(fn (array $response): bool => $response['ok'] === false);

    expect($recipe->fresh()->manufacturing_instructions)->toBeNull()
        ->and($draftVersion->fresh()->manufacturing_instructions)->toBeNull()
        ->and(Storage::disk(MediaStorage::recipeDisk())->exists($otherPath))->toBeTrue();
})->skip('Direct rich-content uploads were replaced by reusable Media Library selections.');

it('copies component-duplicated instruction attachments into the destination recipe namespace', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeCarrierOilIngredient();
    $service = app(RecipeWorkbenchService::class);
    $sourceVersion = $service->save(
        $user,
        $soapFamily,
        workbenchSoapDraftPayload($ingredient, name: 'Media Source'),
    );
    $sourceRecipe = Recipe::withoutGlobalScopes()->findOrFail($sourceVersion->recipe_id);
    $sourceAttachment = 'recipes/'.$sourceRecipe->public_id.'/rich-content/procedure.webp';
    $sourceInstructions = '<p><img data-id="'.$sourceAttachment.'" src="/storage/'.$sourceAttachment.'"></p>';

    Storage::disk(MediaStorage::recipeDisk())->put($sourceAttachment, 'procedure-image');
    app(RecipeContentUpdater::class)->update($sourceRecipe, [
        'description' => null,
        'manufacturing_instructions' => $sourceInstructions,
        'featured_image_path' => null,
        'featured_image_original_name' => null,
    ]);

    $this->actingAs($user);

    $component = app(RecipeWorkbench::class);
    $component->mount($sourceRecipe->fresh());
    $result = $component->duplicateFormula(
        workbenchSoapDraftPayload($ingredient, name: 'Media Source'),
        $service,
    );

    $destinationRecipe = Recipe::withoutGlobalScopes()
        ->where('name', 'Copy of Media Source')
        ->firstOrFail();
    $destinationVersion = RecipeVersion::withoutGlobalScopes()
        ->where('recipe_id', $destinationRecipe->id)
        ->where('is_current', true)
        ->firstOrFail();

    expect($result['ok'])->toBeTrue()
        ->and($destinationRecipe->manufacturing_instructions)->not->toBeNull()
        ->and($destinationVersion->manufacturing_instructions)->toBe($destinationRecipe->manufacturing_instructions);

    $destinationAttachment = $destinationRecipe
        ->richContentAttachmentPaths('manufacturing_instructions')
        ->sole();
    $remountedComponent = app(RecipeWorkbench::class);
    $remountedComponent->mount($destinationRecipe);

    expect($destinationAttachment)->not->toBe($sourceAttachment)
        ->and(MediaStorage::isRecipePath($destinationRecipe, $destinationAttachment))->toBeTrue()
        ->and(Storage::disk(MediaStorage::recipeDisk())->exists($destinationAttachment))->toBeTrue()
        ->and(Storage::disk(MediaStorage::recipeDisk())->get($destinationAttachment))->toBe('procedure-image')
        ->and($remountedComponent->data['manufacturing_instructions'])->toBeArray()
        ->and(json_encode(
            $remountedComponent->data['manufacturing_instructions'],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        ))
        ->toContain($destinationAttachment);
})->skip('Inline recipe images were replaced by reusable Media Library selections.');

it('returns backend soap calculation preview data for the workbench', function () {
    ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);

    $ingredient = makeCarrierOilIngredient();

    IngredientSapProfile::factory()->create([
        'ingredient_id' => $ingredient->id,
        'koh_sap_value' => 0.188,
    ]);

    $oleic = FattyAcid::factory()->create([
        'key' => 'oleic',
        'name' => 'Oleic',
    ]);
    $palmitic = FattyAcid::factory()->create([
        'key' => 'palmitic',
        'name' => 'Palmitic',
    ]);

    IngredientFattyAcid::factory()->create([
        'ingredient_id' => $ingredient->id,
        'fatty_acid_id' => $oleic->id,
        'percentage' => 71,
    ]);
    IngredientFattyAcid::factory()->create([
        'ingredient_id' => $ingredient->id,
        'fatty_acid_id' => $palmitic->id,
        'percentage' => 13,
    ]);

    $component = app(RecipeWorkbench::class);
    $component->mount();

    $payload = workbenchSoapDraftPayload($ingredient, oilWeight: 1000);
    $payload['lye_type'] = 'koh';

    $result = $component->previewCalculation($payload, app(RecipeWorkbenchService::class));

    expect($result['ok'])->toBeTrue()
        ->and($result['calculation'])->not->toBeNull()
        ->and($result['calculation']['properties']['fatty_acid_profile']['oleic'])->toBe(71.0)
        ->and($result['calculation']['properties']['quality_model_version'])->toBe('2026-09-13')
        ->and($result['calculation']['properties']['qualities'])->toHaveKeys(['unmolding_firmness', 'shrinkage_risk'])
        ->and($result['calculation']['properties']['quality_applicability']['shrinkage_risk']['applies'])->toBeFalse()
        ->and($result['calculation']['properties']['quality_applicability']['bubble_volume']['display'])->toBe('tendency')
        ->and($result['calculation']['properties']['warnings'])->toContain('high_koh_context_process_dependent');
});

it('reuses one preview bundle when calculation and labeling refresh together', function () {
    $draft = ['name' => 'Shared preview draft'];
    $calculation = ['lye' => ['total' => 142.0]];
    $labeling = ['inci' => ['OLEA EUROPAEA FRUIT OIL']];
    $restrictions = ['warnings' => []];

    $service = mock(RecipeWorkbenchService::class);
    $service->shouldReceive('previewSoapCalculation')
        ->once()
        ->with($draft, null)
        ->andReturn($calculation);
    $service->shouldReceive('previewInci')
        ->once()
        ->with($draft, $calculation)
        ->andReturn($labeling);
    $service->shouldReceive('previewRestrictions')
        ->once()
        ->with($draft, $calculation)
        ->andReturn($restrictions);

    $component = app(RecipeWorkbench::class);

    $calculationResponse = $component->previewCalculation($draft, $service);
    $labelingResponse = $component->previewLabeling($draft, $service);

    expect($calculationResponse)->toMatchArray([
        'ok' => true,
        'calculation' => $calculation,
        'labeling' => $labeling,
        'restrictions' => $restrictions,
    ])->and($labelingResponse)->toMatchArray([
        'ok' => true,
        'labeling' => $labeling,
        'restrictions' => $restrictions,
    ]);
});

it('returns a visible validation response for NaOH superfat previews below the floor', function () {
    ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);

    $ingredient = makeCarrierOilIngredient();

    IngredientSapProfile::factory()->create([
        'ingredient_id' => $ingredient->id,
        'koh_sap_value' => 0.188,
    ]);

    $component = app(RecipeWorkbench::class);
    $component->mount();

    $payload = workbenchSoapDraftPayload($ingredient, oilWeight: 1000);
    $payload['lye_type'] = 'naoh';
    $payload['superfat'] = -12;

    $calculationResult = $component->previewCalculation($payload, app(RecipeWorkbenchService::class));
    $labelingResult = $component->previewLabeling($payload, app(RecipeWorkbenchService::class));

    expect($calculationResult['ok'])->toBeFalse()
        ->and($calculationResult['message'])->toBe('Bar soap superfat cannot be below -10%.')
        ->and($calculationResult['calculation'])->toBeNull()
        ->and($calculationResult['labeling'])->toBeNull()
        ->and($labelingResult['ok'])->toBeFalse()
        ->and($labelingResult['message'])->toBe('Bar soap superfat cannot be below -10%.')
        ->and($labelingResult['labeling'])->toBeNull();
});

it('previews effective superfat from saponifiable oils added after the reaction', function () {
    ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);

    $oil = makeCarrierOilIngredient();
    $addedOil = makeCarrierOilIngredient();
    $untrustedAddition = Ingredient::factory()->create([
        'category' => IngredientCategory::Lipids,
        'is_soap_saponification_trusted' => false,
        'is_active' => true,
    ]);

    foreach ([$oil, $addedOil, $untrustedAddition] as $ingredient) {
        IngredientSapProfile::factory()->create([
            'ingredient_id' => $ingredient->id,
            'koh_sap_value' => 0.188,
        ]);
    }

    $component = app(RecipeWorkbench::class);
    $component->mount();

    $payload = workbenchSoapDraftPayload($oil, oilWeight: 1000);
    $payload['superfat'] = -5;
    $payload['phase_items']['additives'] = [
        ['ingredient_id' => $addedOil->id, 'percentage' => 10, 'weight' => 100, 'note' => null],
        ['ingredient_id' => $untrustedAddition->id, 'percentage' => 10, 'weight' => 100, 'note' => null],
    ];

    $result = $component->previewCalculation($payload, app(RecipeWorkbenchService::class));

    expect($result['ok'])->toBeTrue()
        ->and($result['calculation']['lye']['superfat_percentage'])->toBe(-5.0)
        ->and($result['calculation']['lye']['post_reaction_oils_weight'])->toBe(100.0)
        ->and($result['calculation']['lye']['effective_superfat_percentage'])->toBe(4.5455)
        ->and($result['calculation']['lye']['superfat_status'])->toBe('normal');
});

it('keeps the saponified ingredient list in mass balance with negative superfat', function () {
    ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);

    $oil = makeCarrierOilIngredient();
    $oil->update(['soap_inci_naoh_name' => 'SODIUM OLIVATE']);

    IngredientSapProfile::factory()->create([
        'ingredient_id' => $oil->id,
        'koh_sap_value' => 0.188,
    ]);

    $component = app(RecipeWorkbench::class);
    $component->mount();

    $payload = workbenchSoapDraftPayload($oil, oilWeight: 1000);
    $payload['regulatory_regime'] = 'none';
    $payload['superfat'] = -5;

    $result = $component->previewCalculation($payload, app(RecipeWorkbenchService::class));
    $variant = collect($result['labeling']['list_variants'])->firstWhere('key', 'saponified_with_superfat');
    $rows = collect($variant['ingredient_rows'])->keyBy('label');

    expect($result['ok'])->toBeTrue()
        ->and($rows)->toHaveKey('SODIUM HYDROXIDE')
        ->and($rows['SODIUM HYDROXIDE']['weight'])->toBe($result['calculation']['lye']['excess']['naoh_weight'])
        ->and(round($rows->sum('weight'), 2))->toBe(round($result['labeling']['basis']['formula_weight'], 2));
});

it('saponifies part of the oils added after the reaction instead of listing free lye', function (float $superfat, float $fraction) {
    ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);

    $oil = makeCarrierOilIngredient();
    $oil->update(['soap_inci_naoh_name' => 'SODIUM OLIVATE']);
    $shea = makeCarrierOilIngredient();
    $shea->update([
        'display_name' => 'Shea Butter',
        'inci_name' => 'BUTYROSPERMUM PARKII BUTTER',
        'soap_inci_naoh_name' => 'SODIUM SHEABUTTERATE',
    ]);

    foreach ([$oil, $shea] as $ingredient) {
        IngredientSapProfile::factory()->create([
            'ingredient_id' => $ingredient->id,
            'koh_sap_value' => 0.188,
        ]);
    }

    $component = app(RecipeWorkbench::class);
    $component->mount();

    $payload = workbenchSoapDraftPayload($oil, oilWeight: 1000);
    $payload['regulatory_regime'] = 'none';
    $payload['superfat'] = $superfat;
    $payload['phase_items']['additives'] = [
        ['ingredient_id' => $shea->id, 'percentage' => 10, 'weight' => 100, 'note' => null],
    ];

    $result = $component->previewCalculation($payload, app(RecipeWorkbenchService::class));
    $variant = collect($result['labeling']['list_variants'])->firstWhere('key', 'saponified_with_superfat');
    $rows = collect($variant['ingredient_rows'])->keyBy('label');
    $plainList = $result['labeling']['plain_language_list']['final_label_text'];

    expect($result['ok'])->toBeTrue()
        ->and($result['calculation']['lye']['post_reaction_saponified_fraction'])->toBe($fraction)
        ->and($result['calculation']['lye']['excess'])->toBe(['naoh_weight' => 0.0, 'koh_weight' => 0.0])
        ->and($rows)->not->toHaveKey('SODIUM HYDROXIDE')
        ->and($rows['SODIUM SHEABUTTERATE']['kind'])->toBe('saponified_oil')
        ->and($rows['SODIUM SHEABUTTERATE']['weight'])->toBeGreaterThan(100 * $fraction)
        ->and($rows['BUTYROSPERMUM PARKII BUTTER']['weight'])->toEqualWithDelta(100 * (1 - $fraction), 0.001)
        ->and($rows['BUTYROSPERMUM PARKII BUTTER']['kind'])->toBe('theoretical_superfat')
        ->and($rows)->not->toHaveKey('OLEA EUROPAEA FRUIT OIL')
        ->and(round($rows->sum('weight'), 2))->toBe(round($result['labeling']['basis']['formula_weight'], 2))
        ->and($plainList)->toStartWith('Saponified Oils of (Olive)')
        ->and($plainList)->toContain('Shea Butter')
        ->and($plainList)->not->toContain('Sodium hydroxide');
})->with([
    'negative superfat' => [-5.0, 0.5],
]);

it('keeps oils added after the reaction as added when the superfat is positive', function () {
    ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);

    $oil = makeCarrierOilIngredient();
    $oil->update(['soap_inci_naoh_name' => 'SODIUM OLIVATE']);
    $shea = makeCarrierOilIngredient();
    $shea->update([
        'display_name' => 'Shea Butter',
        'inci_name' => 'BUTYROSPERMUM PARKII BUTTER',
        'soap_inci_naoh_name' => 'SODIUM SHEABUTTERATE',
    ]);

    foreach ([$oil, $shea] as $ingredient) {
        IngredientSapProfile::factory()->create([
            'ingredient_id' => $ingredient->id,
            'koh_sap_value' => 0.188,
        ]);
    }

    $component = app(RecipeWorkbench::class);
    $component->mount();

    $payload = workbenchSoapDraftPayload($oil, oilWeight: 1000);
    $payload['regulatory_regime'] = 'none';
    $payload['superfat'] = 5;
    $payload['phase_items']['additives'] = [
        ['ingredient_id' => $shea->id, 'percentage' => 10, 'weight' => 100, 'note' => null],
    ];

    $result = $component->previewCalculation($payload, app(RecipeWorkbenchService::class));
    $variant = collect($result['labeling']['list_variants'])->firstWhere('key', 'saponified_with_superfat');
    $rows = collect($variant['ingredient_rows'])->keyBy('label');

    expect($result['ok'])->toBeTrue()
        ->and($result['calculation']['lye']['post_reaction_saponified_fraction'])->toBe(0.0)
        ->and($result['calculation']['lye']['effective_superfat_percentage'])->toBe(13.6364)
        ->and($rows)->not->toHaveKey('SODIUM SHEABUTTERATE')
        ->and($rows['BUTYROSPERMUM PARKII BUTTER']['weight'])->toEqualWithDelta(100.0, 0.001)
        ->and($rows['OLEA EUROPAEA FRUIT OIL']['weight'])->toEqualWithDelta(50.0, 0.001)
        ->and(round($rows->sum('weight'), 2))->toBe(round($result['labeling']['basis']['formula_weight'], 2));
});

it('counts saponifiable oils inside compound additions for both the lye and the labels', function () {
    ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);

    $oil = makeCarrierOilIngredient();
    $oil->update(['soap_inci_naoh_name' => 'SODIUM OLIVATE']);
    $shea = makeCarrierOilIngredient();
    $shea->update([
        'display_name' => 'Shea Butter',
        'inci_name' => 'BUTYROSPERMUM PARKII BUTTER',
        'soap_inci_naoh_name' => 'SODIUM SHEABUTTERATE',
    ]);
    $clay = Ingredient::factory()->create([
        'category' => IngredientCategory::Lipids,
        'display_name' => 'Kaolin',
        'inci_name' => 'KAOLIN',
        'is_soap_saponification_trusted' => false,
        'is_active' => true,
    ]);
    $blend = Ingredient::factory()->create([
        'category' => IngredientCategory::Lipids,
        'display_name' => 'Shea Clay Blend',
        'inci_name' => 'SHEA CLAY BLEND',
        'is_soap_saponification_trusted' => false,
        'is_active' => true,
    ]);
    $blend->components()->create(['component_ingredient_id' => $shea->id, 'percentage_in_parent' => '50', 'sort_order' => 1]);
    $blend->components()->create(['component_ingredient_id' => $clay->id, 'percentage_in_parent' => '50', 'sort_order' => 2]);

    foreach ([$oil, $shea] as $ingredient) {
        IngredientSapProfile::factory()->create([
            'ingredient_id' => $ingredient->id,
            'koh_sap_value' => 0.188,
        ]);
    }

    $component = app(RecipeWorkbench::class);
    $component->mount();

    $payload = workbenchSoapDraftPayload($oil, oilWeight: 1000);
    $payload['regulatory_regime'] = 'none';
    $payload['superfat'] = -5;
    $payload['phase_items']['additives'] = [
        ['ingredient_id' => $blend->id, 'percentage' => 8, 'weight' => 80, 'note' => null],
    ];

    $result = $component->previewCalculation($payload, app(RecipeWorkbenchService::class));
    $variant = collect($result['labeling']['list_variants'])->firstWhere('key', 'saponified_with_superfat');
    $rows = collect($variant['ingredient_rows'])->keyBy('label');

    expect($result['ok'])->toBeTrue()
        ->and($result['calculation']['lye']['post_reaction_oils_weight'])->toBe(40.0)
        ->and($result['calculation']['lye']['excess']['naoh_weight'])->toEqualWithDelta((50 - 40) * 0.188 * 0.713, 0.0002)
        ->and($result['calculation']['lye']['post_reaction_saponified_fraction'])->toBe(1.0)
        ->and($rows['SODIUM SHEABUTTERATE']['weight'])->toBeGreaterThan(40)
        ->and($rows)->not->toHaveKey('BUTYROSPERMUM PARKII BUTTER')
        ->and($rows['KAOLIN']['weight'])->toBe(40.0)
        ->and($rows['SODIUM HYDROXIDE']['weight'])->toBe($result['calculation']['lye']['excess']['naoh_weight'])
        ->and(round($rows->sum('weight'), 2))->toBe(round($result['labeling']['basis']['formula_weight'], 2));
});

it('names oils in the additions that are not counted for lack of saponification data', function () {
    ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);

    $oil = makeCarrierOilIngredient();
    $bacuri = Ingredient::factory()->create([
        'category' => IngredientCategory::Lipids,
        'display_name' => 'Bacuri Butter',
        'is_soap_saponification_trusted' => false,
        'is_active' => true,
    ]);
    $clay = Ingredient::factory()->create([
        'category' => IngredientCategory::MineralsSaltsPowders,
        'display_name' => 'Kaolin',
        'is_active' => true,
    ]);

    IngredientSapProfile::factory()->create([
        'ingredient_id' => $oil->id,
        'koh_sap_value' => 0.188,
    ]);

    $component = app(RecipeWorkbench::class);
    $component->mount();

    $payload = workbenchSoapDraftPayload($oil, oilWeight: 1000);
    $payload['phase_items']['additives'] = [
        ['ingredient_id' => $bacuri->id, 'percentage' => 5, 'weight' => 50, 'note' => null],
        ['ingredient_id' => $clay->id, 'percentage' => 1, 'weight' => 10, 'note' => null],
    ];

    $result = $component->previewCalculation($payload, app(RecipeWorkbenchService::class));

    expect($result['ok'])->toBeTrue()
        ->and($result['calculation']['lye']['uncounted_post_reaction_oils'])->toBe(['Bacuri Butter'])
        ->and($result['calculation']['lye']['post_reaction_oils_weight'])->toBe(0.0);
});

it('keeps the saponified share of an added oil without any INCI name in the list', function () {
    ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);

    $oil = makeCarrierOilIngredient();
    $oil->update(['soap_inci_naoh_name' => 'SODIUM OLIVATE']);
    $bacuri = makeCarrierOilIngredient();
    $bacuri->update([
        'display_name' => 'Bacuri Butter',
        'inci_name' => null,
        'soap_inci_naoh_name' => null,
    ]);

    foreach ([$oil, $bacuri] as $ingredient) {
        IngredientSapProfile::factory()->create([
            'ingredient_id' => $ingredient->id,
            'koh_sap_value' => 0.19,
        ]);
    }

    $component = app(RecipeWorkbench::class);
    $component->mount();

    $payload = workbenchSoapDraftPayload($oil, oilWeight: 1000);
    $payload['regulatory_regime'] = 'none';
    $payload['superfat'] = 0;
    $payload['phase_items']['additives'] = [
        ['ingredient_id' => $bacuri->id, 'percentage' => 6, 'weight' => 60, 'note' => null],
    ];

    $result = $component->previewCalculation($payload, app(RecipeWorkbenchService::class));
    $variant = collect($result['labeling']['list_variants'])->firstWhere('key', 'saponified_with_superfat');
    $rows = collect($variant['ingredient_rows']);

    expect($result['ok'])->toBeTrue()
        ->and($rows->where('label', 'BACURI BUTTER')->sum('weight'))->toBeGreaterThan(50)
        ->and(round($rows->sum('weight'), 2))->toBe(round($result['labeling']['basis']['formula_weight'], 2))
        ->and(round($rows->sum('percent_of_formula'), 1))->toBe(100.0);
});

it('does not re-render the workbench when refreshing the calculation preview', function () {
    ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);

    $ingredient = makeCarrierOilIngredient();

    IngredientSapProfile::factory()->create([
        'ingredient_id' => $ingredient->id,
        'koh_sap_value' => 0.188,
    ]);

    mock(RecipeWorkbenchViewDataBuilder::class, function ($mock): void {
        $mock->shouldReceive('build')
            ->once()
            ->andReturn([
                'productFamily' => [
                    'id' => 1,
                    'name' => 'Soap',
                    'slug' => 'soap',
                    'calculation_basis' => null,
                ],
                'recipe' => null,
                'savedSnapshot' => null,
                'phases' => [],
                'ingredients' => [],
                'ifraProductCategories' => [],
                'defaultIfraProductCategoryId' => null,
                'costing' => [],
            ]);
    });

    Livewire::test(RecipeWorkbench::class)
        ->call('previewCalculation', workbenchSoapDraftPayload($ingredient, oilWeight: 1000));
});

it('stores formula context on recipe versions and returns it in the draft payload', function () {
    $user = User::factory()->create();
    RegulatoryRegime::factory()->create(['code' => 'eu', 'market_code' => 'eu', 'status' => 'active']);
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeCarrierOilIngredient();
    $service = app(RecipeWorkbenchService::class);

    $draftVersion = $service->save(
        $user,
        $soapFamily,
        workbenchSoapDraftPayload($ingredient, exposureMode: 'leave_on'),
    );

    $recipe = Recipe::withoutGlobalScopes()->findOrFail($draftVersion->recipe_id);
    $draft = $service->currentVersionPayload($recipe);
    $freshDraftVersion = $draftVersion->fresh();

    expect($freshDraftVersion)->not->toBeNull()
        ->and($freshDraftVersion?->manufacturing_mode)->toBe('saponify_in_formula')
        ->and($freshDraftVersion?->exposure_mode)->toBe('leave_on')
        ->and($freshDraftVersion?->regulatory_regime)->toBe('eu')
        ->and($freshDraftVersion?->catalog_reviewed_at)->not->toBeNull()
        ->and($draft['manufacturingMode'])->toBe('saponify_in_formula')
        ->and($draft['exposureMode'])->toBe('leave_on')
        ->and($draft['regulatoryRegime'])->toBe('eu')
        ->and($draft['catalogReview']['needs_review'])->toBeFalse();
});

it('preserves ingredient order across draft and saved versions', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);

    $oliveOil = makeCarrierOilIngredient();
    $coconutOil = Ingredient::factory()->create([
        'category' => IngredientCategory::Lipids,
        'display_name' => 'Coconut Oil',
        'inci_name' => 'COCOS NUCIFERA OIL',
        'is_soap_saponification_trusted' => true,
        'is_active' => true,
    ]);
    $spirulina = Ingredient::factory()->create([
        'category' => IngredientCategory::Other,
        'display_name' => 'Spirulina',
        'inci_name' => 'SPIRULINA PLATENSIS POWDER',
        'is_active' => true,
    ]);
    $oatMilk = Ingredient::factory()->create([
        'category' => IngredientCategory::Other,
        'display_name' => 'Oat Milk Powder',
        'inci_name' => 'AVENA SATIVA KERNEL FLOUR',
        'is_active' => true,
    ]);

    $payload = workbenchSoapDraftPayload($oliveOil, name: 'Ordered Formula');
    $payload['phase_items']['saponified_oils'] = [
        [
            'ingredient_id' => $coconutOil->id,
            'percentage' => 70,
            'weight' => 700,
            'note' => null,
        ],
        [
            'ingredient_id' => $oliveOil->id,
            'percentage' => 30,
            'weight' => 300,
            'note' => null,
        ],
    ];
    $payload['phase_items']['additives'] = [
        [
            'ingredient_id' => $oatMilk->id,
            'percentage' => 2,
            'weight' => 20,
            'note' => null,
        ],
        [
            'ingredient_id' => $spirulina->id,
            'percentage' => 1,
            'weight' => 10,
            'note' => null,
        ],
    ];

    $service = app(RecipeWorkbenchService::class);
    $draftVersion = $service->save($user, $soapFamily, $payload);
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($draftVersion->recipe_id);

    $service->saveAsNewVersion($user, $soapFamily, $payload, $recipe);

    $publishedVersion = RecipeVersion::withoutGlobalScopes()
        ->where('recipe_id', $recipe->id)
        ->where('is_current', false)
        ->latest('version_number')
        ->firstOrFail();
    $publishedVersion->load([
        'phases' => fn ($query) => $query->withoutGlobalScopes()->orderBy('sort_order'),
        'phases.items' => fn ($query) => $query->withoutGlobalScopes()->orderBy('position'),
    ]);

    $currentVersionPayload = $service->currentVersionPayload($recipe);
    $publishedPayload = $service->versionPayload($recipe, $publishedVersion->id);

    expect(collect($currentVersionPayload['phaseItems']['saponified_oils'])->pluck('ingredient_id')->all())
        ->toBe([$coconutOil->id, $oliveOil->id])
        ->and(collect($currentVersionPayload['phaseItems']['additives'])->pluck('ingredient_id')->all())
        ->toBe([$oatMilk->id, $spirulina->id])
        ->and(collect($publishedPayload['phaseItems']['saponified_oils'])->pluck('ingredient_id')->all())
        ->toBe([$coconutOil->id, $oliveOil->id])
        ->and(collect($publishedPayload['phaseItems']['additives'])->pluck('ingredient_id')->all())
        ->toBe([$oatMilk->id, $spirulina->id])
        ->and($publishedVersion->phases->firstWhere('slug', 'saponified_oils')?->items->pluck('ingredient_id')->all())
        ->toBe([$coconutOil->id, $oliveOil->id])
        ->and($publishedVersion->phases->firstWhere('slug', 'additives')?->items->pluck('ingredient_id')->all())
        ->toBe([$oatMilk->id, $spirulina->id]);
});

it('keeps selected zero-quantity ingredients across draft and saved soap versions', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);

    $oliveOil = makeCarrierOilIngredient();
    $coconutOil = Ingredient::factory()->create([
        'category' => IngredientCategory::Lipids,
        'display_name' => 'Coconut Oil',
        'inci_name' => 'COCOS NUCIFERA OIL',
        'is_soap_saponification_trusted' => true,
        'is_active' => true,
    ]);
    $clay = Ingredient::factory()->create([
        'category' => IngredientCategory::Other,
        'display_name' => 'Green Clay',
        'inci_name' => 'ILLITE',
        'is_active' => true,
    ]);

    $payload = workbenchSoapDraftPayload($oliveOil, name: 'Zero Placeholder Formula');
    $payload['phase_items']['saponified_oils'] = [
        [
            'ingredient_id' => $oliveOil->id,
            'percentage' => 100,
            'weight' => 1000,
            'note' => null,
        ],
        [
            'ingredient_id' => $coconutOil->id,
            'percentage' => 0,
            'weight' => 0,
            'note' => null,
        ],
    ];
    $payload['phase_items']['additives'] = [
        [
            'ingredient_id' => $clay->id,
            'percentage' => 0,
            'weight' => 0,
            'note' => null,
        ],
    ];

    $service = app(RecipeWorkbenchService::class);
    $draftVersion = $service->save($user, $soapFamily, $payload);
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($draftVersion->recipe_id);
    $currentVersionPayload = $service->currentVersionPayload($recipe);

    $savedVersion = $service->publish($user, $soapFamily, $payload, $recipe);
    $savedPayload = $service->versionPayload($recipe, $savedVersion->id);
    $publishedVersion = RecipeVersion::withoutGlobalScopes()
        ->where('recipe_id', $recipe->id)
        ->where('is_current', false)
        ->latest('version_number')
        ->firstOrFail();
    $phaseSections = app(RecipeVersionViewDataBuilder::class)
        ->build($recipe, $publishedVersion)['phaseSections'];

    $draftZeroOil = collect($currentVersionPayload['phaseItems']['saponified_oils'])
        ->firstWhere('ingredient_id', $coconutOil->id);
    $savedZeroAdditive = collect($savedPayload['phaseItems']['additives'])
        ->firstWhere('ingredient_id', $clay->id);
    $visibleSoapRows = collect($phaseSections)
        ->flatMap(fn (array $section): array => $section['rows'])
        ->pluck('name')
        ->all();

    expect(collect($currentVersionPayload['phaseItems']['saponified_oils'])->pluck('ingredient_id')->all())
        ->toBe([$oliveOil->id, $coconutOil->id])
        ->and(collect($currentVersionPayload['phaseItems']['additives'])->pluck('ingredient_id')->all())
        ->toBe([$clay->id])
        ->and(collect($savedPayload['phaseItems']['saponified_oils'])->pluck('ingredient_id')->all())
        ->toBe([$oliveOil->id, $coconutOil->id])
        ->and(collect($savedPayload['phaseItems']['additives'])->pluck('ingredient_id')->all())
        ->toBe([$clay->id])
        ->and($draftZeroOil['percentage'])->toBe(0.0)
        ->and($draftZeroOil['weight'])->toBe(0.0)
        ->and($savedZeroAdditive['percentage'])->toBe(0.0)
        ->and($savedZeroAdditive['weight'])->toBe(0.0)
        ->and($visibleSoapRows)->toBe(['Olive Oil']);
});

it('rejects inaccessible zero-quantity ingredients before saving soap formulas', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);

    $oliveOil = makeCarrierOilIngredient();
    $privateOil = Ingredient::factory()->create([
        'category' => IngredientCategory::Lipids,
        'display_name' => 'Other User Oil',
        'inci_name' => 'PRIVATE OIL',
        'owner_type' => OwnerType::User,
        'owner_id' => $otherUser->id,
        'visibility' => Visibility::Private,
        'is_soap_saponification_trusted' => true,
        'is_active' => true,
    ]);

    $payload = workbenchSoapDraftPayload($oliveOil, name: 'Private Ingredient Probe');
    $payload['phase_items']['saponified_oils'][] = [
        'ingredient_id' => $privateOil->id,
        'percentage' => 0,
        'weight' => 0,
        'note' => null,
    ];

    expect(fn () => app(RecipeWorkbenchService::class)->save($user, $soapFamily, $payload))
        ->toThrow(ValidationException::class, 'One or more selected ingredients are no longer available.');
});

it('rejects negative soap formula row values before saving', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);

    $oliveOil = makeCarrierOilIngredient();
    $coconutOil = Ingredient::factory()->create([
        'category' => IngredientCategory::Lipids,
        'display_name' => 'Coconut Oil',
        'inci_name' => 'COCOS NUCIFERA OIL',
        'is_soap_saponification_trusted' => true,
        'is_active' => true,
    ]);

    $payload = workbenchSoapDraftPayload($oliveOil, name: 'Negative Soap Formula');
    $payload['phase_items']['saponified_oils'] = [
        [
            'ingredient_id' => $oliveOil->id,
            'percentage' => 110,
            'weight' => 1100,
            'note' => null,
        ],
        [
            'ingredient_id' => $coconutOil->id,
            'percentage' => -10,
            'weight' => -100,
            'note' => null,
        ],
    ];

    expect(fn () => app(RecipeWorkbenchService::class)->save($user, $soapFamily, $payload))
        ->toThrow(ValidationException::class, 'Formula percentages and weights must not be negative.');
});

it('flags a saved formula for review when linked ingredient data changes', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeCarrierOilIngredient();
    $service = app(RecipeWorkbenchService::class);

    $draftVersion = $service->save(
        $user,
        $soapFamily,
        workbenchSoapDraftPayload($ingredient),
    );

    $recipe = Recipe::withoutGlobalScopes()->findOrFail($draftVersion->recipe_id);

    expect($service->currentVersionPayload($recipe)['catalogReview']['needs_review'])->toBeFalse();

    $this->travel(1)->seconds();

    $ingredient->update([
        'display_name' => 'Updated Oil Name',
    ]);

    $updatedDraft = $service->currentVersionPayload($recipe);

    expect($updatedDraft['catalogReview']['needs_review'])->toBeTrue()
        ->and($updatedDraft['catalogReview']['message'])->toContain('Recheck INCI and compliance');
});

it('flags the catalog-backed initial payload when linked chemistry changes', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeCarrierOilIngredient();
    $sapProfile = IngredientSapProfile::factory()->create([
        'ingredient_id' => $ingredient->id,
        'koh_sap_value' => 0.188,
    ]);
    $service = app(RecipeWorkbenchService::class);
    $draftVersion = $service->save(
        $user,
        $soapFamily,
        workbenchSoapDraftPayload($ingredient),
    );
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($draftVersion->recipe_id);

    expect($service->currentVersionPayloadUsingCatalog($recipe, [])['catalogReview']['needs_review'])
        ->toBeFalse();

    $this->travel(1)->seconds();
    $sapProfile->update(['koh_sap_value' => 0.19]);

    expect($service->currentVersionPayloadUsingCatalog($recipe, [])['catalogReview']['needs_review'])
        ->toBeTrue();
});

it('loads a saved version for comparison', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeCarrierOilIngredient();

    IngredientSapProfile::factory()->create([
        'ingredient_id' => $ingredient->id,
        'koh_sap_value' => 0.188,
    ]);

    $service = app(RecipeWorkbenchService::class);
    $draftVersion = $service->save(
        $user,
        $soapFamily,
        workbenchSoapDraftPayload($ingredient, name: 'Baseline Draft'),
    );

    $recipe = Recipe::withoutGlobalScopes()->findOrFail($draftVersion->recipe_id);

    $savedDraft = $service->saveAsNewVersion(
        $user,
        $soapFamily,
        workbenchSoapDraftPayload($ingredient, name: 'Published Formula'),
        $recipe,
    );

    $publishedVersion = RecipeVersion::withoutGlobalScopes()
        ->where('recipe_id', $recipe->id)
        ->where('is_current', false)
        ->latest('version_number')
        ->firstOrFail();

    $this->actingAs($user);

    $component = app(RecipeWorkbench::class);
    $component->recipeId = $savedDraft->recipe_id;
    $component->mount($recipe);
    $component->beginEditing((string) Str::uuid());

    $result = $component->comparisonVersion(
        $publishedVersion->id,
        app(RecipeWorkbenchService::class),
    );

    expect($result['ok'])->toBeTrue()
        ->and($result['snapshot']['draft']['formulaName'])->toBe('Published Formula')
        ->and($result['snapshot']['calculation'])->not->toBeNull();
});

it('saves recipe content through the standalone filament form', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $recipe = Recipe::factory()->create([
        'product_family_id' => $soapFamily->id,
        'owner_id' => $user->id,
        'workspace_id' => Workspace::factory()->create(['owner_user_id' => $user->id])->id,
    ]);
    $featuredImage = MediaAsset::factory()->ready()->create([
        'workspace_id' => $recipe->workspace_id,
        'original_filename' => 'Olive oil portrait.jpg',
    ]);

    $this->actingAs($user);

    Livewire::test(RecipeWorkbench::class, ['recipe' => $recipe])
        ->call('beginEditing', (string) Str::uuid())
        ->set('data.description', '<p>A calming creamy bar for daily cleansing.</p>')
        ->set('data.manufacturing_instructions', '<p>Blend the base gently, then pour into the mould.</p>')
        ->set('data.featured_media_asset_id', $featuredImage->id)
        ->call('saveRecipeContent')
        ->assertReturned(fn (array $response): bool => $response['ok'] === true
            && $response['message'] === __('workbench.instructions.all_saved')
            && is_string($response['saved_at'] ?? null))
        ->assertSet('recipeContentStatus', 'success');

    expect($recipe->fresh())
        ->description->toContain('calming creamy bar')
        ->manufacturing_instructions->toContain('Blend the base gently')
        ->featured_image_path->toBeNull()
        ->and(app(MediaAssetUsageService::class)->idsFor(
            $recipe,
            MediaAssetUsageRole::RecipeFeatured,
        ))->toBe([$featuredImage->id]);
});

it('syncs standalone instruction saves to the current version', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $recipe = Recipe::factory()->create([
        'product_family_id' => $soapFamily->id,
        'owner_id' => $user->id,
        'manufacturing_instructions' => '<p>Original procedure.</p>',
    ]);
    $currentVersion = RecipeVersion::factory()->create([
        'recipe_id' => $recipe->id,
        'is_current' => true,
        'manufacturing_instructions' => '<p>Original procedure.</p>',
    ]);

    $this->actingAs($user);

    Livewire::test(RecipeWorkbench::class, ['recipe' => $recipe])
        ->call('beginEditing', (string) Str::uuid())
        ->set('data.manufacturing_instructions', '<p>Updated procedure.</p>')
        ->call('saveRecipeContent')
        ->assertSet('recipeContentStatus', 'success');

    expect($recipe->fresh()->manufacturing_instructions)->toBe('<p>Updated procedure.</p>')
        ->and($currentVersion->fresh()->manufacturing_instructions)->toBe('<p>Updated procedure.</p>');
});

it('returns a structured recipe content error when no saved recipe exists', function () {
    $user = User::factory()->create();
    ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);

    $this->actingAs($user);

    Livewire::test(RecipeWorkbench::class)
        ->call('saveRecipeContent')
        ->assertReturned([
            'ok' => false,
            'message' => __('workbench.instructions.draft_text_help'),
        ])
        ->assertSet('recipeContentStatus', 'error')
        ->assertSet('recipeContentMessage', __('workbench.instructions.draft_text_help'));
});

it('reports clipboard success and failure for ingredient list copies', function () {
    $script = <<<'JS'
import assert from 'node:assert/strict';
import { copyText } from './resources/js/recipe-workbench/clipboard.js';

let copiedText = null;
Object.defineProperty(globalThis, 'navigator', {
    configurable: true,
    value: { clipboard: { writeText: async (value) => { copiedText = value; } } },
});

assert.equal(await copyText('INCI list'), true);
assert.equal(copiedText, 'INCI list');

Object.defineProperty(globalThis, 'navigator', {
    configurable: true,
    value: { clipboard: { writeText: async () => { throw new Error('blocked'); } } },
});

assert.equal(await copyText('plain list'), false);

let selectedText = null;
const fallbackTextArea = {
    value: '',
    style: {},
    setAttribute: () => {},
    select() { selectedText = this.value; },
    remove: () => {},
};

Object.defineProperty(globalThis, 'document', {
    configurable: true,
    value: {
        body: { appendChild: () => {} },
        createElement: () => fallbackTextArea,
        execCommand: (command) => command === 'copy',
    },
});

Object.defineProperty(globalThis, 'navigator', {
    configurable: true,
    value: {},
});

assert.equal(await copyText('HTTP fallback list'), true);
assert.equal(selectedText, 'HTTP fallback list');
JS;

    $process = Process::fromShellCommandline(
        'node --input-type=module -e '.escapeshellarg($script),
        base_path(),
    );
    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
});

it('loads the shared classification prompt clipboard component in the admin panel', function (): void {
    $path = resource_path('js/filament/admin/classification-prompt.js');
    $source = file_exists($path) ? file_get_contents($path) : '';
    $view = file_get_contents(resource_path('views/filament/resources/ingredients/classification-prompt.blade.php'));

    expect(file_exists($path))->toBeTrue()
        ->and($source)->toContain("import { copyText } from '../../recipe-workbench/clipboard.js';")
        ->and($source)->toContain("document.addEventListener('click'")
        ->and($source)->toContain("closest('[data-ingredient-classification-copy]')")
        ->and($source)->not->toContain("document.addEventListener('alpine:init'")
        ->and($source)->not->toContain('window.Alpine.data')
        ->and($view)->toContain('data-ingredient-classification-helper')
        ->and($view)->toContain('data-ingredient-classification-copy')
        ->and($view)->toContain('data-ingredient-classification-prompt')
        ->and($view)->not->toContain('x-data="classificationPrompt"');
});

it('delegates admin classification prompt copy clicks to the shared clipboard utility', function (): void {
    $script = <<<'JS'
import assert from 'node:assert/strict';
import fs from 'node:fs';

const source = fs
    .readFileSync('resources/js/filament/admin/classification-prompt.js', 'utf8')
    .replace(
        "import { copyText } from '../../recipe-workbench/clipboard.js';",
        "const copyText = async (value) => { copiedValues.push(value); return true; };",
    );

const listeners = {};
const copiedValues = [];

class Element {}
class HTMLButtonElement extends Element {}
class HTMLTextAreaElement extends Element {}

globalThis.Element = Element;
globalThis.HTMLButtonElement = HTMLButtonElement;
globalThis.HTMLTextAreaElement = HTMLTextAreaElement;
globalThis.window = { setTimeout: (callback) => callback() };
globalThis.document = {
    addEventListener(eventName, callback) {
        listeners[eventName] = callback;
    },
};

eval(source);

assert.equal(typeof listeners.click, 'function');

const failure = {
    classList: {
        toggle(className, shouldHide) {
            assert.equal(className, 'hidden');
            assert.equal(shouldHide, true);
        },
    },
};
const prompt = new HTMLTextAreaElement();
prompt.value = 'Generated ingredient prompt';
const button = new HTMLButtonElement();
button.disabled = false;
button.dataset = {
    copyLabel: 'Copy prompt',
    copiedLabel: 'Copied',
};
button.textContent = 'Copy prompt';
button.isConnected = true;
button.closest = (selector) => {
    if (selector === '[data-ingredient-classification-copy]') {
        return button;
    }

    return {
        querySelector(query) {
            return query === '[data-ingredient-classification-prompt]' ? prompt : failure;
        },
    };
};

assert.equal(button instanceof Element, true);
assert.equal(button instanceof HTMLButtonElement, true);
assert.equal(prompt instanceof HTMLTextAreaElement, true);

await listeners.click({ target: button });

assert.deepEqual(copiedValues, ['Generated ingredient prompt']);
assert.equal(button.textContent, 'Copy prompt');
JS;

    $process = Process::fromShellCommandline(
        'node --input-type=module -e '.escapeshellarg($script),
        base_path(),
    );
    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
});

it('composes one translated root navigation guard from formula and nested dirty state', function () {
    $script = <<<'JS'
import { createEditingSection } from './resources/js/recipe-workbench/editing.js';
import assert from 'node:assert/strict';
import fs from 'node:fs';

const source = fs
    .readFileSync('resources/js/recipe-workbench/component.js', 'utf8')
    .replace(/^import[\s\S]*?;\n/gm, '')
    .replace(/export function /g, 'function ');

eval(`${source}\nglobalThis.createPersistenceSection = createPersistenceSection;`);

const windowListeners = new Map();
const documentListeners = new Map();
let translatedKey = null;
let confirmationMessage = null;

globalThis.window = {
    addEventListener(eventName, callback) {
        windowListeners.set(eventName, [...(windowListeners.get(eventName) ?? []), callback]);
    },
    removeEventListener(eventName, callback) {
        windowListeners.set(eventName, (windowListeners.get(eventName) ?? []).filter((listener) => listener !== callback));
    },
    confirm(message) {
        confirmationMessage = message;

        return false;
    },
};

globalThis.document = {
    addEventListener(eventName, callback) {
        documentListeners.set(eventName, [...(documentListeners.get(eventName) ?? []), callback]);
    },
    removeEventListener(eventName, callback) {
        documentListeners.set(eventName, (documentListeners.get(eventName) ?? []).filter((listener) => listener !== callback));
    },
};

const section = globalThis.createPersistenceSection();
const registry = {
    blocked: false,
    blocksNavigation() {
        return this.blocked;
    },
};
const workbench = {
    ...section,
    formulaDirty: false,
    isSaving: false,
    isSavingCosting: false,
    costingSaveTimer: null,
    costingSaveStatus: null,
    saveStatus: null,
    dirtyStateRegistry: registry,
    unsavedBeforeUnloadHandler: null,
    unsavedNavigateHandler: null,
    hasUnsavedWorkbenchChanges() {
        return this.formulaDirty;
    },
    t(key) {
        translatedKey = key;

        return 'Translated leave warning';
    },
};

assert.equal(workbench.blocksNavigation(), false);

workbench.formulaDirty = true;
assert.equal(workbench.blocksNavigation(), true);
workbench.formulaDirty = false;

workbench.isSaving = true;
assert.equal(workbench.blocksNavigation(), true);
workbench.isSaving = false;

workbench.saveStatus = 'error';
assert.equal(workbench.blocksNavigation(), true);
workbench.saveStatus = null;

registry.blocked = true;
assert.equal(workbench.blocksNavigation(), true);

workbench.installUnsavedChangesGuard();
workbench.installUnsavedChangesGuard();

assert.equal(windowListeners.get('beforeunload').length, 1);
assert.equal(documentListeners.get('livewire:navigate').length, 1);

let prevented = false;
documentListeners.get('livewire:navigate')[0]({
    preventDefault() {
        prevented = true;
    },
});

assert.equal(prevented, true);
assert.equal(translatedKey, 'instructions.leave_warning');
assert.equal(confirmationMessage, 'Translated leave warning');

workbench.removeUnsavedChangesGuard();
workbench.removeUnsavedChangesGuard();

assert.equal(windowListeners.get('beforeunload').length, 0);
assert.equal(documentListeners.get('livewire:navigate').length, 0);
JS;

    $process = Process::fromShellCommandline(
        'node --input-type=module -e '.escapeshellarg($script),
        base_path(),
    );
    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
});

it('clears recipe content blocking after every successful workbench save', function () {
    $script = <<<'JS'
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { draftSignature } from './resources/js/recipe-workbench/draft-signature.js';

const source = fs
    .readFileSync('resources/js/recipe-workbench/bridge.js', 'utf8')
    .replace(/^import[\s\S]*?;\n/gm, '')
    .replace(/export (async )?function /g, '$1function ');
const serializeDraft = () => ({});
const serializeCosting = () => ({});

eval(`${source}\nglobalThis.persistWorkbench = persistWorkbench;`);

const navigations = [];
globalThis.window = {
    Livewire: {
        navigate(target) {
            navigations.push(target);
        },
    },
    location: {
        assign(target) {
            throw new Error(`Unexpected hard navigation to ${target}`);
        },
    },
};

function makeWorkbench(recipeId, activeWorkbenchTab, redirect) {
    const registryWrites = [];

    return {
        recipeId,
        activeWorkbenchTab,
        formulaName: 'Formula',
        oilUnit: 'g',
        oilWeight: 1000,
        phaseItems: {},
        phaseOrder: [],
        packagingPlanRows: [],
        dirtyStateRegistry: {
            set(key, state) {
                registryWrites.push([key, state]);
            },
        },
        registryWrites,
        $wire: {
            save: async () => ({ ok: true, message: 'Saved', redirect }),
        },
        applySnapshot() {},
        refreshDirtyBaseline() {},
    };
}

const firstSave = makeWorkbench(null, 'instructions', '/recipes/first');
await globalThis.persistWorkbench(firstSave, 'save');

assert.deepEqual(firstSave.registryWrites, [['recipe-content', 'saved']]);
assert.equal(firstSave.isSaving, false);
assert.equal(navigations[0], '/recipes/first#instructions');

const existingSave = makeWorkbench(42, 'output', '/recipes/existing');
await globalThis.persistWorkbench(existingSave, 'save');

assert.deepEqual(existingSave.registryWrites, [['recipe-content', 'saved']]);
assert.equal(existingSave.isSaving, false);
assert.deepEqual(navigations, ['/recipes/first#instructions'], 'Saving an existing formula must preserve its mounted editing session');

existingSave.$wire.duplicateFormula = async () => ({ ok: true, redirect: '/recipes/copy' });
await globalThis.persistWorkbench(existingSave, 'duplicateFormula');
assert.equal(navigations[1], '/recipes/copy#output', 'Duplicating must still open the new formula');
JS;

    $process = Process::fromShellCommandline(
        'node --input-type=module -e '.escapeshellarg($script),
        base_path(),
    );
    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
});

it('ignores regenerated row identities while preserving real unsaved formula edits', function (): void {
    $script = <<<'JS'
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { draftSignature } from './resources/js/recipe-workbench/draft-signature.js';

const source = path => fs.readFileSync(path, 'utf8')
    .replace(/^import[\s\S]*?;\n/gm, '')
    .replace(/^export \{[^}]*\};\n/gm, '')
    .replace(/export (async )?function /g, '$1function ')
    .replace(/export const /g, 'const ');
const normalizedIfraProductCategoryId = () => null;
eval(`${[
    'number-format.js', 'utils.js', 'calculation.js', 'payload.js',
    'snapshot.js', 'bridge.js', 'component.js',
].map(path => source(`resources/js/recipe-workbench/${path}`)).join('\n')}
const buildLyeBreakdown = lyeBreakdown;
const buildSerializedDraft = serializeDraft;
const buildDraftStateFromDraft = draftStateFromDraft;
const buildSnapshotStateFromSnapshot = snapshotStateFromSnapshot;
globalThis.makePersistenceSection = createPersistenceSection;
globalThis.persistWorkbench = persistWorkbench;`);

const navigations = [];
globalThis.window = { Livewire: { navigate: target => navigations.push(target) } };

for (const phaseKey of ['saponified_oils', 'phase_a']) {
    const workbench = {
        ...globalThis.makePersistenceSection(),
        formulaName: 'Saved formula', oilUnit: 'kg', oilWeight: 1,
        phaseOrder: [{ key: phaseKey, name: 'Ingredients' }],
        phaseItems: { [phaseKey]: [
            { id: 'saved-388', ingredient_id: 26, percentage: 22, note: '' },
            { id: 'saved-389', ingredient_id: 84, percentage: 78, note: '' },
        ] },
        packagingPlanRows: [], costingSaveSeq: 0,
        currentCalculationPhaseSignature: () => '',
        reconcileCostingPrices() {}, syncIngredientListVariantSelection() {},
        dirtyStateRegistry: { set() {} },
        $wire: { data: null },
    };
    workbench.refreshDirtyBaseline();
    workbench.phaseItems[phaseKey].forEach((row, index) => { row.id = `saved-${398 + index}`; });
    assert.equal(workbench.hasUnsavedWorkbenchChanges(), false, 'Server-generated IDs are not formula edits');

    for (const [field, value] of [['ingredient_id', 27], ['percentage', 23], ['note', 'New note']]) {
        const previous = workbench.phaseItems[phaseKey][0][field];
        workbench.phaseItems[phaseKey][0][field] = value;
        assert.equal(workbench.hasUnsavedWorkbenchChanges(), true, `${field} must remain dirty`);
        workbench.phaseItems[phaseKey][0][field] = previous;
    }
    workbench.phaseItems[phaseKey].reverse();
    assert.equal(workbench.hasUnsavedWorkbenchChanges(), true, 'Row order must remain dirty');
    workbench.phaseItems[phaseKey].reverse();

    workbench.$wire.save = async () => {
        workbench.phaseItems[phaseKey].forEach((row, index) => { row.id = `saved-${408 + index}`; });
        return { ok: true, redirect: '/saved-formula' };
    };
    const navigationCount = navigations.length;
    await globalThis.persistWorkbench(workbench, 'save');
    assert.equal(workbench.hasUnsavedWorkbenchChanges(), false);
    assert.equal(workbench.saveStatus, 'success');
    assert.equal(navigations.length, navigationCount + 1, 'Identity regeneration must not suppress completed-save navigation');

    workbench.$wire.save = async () => {
        workbench.phaseItems[phaseKey][0].percentage = 24;
        workbench.phaseItems[phaseKey][0].id = 'saved-418';
        return { ok: true, redirect: '/saved-formula', snapshot: { draft: {
            formulaName: 'Saved formula', phases: workbench.phaseOrder,
            phaseItems: { [phaseKey]: [{ id: 'saved-428', ingredient_id: 26, percentage: 22, note: '' }] },
        } } };
    };
    await globalThis.persistWorkbench(workbench, 'save');
    assert.equal(workbench.phaseItems[phaseKey][0].percentage, 24, 'New input must survive an older save response');
    assert.equal(workbench.hasUnsavedWorkbenchChanges(), true);
    assert.equal(navigations.length, navigationCount + 1);
}
JS;

    $process = new Process(['node', '--input-type=module', '--eval', $script], base_path());
    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput().$process->getOutput());
});

it('saves localized packaging prices from the recipe workbench', function (string $price, string $storedPrice) {
    $user = User::factory()->create();
    $this->actingAs($user);
    $component = app(RecipeWorkbench::class);
    $component->mount();

    $result = $component->savePackagingCatalogItem([
        'name' => 'Localized price box',
        'unit_cost' => $price,
    ], app(RecipeWorkbenchService::class));

    expect($result['ok'])->toBeTrue();
    $packagingItem = PackagingItem::query()->findOrFail($result['packaging_item']['id']);
    expect($packagingItem->unit_cost)->toBe($storedPrice);
})->with([
    'decimal comma' => ['0,67', '0.670000000000'],
    'decimal point' => ['0.67', '0.670000000000'],
    'zero price' => ['0,00', '0.000000000000'],
    'small price' => ['0,0001', '0.000100000000'],
]);

it('rejects invalid packaging prices without creating an item', function (string $price) {
    $user = User::factory()->create();
    $this->actingAs($user);
    $component = app(RecipeWorkbench::class);
    $component->mount();

    $result = $component->savePackagingCatalogItem([
        'name' => 'Invalid price box',
        'unit_cost' => $price,
    ], app(RecipeWorkbenchService::class));

    expect($result['ok'])->toBeFalse()
        ->and($result['message'])->not->toBeEmpty();
    $this->assertDatabaseMissing('packaging_items', ['name' => 'Invalid price box']);
})->with(['negative price' => '-0,67', 'invalid price' => 'abc']);

it('returns a visible validation message when a packaging code is already used', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    createPackagingItemForWorkspace([
        'user_id' => $user->id,
        'name' => 'Existing box',
        'material_code' => 'BOX-100',
    ]);
    $component = app(RecipeWorkbench::class);
    $component->mount();

    $result = $component->savePackagingCatalogItem([
        'name' => 'New box',
        'material_code' => 'box-100',
        'unit_cost' => '0.25',
    ], app(RecipeWorkbenchService::class));

    expect($result['ok'])->toBeFalse()
        ->and($result['message'])->toBe(__('packaging.validation.material_code_unique'))
        ->and($result['errors']['material_code'])->toBe([__('packaging.validation.material_code_unique')]);
    $this->assertDatabaseMissing('packaging_items', ['name' => 'New box']);
});

it('returns the saved packaging item payload when saving a packaging catalog item', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    $component = app(RecipeWorkbench::class);
    $component->mount();

    $result = $component->savePackagingCatalogItem(
        [
            'name' => 'Amber Jar',
            'material_code' => ' pk-jar-250 ',
            'unit_cost' => 1.2345,
            'currency' => 'EUR',
            'notes' => 'For 100 g bars',
        ],
        app(RecipeWorkbenchService::class),
    );

    expect($result['ok'])->toBeTrue()
        ->and($result['packaging_catalog'])->toHaveCount(1)
        ->and($result['packaging_item'])->toMatchArray([
            'name' => 'Amber Jar',
            'material_code' => 'PK-JAR-250',
            'unit_cost' => 1.2345,
            'currency' => 'EUR',
            'notes' => 'For 100 g bars',
        ])
        ->and($result['packaging_item']['id'])->toBeInt();

    $packagingItem = PackagingItem::query()
        ->where('workspace_id', $user->fresh()->active_workspace_id)
        ->where('name', 'Amber Jar')
        ->firstOrFail();

    expect($packagingItem->unit_cost)->toBe('1.234500000000');
});

it('serializes packaging plan row positions with the draft payload', function () {
    $script = <<<'JS'
import fs from 'node:fs';

const source = fs
  .readFileSync('resources/js/recipe-workbench/payload.js', 'utf8')
  .replace(/^import[\s\S]*?;\n/gm, '')
  .replace(/export function /g, 'function ');

const normalizedIfraProductCategoryId = (value) => value;
const rowWeight = () => 0;
const number = (value) => Number.isFinite(Number(value)) ? Number(value) : 0;
const productSizesFromPayload = (rows) => rows ?? [];
const retainedProductSizeKey = (sizes, key) => (sizes.some((size) => size.key === key) ? key : (sizes[0]?.key ?? null));
const nonNegativeNumber = (value) => Number.isFinite(Number(value)) && Number(value) > 0 ? Number(value) : 0;

eval(`${source}\nglobalThis.serializeDraft = serializeDraft;`);

const payload = globalThis.serializeDraft({
  formulaName: 'Positioned packaging',
  oilUnit: 'g',
  oilWeight: 1000,
  phaseOrder: [],
  phaseItems: {},
  packagingPlanRows: [
    { id: 'box', packaging_item_id: 11, name: 'Box', components_per_unit: 1, notes: null },
    { id: 'label', packaging_item_id: 12, name: 'Label', components_per_unit: 2, notes: 'Front and back' },
  ],
});

console.log(JSON.stringify(payload.packaging_items));
JS;

    $process = Process::fromShellCommandline(
        'node --input-type=module -e '.escapeshellarg($script),
        base_path(),
    );

    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());

    $rows = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);

    expect($rows)->toHaveCount(2)
        ->and($rows[0]['position'])->toBe(1)
        ->and($rows[1]['position'])->toBe(2);
});

it('keeps the serialized dilution-liquid weights stable across backend preview updates', function () {
    $script = <<<'JS'
import assert from 'node:assert/strict';
import fs from 'node:fs';

const evalSource = (path) => fs
  .readFileSync(path, 'utf8')
  .replace(/^import[\s\S]*?;\n/gm, '')
  .replace(/^export \{[^}]*\};\n/gm, '')
  .replace(/export function /g, 'function ')
  .replace(/export const /g, 'const ');

const parseDecimalInput = (value) => Number.parseFloat(String(value ?? 0).replace(',', '.')) || 0;
const normalizedIfraProductCategoryId = (value) => value;

eval(`${evalSource('resources/js/recipe-workbench/utils.js')}\n${evalSource('resources/js/recipe-workbench/calculation.js')}\n${evalSource('resources/js/recipe-workbench/payload.js')}\nglobalThis.buildLyeBreakdown = lyeBreakdown;\nglobalThis.serializeDraft = serializeDraft;`);

const buildState = (backendWaterWeight) => {
  const state = {
    formulaName: 'Hydrosol split',
    oilUnit: 'g',
    oilWeight: 1000,
    waterMode: 'percent_of_oils',
    waterValue: 38,
    superfat: 5,
    lyeType: 'naoh',
    kohPurity: 90,
    dualKohPercentage: 40,
    oilRows: [{ id: 'oil', ingredient_id: 5, percentage: 100, koh_sap_value: 0.25 }],
    backendCalculation: { lye: { water: { weight: backendWaterWeight } } },
    phaseOrder: [
      { key: 'saponified_oils', name: 'Saponified Oils' },
      { key: 'lye_water', name: 'Dilution liquids' },
    ],
    phaseItems: {
      saponified_oils: [{ id: 'oil', ingredient_id: 5, percentage: 100, note: null }],
      lye_water: [{ id: 'hydrosol', ingredient_id: 9, percentage: 50, note: null }],
    },
    packagingPlanRows: [],
  };

  // Mirrors the formula-section readouts, which prefer the live backend preview.
  state.lyeLiquidTotalWeight = function () {
    return Number(this.backendCalculation?.lye?.water?.weight ?? 0);
  };
  state.lyeLiquidWeight = function (row) {
    return this.lyeLiquidTotalWeight() * (row.percentage / 100);
  };

  return state;
};

const baseline = JSON.stringify(globalThis.serializeDraft(buildState(380)));
const afterPreviewDrift = JSON.stringify(globalThis.serializeDraft(buildState(380.00000012)));

// Preview/snapshot cycles may nudge the backend water weight by float noise;
// the dirty signature must not move with it.
assert.equal(afterPreviewDrift, baseline);

const payload = JSON.parse(baseline);
const hydrosol = payload.phase_items.lye_water[0];

// Local math: 38% of 1000 g oils = 380 g liquid, 50% hydrosol share.
assert.equal(hydrosol.weight, 190);
JS;

    $process = Process::fromShellCommandline(
        'node --input-type=module -e '.escapeshellarg($script),
        base_path(),
    );

    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
});

it('serializes and restores finished product identity fields in the browser draft', function () {
    $script = <<<'JS'
import fs from 'node:fs';

const payloadSource = fs
  .readFileSync('resources/js/recipe-workbench/payload.js', 'utf8')
  .replace(/^import[^;]+;\n/gm, '')
  .replace(/export function /g, 'function ');
const snapshotSource = fs
  .readFileSync('resources/js/recipe-workbench/snapshot.js', 'utf8')
  .replace(/^import[^;]+;\n/gm, '')
  .replace(/export function /g, 'function ');

const normalizedIfraProductCategoryId = (value) => value;
const rowWeight = () => 0;
const number = (value) => Number.isFinite(Number(value)) ? Number(value) : 0;
const productSizesFromPayload = (rows) => rows ?? [];
const retainedProductSizeKey = (sizes, key) => (sizes.some((size) => size.key === key) ? key : (sizes[0]?.key ?? null));
const nonNegativeNumber = (value) => Number.isFinite(Number(value)) && Number(value) > 0 ? Number(value) : 0;

eval(`${payloadSource}\n${snapshotSource}\nglobalThis.serializeDraft = serializeDraft; globalThis.draftStateFromDraft = draftStateFromDraft;`);

const serialized = globalThis.serializeDraft({
  formulaName: 'Lavender soap 100 g',
  oilUnit: 'g',
  oilWeight: 1000,
  phaseOrder: [],
  phaseItems: {},
  packagingPlanRows: [],
  productionOutputType: 'finished_product',
  outputIngredientId: '',
  readyDelayDays: '',
  productReference: 'LAV-100',
  nominalContentValue: 100,
  nominalContentUnit: 'g',
});

const restored = globalThis.draftStateFromDraft({
  productReference: 'LAV-100',
  nominalContentValue: 100,
  nominalContentUnit: 'g',
}, {
  phaseOrder: [],
  packagingPlanRows: [],
  productionOutputType: 'finished_product',
  outputIngredientId: '',
  readyDelayDays: '',
  productReference: '',
  nominalContentValue: '',
  nominalContentUnit: '',
});

console.log(JSON.stringify({ serialized, restored }));
JS;

    $process = Process::fromShellCommandline(
        'node --input-type=module -e '.escapeshellarg($script),
        base_path(),
    );

    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());

    $payload = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);

    expect($payload['serialized'])->toMatchArray([
        'product_reference' => 'LAV-100',
        'nominal_content_value' => 100,
        'nominal_content_unit' => 'g',
    ])->and($payload['restored'])->toMatchArray([
        'productReference' => 'LAV-100',
        'nominalContentValue' => 100,
        'nominalContentUnit' => 'g',
    ]);
});

it('serializes and restores the IFRA category selection mode in the browser draft', function () {
    $script = <<<'JS'
import fs from 'node:fs';

const payloadSource = fs
  .readFileSync('resources/js/recipe-workbench/payload.js', 'utf8')
  .replace(/^import[^;]+;\n/gm, '')
  .replace(/export function /g, 'function ');
const snapshotSource = fs
  .readFileSync('resources/js/recipe-workbench/snapshot.js', 'utf8')
  .replace(/^import[^;]+;\n/gm, '')
  .replace(/export function /g, 'function ');

const normalizedIfraProductCategoryId = (value) => value;
const rowWeight = () => 0;
const number = (value) => Number.isFinite(Number(value)) ? Number(value) : 0;
const productSizesFromPayload = (rows) => rows ?? [];
const retainedProductSizeKey = (sizes, key) => (sizes.some((size) => size.key === key) ? key : (sizes[0]?.key ?? null));
const nonNegativeNumber = (value) => Number.isFinite(Number(value)) && Number(value) > 0 ? Number(value) : 0;

eval(`${payloadSource}\n${snapshotSource}\nglobalThis.serializeDraft = serializeDraft; globalThis.draftStateFromDraft = draftStateFromDraft;`);

const serialized = globalThis.serializeDraft({
  formulaName: 'Manual IFRA choice',
  oilUnit: 'g',
  oilWeight: 100,
  phaseOrder: [],
  phaseItems: {},
  packagingPlanRows: [],
  selectedIfraProductCategoryId: 9,
  ifraCategorySelectionMode: 'manual',
});

const restored = globalThis.draftStateFromDraft({
  selectedIfraProductCategoryId: 9,
  ifraCategorySelectionMode: 'manual',
}, {
  phaseOrder: [],
  packagingPlanRows: [],
  ifraCategorySelectionMode: 'automatic',
});

console.log(JSON.stringify({ serialized, restored }));
JS;

    $process = Process::fromShellCommandline(
        'node --input-type=module -e '.escapeshellarg($script),
        base_path(),
    );

    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());

    $payload = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);

    expect($payload['serialized']['ifra_category_selection_mode'])->toBe('manual')
        ->and($payload['restored']['ifraCategorySelectionMode'])->toBe('manual');
});

it('hydrates saved draft packaging rows into the workbench state', function () {
    $script = <<<'JS'
import fs from 'node:fs';

const source = fs
  .readFileSync('resources/js/recipe-workbench/snapshot.js', 'utf8')
  .replace(/^import[\s\S]*?;\n/gm, '')
  .replace(/export function /g, 'function ');

const number = (value) => Number(value ?? 0);
const productSizesFromPayload = (rows) => rows ?? [];
const retainedProductSizeKey = (sizes, key) => (sizes.some((size) => size.key === key) ? key : (sizes[0]?.key ?? null));

eval(`${source}\nglobalThis.draftStateFromDraft = draftStateFromDraft;`);

const state = globalThis.draftStateFromDraft({
  phases: [{ key: 'phase_a', name: 'Phase A' }],
  phaseItems: { phase_a: [] },
  packagingItems: [
    {
      id: 'saved-packaging-14',
      packaging_item_id: 14,
      name: 'Amber Jar',
      material_code: 'PK-JAR-250',
      components_per_unit: 1,
      notes: 'Primary pack',
    },
  ],
}, {
  recipeId: 10,
  currentVersionId: 20,
  currentVersionNumber: null,
  currentVersionIsDraft: true,
  productTypeId: null,
  formulaName: 'Draft',
  oilUnit: 'g',
  oilWeight: 100,
  manufacturingMode: 'blend_only',
  exposureMode: 'leave_on',
  regulatoryRegime: 'eu',
  editMode: 'percentage',
  lyeType: 'naoh',
  kohPurity: 90,
  dualKohPercentage: 40,
  waterMode: 'percent_of_oils',
  waterValue: 38,
  superfat: 5,
  phaseOrder: [{ key: 'phase_a', name: 'Phase A' }],
  packagingPlanRows: [],
  catalogReview: null,
});

console.log(JSON.stringify({
  packagingPlanRows: state.packagingPlanRows ?? [],
}));
JS;

    $process = Process::fromShellCommandline(
        'node --input-type=module -e '.escapeshellarg($script),
        base_path(),
    );

    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());

    $payload = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);

    expect($payload['packagingPlanRows'])->toHaveCount(1)
        ->and($payload['packagingPlanRows'][0])->toMatchArray([
            'id' => 'saved-packaging-14',
            'packaging_item_id' => 14,
            'name' => 'Amber Jar',
            'material_code' => 'PK-JAR-250',
            'components_per_unit' => 1,
            'notes' => 'Primary pack',
        ]);
});

it('does not expose legacy packaging costing structure helpers', function () {
    $script = <<<'JS'
import fs from 'node:fs';

const state = {
  costingUnitsProduced: 12,
  costingSaveTimer: null,
  packagingCostRows: [],
  scheduleCostingSave() {},
  makeLocalPackagingRowId() {
    return 'row-1';
  },
};

const source = fs
  .readFileSync('resources/js/recipe-workbench/sections/costing-section.js', 'utf8')
  .replace(/^import[\s\S]*?;\n/gm, '')
  .replace('export function createCostingSection', 'function createCostingSection');

globalThis.createCostingSection = undefined;
eval(`${source}\nglobalThis.createCostingSection = createCostingSection;`);

Object.defineProperties(state, Object.getOwnPropertyDescriptors(createCostingSection({})));

console.log(JSON.stringify({
  hasAddPackagingCostRow: typeof state.addPackagingCostRow === 'function',
  hasRemovePackagingCostRow: typeof state.removePackagingCostRow === 'function',
  hasSaveAndAddToCosting: typeof state.savePackagingCatalogItemAndAddToCosting === 'function',
  hasUnusedPackagingCatalogItems: Object.prototype.hasOwnProperty.call(Object.getOwnPropertyDescriptors(createCostingSection({})), 'unusedPackagingCatalogItems'),
}));
JS;

    $process = Process::fromShellCommandline(
        'node --input-type=module -e '.escapeshellarg($script),
        base_path(),
    );

    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());

    $payload = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);

    expect($payload['hasAddPackagingCostRow'])->toBeFalse()
        ->and($payload['hasRemovePackagingCostRow'])->toBeFalse()
        ->and($payload['hasSaveAndAddToCosting'])->toBeFalse()
        ->and($payload['hasUnusedPackagingCatalogItems'])->toBeFalse();
});

it('does not load costing when the packaging tab is opened', function () {
    $script = <<<'JS'
import { createEditingSection } from './resources/js/recipe-workbench/editing.js';
import { draftSignature } from './resources/js/recipe-workbench/draft-signature.js';
import fs from 'node:fs';

const source = fs
  .readFileSync('resources/js/recipe-workbench/component.js', 'utf8')
  .replace(/^import[\s\S]*?;\n/gm, '')
  .replace('export function createRecipeWorkbench', 'function createRecipeWorkbench');

const stubs = `
const buildCategoryOptions = () => [];
const buildFattyAcidLabels = () => [];
const filterIngredientCatalog = (ingredients) => ingredients;
const getIngredientCategoryCode = () => '';
const buildIngredientFattyAcidRows = () => [];
const buildIngredientInspectorRows = () => [];
const getIngredientMonogram = () => '';
const getNormalizedIfraProductCategoryId = (value) => value;
const resolveIngredientTargetPhase = (ingredient, requestedPhase = null) => requestedPhase ?? ingredient.available_phases?.[0] ?? null;
const findSelectedIfraProductCategory = () => null;
const getTargetPhaseForCategory = () => null;
const buildSerializedDraft = () => ({});
const buildSerializedRow = () => ({});
const persistWorkbench = async () => {};
const refreshWorkbenchCalculationPreview = async () => {};
const refreshWorkbenchLabelingPreview = async () => {};
const buildDraftStateFromDraft = () => null;
const buildSnapshotStateFromSnapshot = () => null;
const humanizeText = (value) => value;
const productSizesFromPayload = (rows) => rows ?? [];
const createFormulaSection = () => ({
  addIngredient() {},
});
const createPackagingSection = () => ({});
const createCostingSection = () => ({
  initializeCostingState() {},
  ensureCostingLoaded() {
    this.ensureCostingLoadedCalls = (this.ensureCostingLoadedCalls ?? 0) + 1;
  },
  resetPackagingCatalogForm() {},
  reconcileCostingPrices() {},
});
const createPresentationSection = () => ({
  syncIngredientListVariantSelection() {},
});
const createVersionSection = () => ({});
`;

globalThis.window = {
  location: { hash: '' },
  addEventListener() {},
  removeEventListener() {},
};
globalThis.document = {
  addEventListener() {},
  removeEventListener() {},
};

eval(`${stubs}\n${source}\nglobalThis.createRecipeWorkbench = createRecipeWorkbench;`);

const watchers = {};
const workbench = globalThis.createRecipeWorkbench({
  phases: [{ key: 'saponified_oils', name: 'Saponified Oils' }],
  ingredients: [],
  recipe: { id: 5, current_version_id: 8 },
});

workbench.$watch = (key, callback) => {
  watchers[key] = callback;
};

workbench.init();
workbench.activeWorkbenchTab = 'packaging';
watchers.activeWorkbenchTab?.('packaging');

console.log(JSON.stringify({
  ensureCostingLoadedCalls: workbench.ensureCostingLoadedCalls ?? 0,
}));
JS;

    $process = Process::fromShellCommandline(
        'node --input-type=module -e '.escapeshellarg($script),
        base_path(),
    );

    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());

    $payload = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);

    expect($payload['ensureCostingLoadedCalls'])->toBe(0);
});

it('seeds the packaging catalog from the initial workbench payload', function () {
    $script = <<<'JS'
import { createEditingSection } from './resources/js/recipe-workbench/editing.js';
import fs from 'node:fs';

const source = fs
  .readFileSync('resources/js/recipe-workbench/component.js', 'utf8')
  .replace(/^import[\s\S]*?;\n/gm, '')
  .replace('export function createRecipeWorkbench', 'function createRecipeWorkbench');

const stubs = `
const buildCategoryOptions = () => [];
const buildFattyAcidLabels = () => [];
const filterIngredientCatalog = (ingredients) => ingredients;
const getIngredientCategoryCode = () => '';
const buildIngredientFattyAcidRows = () => [];
const buildIngredientInspectorRows = () => [];
const getIngredientMonogram = () => '';
const getNormalizedIfraProductCategoryId = (value) => value;
const resolveIngredientTargetPhase = (ingredient, requestedPhase = null) => requestedPhase ?? ingredient.available_phases?.[0] ?? null;
const findSelectedIfraProductCategory = () => null;
const getTargetPhaseForCategory = () => null;
const buildSerializedDraft = () => ({});
const buildSerializedRow = () => ({});
const persistWorkbench = async () => {};
const refreshWorkbenchCalculationPreview = async () => {};
const refreshWorkbenchLabelingPreview = async () => {};
const buildDraftStateFromDraft = () => null;
const buildSnapshotStateFromSnapshot = () => null;
const humanizeText = (value) => value;
const productSizesFromPayload = (rows) => rows ?? [];
const createFormulaSection = () => ({});
const createPackagingSection = () => ({});
const createCostingSection = () => ({
  initializeCostingState() {},
  ensureCostingLoaded() {},
  resetPackagingCatalogForm() {},
  reconcileCostingPrices() {},
});
const createPresentationSection = () => ({
  syncIngredientListVariantSelection() {},
});
const createVersionSection = () => ({});
`;

globalThis.window = { location: { hash: '' } };

eval(`${stubs}\n${source}\nglobalThis.createRecipeWorkbench = createRecipeWorkbench;`);

const workbench = globalThis.createRecipeWorkbench({
  phases: [],
  ingredients: [],
  packagingCatalog: [
    {
      id: 44,
      name: 'Amber Jar',
      unit_cost: 0.82,
      currency: 'EUR',
      notes: 'Reusable catalog item',
    },
  ],
  defaultCurrency: 'EUR',
});

console.log(JSON.stringify({
  packagingCatalogCount: workbench.packagingCatalog.length,
  firstPackagingItem: workbench.packagingCatalog[0] ?? null,
}));
JS;

    $process = Process::fromShellCommandline(
        'node --input-type=module -e '.escapeshellarg($script),
        base_path(),
    );

    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());

    $payload = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);

    expect($payload['packagingCatalogCount'])->toBe(1)
        ->and($payload['firstPackagingItem'])->toMatchArray([
            'id' => 44,
            'name' => 'Amber Jar',
            'unit_cost' => 0.82,
            'currency' => 'EUR',
            'notes' => 'Reusable catalog item',
        ]);
});

it('filters reusable combobox options by labels and descriptions', function () {
    $script = <<<'JS'
import fs from 'node:fs';

const source = fs
  .readFileSync('resources/js/search-combobox.js', 'utf8')
  .replace('export function createSearchCombobox', 'function createSearchCombobox');

globalThis.createSearchCombobox = undefined;
eval(`${source}\nglobalThis.createSearchCombobox = createSearchCombobox;`);

const state = createSearchCombobox({
  id: 'packaging',
  options: [
    { id: 1, label: 'Amber Jar', description: 'Glass' },
    { id: 2, label: 'Wrap Label', description: 'Paper band' },
    { id: 3, label: 'Lid', description: 'Jar closure' },
  ],
});
state.query = 'jar';

console.log(JSON.stringify({
  filteredIds: state.filteredOptions.map((item) => item.id),
}));
JS;

    $process = Process::fromShellCommandline(
        'node --input-type=module -e '.escapeshellarg($script),
        base_path(),
    );

    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());

    $payload = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);

    expect($payload['filteredIds'])->toBe([1, 3]);
});

it('includes the user packaging catalog on the rendered workbench component', function () {
    $user = User::factory()->create();
    ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);

    createPackagingItemForWorkspace([
        'user_id' => $user->id,
        'name' => 'Amber Jar',
        'material_code' => 'PK-JAR-250',
        'unit_cost' => 0.82,
        'currency' => 'EUR',
        'notes' => 'Reusable catalog item',
    ]);

    $this->actingAs($user);

    $component = app(RecipeWorkbench::class);
    $component->mount();

    $workbench = $component->render(app(RecipeWorkbenchService::class))->getData()['workbench'];

    expect($workbench['packagingCatalog'])->toHaveCount(1)
        ->and($workbench['packagingCatalog'][0])->toMatchArray([
            'name' => 'Amber Jar',
            'material_code' => 'PK-JAR-250',
            'unit_cost' => 0.82,
            'currency' => 'EUR',
            'notes' => 'Reusable catalog item',
        ]);
});

it('can save a packaging catalog item and add it to the packaging plan', function (): void {
    runRecipeWorkbenchScenario(<<<'JS'
workbench.openPackagingCatalogModal();
workbench.packagingCatalogForm = {
    id: null, name: 'Amber Jar', material_code: 'PK-JAR-250', unit_cost: 1.2345, currency: 'EUR', notes: 'For boxed bars',
};
workbench.$wire.savePackagingCatalogItem = async (payload) => ({
    ok: true, message: 'Packaging item saved.',
    packaging_catalog: [{ ...payload, id: 41 }], packaging_item: { ...payload, id: 41 },
});
await workbench.savePackagingCatalogItemAndAdd();
assert.equal(workbench.packagingCatalog.length, 1);
assert.equal(workbench.packagingCatalogStatus, 'success');
assert.equal(workbench.packagingCatalogMessage, 'Packaging item saved.');
assert.equal(workbench.packagingCatalogModalOpen, false);
const row = workbench.packagingPlanRows[0];
assert.equal(row.packaging_item_id, 41);
assert.equal(row.name, 'Amber Jar');
assert.equal(row.material_code, 'PK-JAR-250');
assert.equal(row.components_per_unit, 1);
assert.equal(row.notes, '');
assert.equal(workbench.packagingCostRows.length, 1);
assert.equal(workbench.packagingCostRows[0].quantity, 1);
assert.deepEqual(workbench.packagingCatalogForm, {
    id: null, name: '', material_code: '', unit_cost: '', currency: 'EUR', notes: '',
});
JS);
});

it('adds a saved catalog item to the packaging plan with one component per unit', function (): void {
    runRecipeWorkbenchScenario(<<<'JS'
workbench.addPackagingPlanRow({ id: 91, name: 'Soap box', unit_cost: 0.42 });
const row = workbench.packagingPlanRows[0];
assert.equal(row.packaging_item_id, 91);
assert.equal(row.name, 'Soap box');
assert.equal(row.components_per_unit, 1);
assert.equal(row.notes, '');
JS);
});

it('allows lipids to move between soap oils and additives', function () {
    $script = <<<'JS'
import { createEditingSection } from './resources/js/recipe-workbench/editing.js';
import fs from 'node:fs';

const source = fs
  .readFileSync('resources/js/recipe-workbench/component.js', 'utf8')
  .replace(/^import[\s\S]*?;\n/gm, '')
  .replace('export function createRecipeWorkbench', 'function createRecipeWorkbench');

const stubs = `
const buildCategoryOptions = () => [];
const buildFattyAcidLabels = () => [];
const filterIngredientCatalog = (ingredients) => ingredients;
const getIngredientCategoryCode = () => '';
const buildIngredientFattyAcidRows = () => [];
const buildIngredientInspectorRows = () => [];
const getIngredientMonogram = () => '';
const getNormalizedIfraProductCategoryId = (value) => value;
const resolveIngredientTargetPhase = (ingredient, requestedPhase = null) => requestedPhase ?? ingredient.available_phases?.[0] ?? null;
const findSelectedIfraProductCategory = () => null;
const getTargetPhaseForCategory = () => null;
const buildSerializedDraft = () => ({});
const buildSerializedRow = () => ({});
const persistWorkbench = async () => {};
const refreshWorkbenchCalculationPreview = async () => {};
const buildDraftStateFromDraft = () => null;
const buildSnapshotStateFromSnapshot = () => null;
const humanizeText = (value) => value;
const productSizesFromPayload = (rows) => rows ?? [];
const createFormulaSection = () => ({});
const createPackagingSection = () => ({});
const createCostingSection = () => ({});
const createPresentationSection = () => ({});
const createVersionSection = () => ({});
`;

globalThis.window = { location: { hash: '' } };

eval(`${stubs}\n${source}\nglobalThis.createRecipeWorkbench = createRecipeWorkbench;`);

const workbench = globalThis.createRecipeWorkbench({
  phases: [],
  ingredients: [
    {
      id: 1,
      name: 'Olive Oil',
      inci_name: 'OLEA EUROPAEA FRUIT OIL',
      category: 'lipids',
      available_phases: ['saponified_oils', 'additives'],
      can_add_to_saponified_oils: true,
      can_add_to_additives: true,
    },
  ],
});

workbench.phaseItems = {
  saponified_oils: [
    {
      id: 'oil-1',
      ingredient_id: 1,
      name: 'Olive Oil',
      category: 'lipids',
      available_phases: ['saponified_oils', 'additives'],
      can_add_to_saponified_oils: true,
      koh_sap_value: 0.188,
    },
  ],
  additives: [],
  fragrance: [],
};

const event = {
  preventDefault() {},
  dataTransfer: {
    effectAllowed: '',
    dropEffect: '',
    setData() {},
  },
};

workbench.beginRowDrag('saponified_oils', 'oil-1', event);

const canDropIntoAdditives = workbench.canDropRowInPhase('additives');

workbench.dropDraggedRow('additives', event);

console.log(JSON.stringify({
  canDropIntoAdditives,
  oilCount: workbench.phaseItems.saponified_oils.length,
  additiveCount: workbench.phaseItems.additives.length,
  additiveRowId: workbench.phaseItems.additives[0]?.id ?? null,
}));
JS;

    $process = Process::fromShellCommandline(
        'node --input-type=module -e '.escapeshellarg($script),
        base_path(),
    );

    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());

    $payload = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);

    expect($payload['canDropIntoAdditives'])->toBeTrue()
        ->and($payload['oilCount'])->toBe(0)
        ->and($payload['additiveCount'])->toBe(1)
        ->and($payload['additiveRowId'])->toBe('oil-1');
});

it('prevents additive-only carrier oils from moving into saponified oils', function () {
    $script = <<<'JS'
import { createEditingSection } from './resources/js/recipe-workbench/editing.js';
import fs from 'node:fs';
import assert from 'node:assert/strict';

const source = fs
  .readFileSync('resources/js/recipe-workbench/component.js', 'utf8')
  .replace(/^import[\s\S]*?;\n/gm, '')
  .replace('export function createRecipeWorkbench', 'function createRecipeWorkbench');

const stubs = `
const buildCategoryOptions = () => [];
const buildFattyAcidLabels = () => [];
const filterIngredientCatalog = (ingredients) => ingredients;
const getIngredientCategoryCode = () => '';
const buildIngredientFattyAcidRows = () => [];
const buildIngredientInspectorRows = () => [];
const getIngredientMonogram = () => '';
const getNormalizedIfraProductCategoryId = (value) => value;
const resolveIngredientTargetPhase = (ingredient, requestedPhase = null) => requestedPhase ?? ingredient.available_phases?.[0] ?? null;
const findSelectedIfraProductCategory = () => null;
const getTargetPhaseForCategory = () => null;
const buildSerializedDraft = () => ({});
const buildSerializedRow = () => ({});
const persistWorkbench = async () => {};
const refreshWorkbenchCalculationPreview = async () => {};
const buildDraftStateFromDraft = () => null;
const buildSnapshotStateFromSnapshot = () => null;
const humanizeText = (value) => value;
const productSizesFromPayload = (rows) => rows ?? [];
const createFormulaSection = () => ({});
const createPackagingSection = () => ({});
const createCostingSection = () => ({});
const createPresentationSection = () => ({});
const createVersionSection = () => ({});
`;

globalThis.window = { location: { hash: '' } };
globalThis.document = { getElementById: () => null };

eval(`${stubs}\n${source}\nglobalThis.createRecipeWorkbench = createRecipeWorkbench;`);

const additiveOnlyOil = {
  id: 2,
  name: 'Unsaponifiable Carrier',
  inci_name: 'UNSAPONIFIABLE CARRIER OIL',
  category: 'lipids',
  available_phases: ['additives'],
  can_add_to_saponified_oils: false,
  can_add_to_additives: true,
  koh_sap_value: null,
  naoh_sap_value: null,
};
const workbench = globalThis.createRecipeWorkbench({
  phases: [],
  ingredients: [additiveOnlyOil],
});

workbench.addIngredient(additiveOnlyOil, 'additives', false);

const additiveRow = workbench.phaseItems.additives[0];
const event = {
  preventDefault() {},
  dataTransfer: {
    effectAllowed: '',
    dropEffect: '',
    setData() {},
  },
};

workbench.beginRowDrag('additives', additiveRow.id, event);

workbench.allowPhaseDrop('additives', event, additiveRow.id);
assert.equal(workbench.dropTargetPhaseKey, 'additives');
const unchanged = JSON.stringify(workbench.phaseItems);
workbench.allowPhaseDrop('saponified_oils', event);
assert.equal(event.dataTransfer.dropEffect, 'none');
assert.equal(workbench.dropTargetPhaseKey, null);
assert.equal(workbench.dropTargetRowId, null);
assert.equal(JSON.stringify(workbench.phaseItems), unchanged);
const canDropIntoSaponifiedOils = workbench.canDropRowInPhase('saponified_oils');

workbench.dropDraggedRow('saponified_oils', event);

console.log(JSON.stringify({
  canDropIntoSaponifiedOils,
  copiedAvailablePhases: additiveRow.available_phases,
  copiedCanAddToSaponifiedOils: additiveRow.can_add_to_saponified_oils,
  oilCount: workbench.phaseItems.saponified_oils.length,
  additiveCount: workbench.phaseItems.additives.length,
}));
JS;

    $process = Process::fromShellCommandline(
        'node --input-type=module -e '.escapeshellarg($script),
        base_path(),
    );

    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());

    $payload = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);

    expect($payload['canDropIntoSaponifiedOils'])->toBeFalse()
        ->and($payload['copiedAvailablePhases'])->toBe(['additives'])
        ->and($payload['copiedCanAddToSaponifiedOils'])->toBeFalse()
        ->and($payload['oilCount'])->toBe(0)
        ->and($payload['additiveCount'])->toBe(1);
});

it('auto-scrolls the page near viewport edges while dragging formula rows', function () {
    $script = <<<'JS'
import { createEditingSection } from './resources/js/recipe-workbench/editing.js';
import fs from 'node:fs';
import assert from 'node:assert/strict';

const source = fs
  .readFileSync('resources/js/recipe-workbench/component.js', 'utf8')
  .replace(/^import[\s\S]*?;\n/gm, '')
  .replace('export function createRecipeWorkbench', 'function createRecipeWorkbench');

const stubs = `
const buildCategoryOptions = () => [];
const buildFattyAcidLabels = () => [];
const filterIngredientCatalog = (ingredients) => ingredients;
const getIngredientCategoryCode = () => '';
const buildIngredientFattyAcidRows = () => [];
const buildIngredientInspectorRows = () => [];
const getIngredientMonogram = () => '';
const getNormalizedIfraProductCategoryId = (value) => value;
const resolveIngredientTargetPhase = (ingredient, requestedPhase = null) => requestedPhase ?? ingredient.available_phases?.[0] ?? null;
const findSelectedIfraProductCategory = () => null;
const getTargetPhaseForCategory = () => null;
const buildSerializedDraft = () => ({});
const buildSerializedRow = () => ({});
const persistWorkbench = async () => {};
const refreshWorkbenchCalculationPreview = async () => {};
const buildDraftStateFromDraft = () => null;
const buildSnapshotStateFromSnapshot = () => null;
const humanizeText = (value) => value;
const productSizesFromPayload = (rows) => rows ?? [];
const createFormulaSection = () => ({});
const createPackagingSection = () => ({});
const createCostingSection = () => ({});
const createPresentationSection = () => ({});
const createVersionSection = () => ({});
`;

const scrollCalls = [];
const frames = new Map();
let nextFrame = 0;
const advance = (time) => { const [id, callback] = frames.entries().next().value; frames.delete(id); callback(time); };

globalThis.document = { documentElement: { clientHeight: 600 } };
globalThis.window = {
  innerHeight: 600,
  innerWidth: 900,
  location: { hash: '' },
  requestAnimationFrame(callback) { frames.set(++nextFrame, callback); return nextFrame; },
  cancelAnimationFrame(id) { frames.delete(id); },
  scrollBy(options) {
    scrollCalls.push(options);
  },
};

eval(`${stubs}\n${source}\nglobalThis.createRecipeWorkbench = createRecipeWorkbench;`);

const workbench = globalThis.createRecipeWorkbench({
  phases: [],
  ingredients: [],
});

workbench.autoScrollDuringRowDrag({ clientY: 590 });

workbench.beginRowDrag('saponified_oils', 'oil-1', {
  dataTransfer: {
    effectAllowed: '',
    setData() {},
  },
});

workbench.autoScrollDuringRowDrag({ clientY: 590 });
workbench.autoScrollDuringRowDrag({ clientY: 590 });
assert.equal(frames.size, 1);
advance(100);
assert.equal(scrollCalls.length, 0);
advance(116);
assert.ok(scrollCalls[0].top > 0 && scrollCalls[0].top <= 9.6);
workbench.autoScrollDuringRowDrag({ clientY: 10 });
advance(132);
assert.ok(scrollCalls[1].top < 0);
const staleMiddleCallback = frames.values().next().value;
workbench.autoScrollDuringRowDrag({ clientY: 300 });
assert.equal(frames.size, 0);
staleMiddleCallback(148);
assert.equal(frames.size, 0);
workbench.autoScrollDuringRowDrag({ clientY: 590 });
staleMiddleCallback(150);
assert.equal(frames.size, 1);
const staleEndedCallback = frames.values().next().value;
workbench.endRowDrag();
staleEndedCallback(164);
assert.equal(frames.size, 0);
assert.equal(scrollCalls.length, 2);
workbench.beginRowDrag('saponified_oils', 'oil-1', {});
workbench.autoScrollDuringRowDrag({ clientY: 590 });
const staleExitCallback = frames.values().next().value;
workbench.leaveRowDragDocument({ relatedTarget: {}, target: {}, clientX: 400, clientY: 300 });
assert.equal(workbench.draggedRowId, 'oil-1');
document.body = {};
workbench.leaveRowDragDocument({ relatedTarget: null, target: document.body, clientX: 400, clientY: 300 });
assert.equal(workbench.draggedRowId, 'oil-1');
workbench.leaveRowDragDocument({ relatedTarget: null, target: document.documentElement, clientX: 400, clientY: 300 });
assert.equal(workbench.draggedRowId, 'oil-1');
workbench.leaveRowDragDocument({ relatedTarget: null, target: {}, clientX: 400, clientY: -1 });
assert.equal(workbench.draggedRowId, null);
staleExitCallback(180);
assert.equal(frames.size, 0);
assert.equal(scrollCalls.length, 2);
workbench.autoScrollDuringRowDrag({ clientY: 590 });

workbench.phaseItems.saponified_oils = [
  { id: 'oil-1', ingredient_id: 1, percentage: 70, weight: 700 },
  { id: 'oil-2', ingredient_id: 2, percentage: 30, weight: 300 },
];
const beforeBlurRows = JSON.stringify(workbench.phaseItems);
const dropEvent = {
  clientY: 210,
  currentTarget: { getBoundingClientRect: () => ({ top: 200, height: 40 }) },
  preventDefault() {},
};
workbench.beginRowDrag('saponified_oils', 'oil-2', {});
workbench.autoScrollDuringRowDrag({ clientY: 590 });
workbench.allowPhaseDrop('saponified_oils', dropEvent, 'oil-1');
const staleBlurCallback = frames.values().next().value;
const workbenchView = fs.readFileSync('resources/views/livewire/dashboard/recipe-workbench.blade.php', 'utf8');
const blurHandler = workbenchView.match(/@blur\.window="([A-Za-z]+)\(\)"/)?.[1];
assert.ok(blurHandler, 'The window blur binding must invoke a workbench handler');
workbench[blurHandler]();
assert.equal(frames.size, 0);
assert.equal(workbench.draggedRowPhaseKey, 'saponified_oils');
assert.equal(workbench.draggedRowId, 'oil-2');
assert.equal(JSON.stringify(workbench.phaseItems), beforeBlurRows);
staleBlurCallback(196);
assert.equal(frames.size, 0);
assert.equal(scrollCalls.length, 2);
workbench.autoScrollDuringRowDrag({ clientY: 590 });
assert.equal(frames.size, 1);
workbench.dropDraggedRow('saponified_oils', dropEvent, 'oil-1');
assert.deepEqual(workbench.phaseItems.saponified_oils.map(row => row.id), ['oil-2', 'oil-1']);
assert.deepEqual(workbench.phaseItems.saponified_oils.map(row => [row.percentage, row.weight]), [[30, 300], [70, 700]]);
assert.equal(workbench.draggedRowId, null);
assert.equal(frames.size, 0);

console.log(JSON.stringify({
  calls: scrollCalls,
}));
JS;

    $process = Process::fromShellCommandline(
        'node --input-type=module -e '.escapeshellarg($script),
        base_path(),
    );

    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());

    $payload = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);

    expect($payload['calls'])->toHaveCount(2)
        ->and($payload['calls'][0]['top'])->toBeGreaterThan(0)
        ->and($payload['calls'][0]['behavior'])->toBe('auto')
        ->and($payload['calls'][1]['top'])->toBeLessThan(0)
        ->and($payload['calls'][1]['behavior'])->toBe('auto');
});

it('still allows reordering rows within the same phase', function () {
    $script = <<<'JS'
import { createEditingSection } from './resources/js/recipe-workbench/editing.js';
import fs from 'node:fs';

const source = fs
  .readFileSync('resources/js/recipe-workbench/component.js', 'utf8')
  .replace(/^import[\s\S]*?;\n/gm, '')
  .replace('export function createRecipeWorkbench', 'function createRecipeWorkbench');

const stubs = `
const buildCategoryOptions = () => [];
const buildFattyAcidLabels = () => [];
const filterIngredientCatalog = (ingredients) => ingredients;
const getIngredientCategoryCode = () => '';
const buildIngredientFattyAcidRows = () => [];
const buildIngredientInspectorRows = () => [];
const getIngredientMonogram = () => '';
const getNormalizedIfraProductCategoryId = (value) => value;
const resolveIngredientTargetPhase = (ingredient, requestedPhase = null) => requestedPhase ?? ingredient.available_phases?.[0] ?? null;
const findSelectedIfraProductCategory = () => null;
const getTargetPhaseForCategory = () => null;
const buildSerializedDraft = () => ({});
const buildSerializedRow = () => ({});
const persistWorkbench = async () => {};
const refreshWorkbenchCalculationPreview = async () => {};
const buildDraftStateFromDraft = () => null;
const buildSnapshotStateFromSnapshot = () => null;
const humanizeText = (value) => value;
const productSizesFromPayload = (rows) => rows ?? [];
const createFormulaSection = () => ({});
const createPackagingSection = () => ({});
const createCostingSection = () => ({});
const createPresentationSection = () => ({});
const createVersionSection = () => ({});
`;

globalThis.window = { location: { hash: '' } };

eval(`${stubs}\n${source}\nglobalThis.createRecipeWorkbench = createRecipeWorkbench;`);

const workbench = globalThis.createRecipeWorkbench({
  phases: [],
  ingredients: [
    { id: 1, available_phases: ['saponified_oils'], can_add_to_saponified_oils: true },
    { id: 2, available_phases: ['saponified_oils'], can_add_to_saponified_oils: true },
  ],
});

workbench.phaseItems = {
  saponified_oils: [
    { id: 'oil-1', ingredient_id: 1, name: 'Olive Oil' },
    { id: 'oil-2', ingredient_id: 2, name: 'Coconut Oil' },
  ],
  additives: [],
  fragrance: [],
};

const event = {
  preventDefault() {},
  dataTransfer: {
    effectAllowed: '',
    dropEffect: '',
    setData() {},
  },
};

workbench.beginRowDrag('saponified_oils', 'oil-1', event);
workbench.dropDraggedRow('saponified_oils', event);

console.log(JSON.stringify({
  oilIds: workbench.phaseItems.saponified_oils.map((row) => row.id),
}));
JS;

    $process = Process::fromShellCommandline(
        'node --input-type=module -e '.escapeshellarg($script),
        base_path(),
    );

    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());

    $payload = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);

    expect($payload['oilIds'])->toBe(['oil-2', 'oil-1']);
});

it('lists only eligible non-duplicate destinations for formula row menus', function () {
    $script = <<<'JS'
import { createEditingSection } from './resources/js/recipe-workbench/editing.js';
import assert from 'node:assert/strict';
import fs from 'node:fs';

const source = fs
  .readFileSync('resources/js/recipe-workbench/component.js', 'utf8')
  .replace(/^import[\s\S]*?;\n/gm, '')
  .replace('export function createRecipeWorkbench', 'function createRecipeWorkbench');

const stubs = `
const buildCategoryOptions = () => [];
const buildFattyAcidLabels = () => [];
const filterIngredientCatalog = (ingredients) => ingredients;
const getIngredientCategoryCode = () => '';
const buildIngredientFattyAcidRows = () => [];
const buildIngredientInspectorRows = () => [];
const getIngredientMonogram = () => '';
const getNormalizedIfraProductCategoryId = (value) => value;
const resolveIngredientTargetPhase = (ingredient, requestedPhase = null) => requestedPhase ?? ingredient.available_phases?.[0] ?? null;
const findSelectedIfraProductCategory = () => null;
const getTargetPhaseForCategory = () => null;
const buildSerializedDraft = () => ({});
const buildSerializedRow = () => ({});
const persistWorkbench = async () => {};
const refreshWorkbenchCalculationPreview = async () => {};
const refreshWorkbenchLabelingPreview = async () => {};
const buildDraftStateFromDraft = () => null;
const buildSnapshotStateFromSnapshot = () => null;
const humanizeText = (value) => value;
const productSizesFromPayload = (rows) => rows ?? [];
const resolveNumberLocale = () => 'en_US';
const convertMass = (value) => Number(value) || 0;
const copyText = async () => true;
const MASS_UNITS = ['g', 'kg', 'oz', 'lb'];
const createFormulaSection = () => ({});
const createPackagingSection = () => ({});
const createCostingSection = () => ({});
const createPresentationSection = () => ({});
const createVersionSection = () => ({});
`;

globalThis.window = {
  location: { hash: '' },
  localStorage: {
    getItem: () => null,
    setItem: () => {},
  },
};

eval(`${stubs}\n${source}\nglobalThis.createRecipeWorkbench = createRecipeWorkbench;`);

const cosmetic = globalThis.createRecipeWorkbench({
  productFamily: { slug: 'cosmetic' },
  phases: [
    { key: 'phase_a', name: 'Phase A' },
    { key: 'phase_b', name: 'Phase B' },
    { key: 'phase_c', name: 'Phase C' },
  ],
  ingredients: [],
});

const cosmeticRow = {
  id: 'cosmetic-water',
  ingredient_id: 1,
  name: 'Purified Water',
  category: 'liquids',
};

cosmetic.isCosmeticFormula = true;
cosmetic.phaseItems = {
  phase_a: [cosmeticRow],
  phase_b: [],
  phase_c: [],
};

assert.deepEqual(
  cosmetic.formulaRowMoveTargets('phase_a', cosmeticRow.id).map((phase) => phase.key),
  ['phase_b', 'phase_c'],
);

const soap = globalThis.createRecipeWorkbench({
  productFamily: { slug: 'soap' },
  phases: [
    { key: 'saponified_oils', name: 'Saponified oils' },
    { key: 'lye_water', name: 'Alkali solution' },
    { key: 'additives', name: 'Additives' },
    { key: 'fragrance', name: 'Fragrance and aromatics' },
  ],
  ingredients: [],
});

const eligibleOil = {
  id: 'eligible-oil',
  ingredient_id: 2,
  name: 'Olive Oil',
  category: 'lipids',
  available_phases: ['saponified_oils', 'additives'],
};

soap.phaseItems = {
  saponified_oils: [eligibleOil],
  lye_water: [],
  additives: [{ id: 'existing-additive', ingredient_id: 3, name: 'Vitamin E', category: 'other' }],
  fragrance: [],
};

assert.deepEqual(
  soap.formulaRowMoveTargets('saponified_oils', eligibleOil.id).map((phase) => phase.key),
  ['additives'],
);

soap.phaseItems.additives.push({
  id: 'duplicate-oil',
  ingredient_id: eligibleOil.ingredient_id,
  name: 'Olive Oil duplicate',
  category: 'lipids',
});

assert.deepEqual(
  soap.formulaRowMoveTargets('saponified_oils', eligibleOil.id).map((phase) => phase.key),
  [],
);

const trustedWax = {
  id: 'trusted-wax',
  ingredient_id: 4,
  name: 'Jojoba Oil',
  category: 'waxes',
  available_phases: ['saponified_oils', 'additives'],
};
const waxWithoutSoapChemistry = {
  id: 'plain-wax',
  ingredient_id: 5,
  name: 'Beeswax',
  category: 'waxes',
  available_phases: ['additives'],
};

soap.phaseItems = {
  saponified_oils: [trustedWax],
  lye_water: [],
  additives: [waxWithoutSoapChemistry],
  fragrance: [],
};

assert.deepEqual(
  soap.formulaRowMoveTargets('saponified_oils', trustedWax.id).map((phase) => phase.key),
  ['additives'],
);
assert.deepEqual(
  soap.formulaRowMoveTargets('additives', waxWithoutSoapChemistry.id).map((phase) => phase.key),
  [],
);

assert.equal(soap.moveFormulaRow('saponified_oils', trustedWax.id, 'additives', 0), true);
assert.deepEqual(
  soap.formulaRowMoveTargets('additives', trustedWax.id).map((phase) => phase.key),
  ['saponified_oils'],
);
JS;

    $process = Process::fromShellCommandline(
        'node --input-type=module -e '.escapeshellarg($script),
        base_path(),
    );

    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
});

it('moves cosmetic formula rows through the central row movement helpers', function () {
    $script = <<<'JS'
import { createEditingSection } from './resources/js/recipe-workbench/editing.js';
import assert from 'node:assert/strict';
import fs from 'node:fs';

const source = fs
  .readFileSync('resources/js/recipe-workbench/component.js', 'utf8')
  .replace(/^import[\s\S]*?;\n/gm, '')
  .replace('export function createRecipeWorkbench', 'function createRecipeWorkbench');

const stubs = `
const buildCategoryOptions = () => [];
const buildFattyAcidLabels = () => [];
const filterIngredientCatalog = (ingredients) => ingredients;
const getIngredientCategoryCode = () => '';
const buildIngredientFattyAcidRows = () => [];
const buildIngredientInspectorRows = () => [];
const getIngredientMonogram = () => '';
const getNormalizedIfraProductCategoryId = (value) => value;
const resolveIngredientTargetPhase = (ingredient, requestedPhase = null) => requestedPhase ?? ingredient.available_phases?.[0] ?? null;
const findSelectedIfraProductCategory = () => null;
const getTargetPhaseForCategory = () => null;
const buildSerializedDraft = () => ({});
const buildSerializedRow = () => ({});
const persistWorkbench = async () => {};
const refreshWorkbenchCalculationPreview = async () => {};
const refreshWorkbenchLabelingPreview = async () => {};
const buildDraftStateFromDraft = () => null;
const buildSnapshotStateFromSnapshot = () => null;
const humanizeText = (value) => value;
const productSizesFromPayload = (rows) => rows ?? [];
const createFormulaSection = () => ({});
const createPackagingSection = () => ({});
const createCostingSection = () => ({});
const createPresentationSection = () => ({});
const createVersionSection = () => ({});
`;

globalThis.window = { location: { hash: '' } };

eval(`${stubs}\n${source}\nglobalThis.createRecipeWorkbench = createRecipeWorkbench;`);

const workbench = globalThis.createRecipeWorkbench({
  phases: [
    { key: 'additives', name: 'Additives' },
    { key: 'fragrance', name: 'Fragrance' },
  ],
  ingredients: [],
});

workbench.isCosmeticFormula = true;
workbench.phaseItems = {
  additives: [
    { id: 'additive-a', ingredient_id: 1, name: 'A' },
    { id: 'additive-b', ingredient_id: 2, name: 'B' },
    { id: 'additive-c', ingredient_id: 3, name: 'C' },
  ],
  fragrance: [
    { id: 'fragrance-a', ingredient_id: 4, name: 'Fragrance A' },
    { id: 'fragrance-b', ingredient_id: 5, name: 'Fragrance B' },
  ],
};

const ids = (phaseKey) => workbench.phaseItems[phaseKey].map((row) => row.id);
const movedRow = workbench.phaseItems.additives[2];

workbench.moveFormulaRow('additives', movedRow.id, 'additives', 0);
assert.deepEqual(ids('additives'), ['additive-c', 'additive-a', 'additive-b']);

workbench.moveFormulaRow('additives', movedRow.id, 'fragrance', 1);
assert.deepEqual(ids('additives'), ['additive-a', 'additive-b']);
assert.deepEqual(ids('fragrance'), ['fragrance-a', 'additive-c', 'fragrance-b']);
assert.strictEqual(workbench.phaseItems.fragrance[1], movedRow);

const idsBeforeFirstBoundaryMove = ids('additives');
workbench.moveFormulaRowBy('additives', 'additive-a', 'up');
assert.deepEqual(ids('additives'), idsBeforeFirstBoundaryMove);

const idsBeforeLastBoundaryMove = ids('additives');
workbench.moveFormulaRowBy('additives', 'additive-b', 'down');
assert.deepEqual(ids('additives'), idsBeforeLastBoundaryMove);

const delegatedCalls = [];
const centralMove = workbench.moveFormulaRow.bind(workbench);
workbench.moveFormulaRow = (...args) => {
  delegatedCalls.push(args);

  return centralMove(...args);
};

const delegatedRow = workbench.phaseItems.additives[1];
workbench.moveFormulaRowToPhase('additives', delegatedRow.id, 'fragrance');

assert.deepEqual(delegatedCalls, [
  ['additives', delegatedRow.id, 'fragrance', 3],
]);
assert.deepEqual(ids('additives'), ['additive-a']);
assert.deepEqual(ids('fragrance'), ['fragrance-a', 'additive-c', 'fragrance-b', 'additive-b']);
assert.strictEqual(workbench.phaseItems.fragrance[3], delegatedRow);

console.log(JSON.stringify({
  additives: ids('additives'),
  fragrance: ids('fragrance'),
  delegatedCalls,
}));
JS;

    $process = Process::fromShellCommandline(
        'node --input-type=module -e '.escapeshellarg($script),
        base_path(),
    );

    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());

    $payload = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);

    expect($payload['additives'])->toBe(['additive-a'])
        ->and($payload['fragrance'])->toBe(['fragrance-a', 'additive-c', 'fragrance-b', 'additive-b'])
        ->and($payload['delegatedCalls'])->toBe([
            ['additives', 'additive-b', 'fragrance', 3],
        ]);
});

it('enforces soap row phase eligibility and duplicate safeguards during movement', function () {
    $script = <<<'JS'
import { createEditingSection } from './resources/js/recipe-workbench/editing.js';
import assert from 'node:assert/strict';
import fs from 'node:fs';

const source = fs
  .readFileSync('resources/js/recipe-workbench/component.js', 'utf8')
  .replace(/^import[\s\S]*?;\n/gm, '')
  .replace('export function createRecipeWorkbench', 'function createRecipeWorkbench');

const stubs = `
const buildCategoryOptions = () => [];
const buildFattyAcidLabels = () => [];
const filterIngredientCatalog = (ingredients) => ingredients;
const getIngredientCategoryCode = () => '';
const buildIngredientFattyAcidRows = () => [];
const buildIngredientInspectorRows = () => [];
const getIngredientMonogram = () => '';
const getNormalizedIfraProductCategoryId = (value) => value;
const resolveIngredientTargetPhase = (ingredient, requestedPhase = null) => requestedPhase ?? ingredient.available_phases?.[0] ?? null;
const findSelectedIfraProductCategory = () => null;
const getTargetPhaseForCategory = () => null;
const buildSerializedDraft = () => ({});
const buildSerializedRow = () => ({});
const persistWorkbench = async () => {};
const refreshWorkbenchCalculationPreview = async () => {};
const refreshWorkbenchLabelingPreview = async () => {};
const buildDraftStateFromDraft = () => null;
const buildSnapshotStateFromSnapshot = () => null;
const humanizeText = (value) => value;
const productSizesFromPayload = (rows) => rows ?? [];
const createFormulaSection = () => ({});
const createPackagingSection = () => ({});
const createCostingSection = () => ({});
const createPresentationSection = () => ({});
const createVersionSection = () => ({});
`;

globalThis.window = { location: { hash: '' } };

eval(`${stubs}\n${source}\nglobalThis.createRecipeWorkbench = createRecipeWorkbench;`);

const workbench = globalThis.createRecipeWorkbench({
  productFamily: { slug: 'soap' },
  phases: [
    { key: 'saponified_oils', name: 'Saponified Oils' },
    { key: 'additives', name: 'Additives' },
  ],
  ingredients: [],
});

workbench.phaseItems = {
  saponified_oils: [
    {
      id: 'eligible-oil',
      ingredient_id: 1,
      category: 'lipids',
      available_phases: ['saponified_oils', 'additives'],
    },
    {
      id: 'non-lipid',
      ingredient_id: 2,
      category: 'botanicals',
      available_phases: ['additives'],
    },
    {
      id: 'duplicate-oil',
      ingredient_id: 4,
      category: 'lipids',
      available_phases: ['saponified_oils', 'additives'],
    },
  ],
  additives: [
    {
      id: 'existing-additive',
      ingredient_id: 4,
      category: 'other',
      available_phases: ['additives'],
    },
    {
      id: 'oil-without-sap-eligibility',
      ingredient_id: 3,
      category: 'lipids',
      available_phases: ['additives'],
    },
  ],
};

const phaseSnapshot = () => ({
  saponified_oils: JSON.stringify(workbench.phaseItems.saponified_oils),
  additives: JSON.stringify(workbench.phaseItems.additives),
});

workbench.moveFormulaRow('saponified_oils', 'eligible-oil', 'additives', 1);

assert.deepEqual(
  workbench.phaseItems.saponified_oils.map((row) => row.id),
  ['non-lipid', 'duplicate-oil'],
);
assert.deepEqual(
  workbench.phaseItems.additives.map((row) => row.id),
  ['existing-additive', 'eligible-oil', 'oil-without-sap-eligibility'],
);

const beforeNonLipidMove = phaseSnapshot();
workbench.moveFormulaRow('saponified_oils', 'non-lipid', 'additives', 0);
assert.deepEqual(phaseSnapshot(), beforeNonLipidMove);

const beforeIneligibleLipidMove = phaseSnapshot();
workbench.moveFormulaRow('additives', 'oil-without-sap-eligibility', 'saponified_oils', 0);
assert.deepEqual(phaseSnapshot(), beforeIneligibleLipidMove);

const beforeDuplicateMove = phaseSnapshot();
workbench.moveFormulaRow('saponified_oils', 'duplicate-oil', 'additives', 0);
assert.deepEqual(phaseSnapshot(), beforeDuplicateMove);
JS;

    $process = Process::fromShellCommandline(
        'node --input-type=module -e '.escapeshellarg($script),
        base_path(),
    );

    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
});

it('delegates cosmetic drag and drop placement to the central row movement helper', function () {
    $script = <<<'JS'
import { createEditingSection } from './resources/js/recipe-workbench/editing.js';
import assert from 'node:assert/strict';
import fs from 'node:fs';

const source = fs
  .readFileSync('resources/js/recipe-workbench/component.js', 'utf8')
  .replace(/^import[\s\S]*?;\n/gm, '')
  .replace('export function createRecipeWorkbench', 'function createRecipeWorkbench');

const stubs = `
const buildCategoryOptions = () => [];
const buildFattyAcidLabels = () => [];
const filterIngredientCatalog = (ingredients) => ingredients;
const getIngredientCategoryCode = () => '';
const buildIngredientFattyAcidRows = () => [];
const buildIngredientInspectorRows = () => [];
const getIngredientMonogram = () => '';
const getNormalizedIfraProductCategoryId = (value) => value;
const resolveIngredientTargetPhase = (ingredient, requestedPhase = null) => requestedPhase ?? ingredient.available_phases?.[0] ?? null;
const findSelectedIfraProductCategory = () => null;
const getTargetPhaseForCategory = () => null;
const buildSerializedDraft = () => ({});
const buildSerializedRow = () => ({});
const persistWorkbench = async () => {};
const refreshWorkbenchCalculationPreview = async () => {};
const refreshWorkbenchLabelingPreview = async () => {};
const buildDraftStateFromDraft = () => null;
const buildSnapshotStateFromSnapshot = () => null;
const humanizeText = (value) => value;
const productSizesFromPayload = (rows) => rows ?? [];
const resolveNumberLocale = () => 'en_US';
const convertMass = (value) => Number(value) || 0;
const copyText = async () => true;
const MASS_UNITS = ['g', 'kg', 'oz', 'lb'];
const createFormulaSection = () => ({});
const createPackagingSection = () => ({});
const createCostingSection = () => ({});
const createPresentationSection = () => ({});
const createVersionSection = () => ({});
`;

globalThis.window = {
  innerHeight: 600,
  location: { hash: '' },
};

eval(`${stubs}\n${source}\nglobalThis.createRecipeWorkbench = createRecipeWorkbench;`);

const workbench = globalThis.createRecipeWorkbench({
  productFamily: { slug: 'cosmetic' },
  phases: [
    { key: 'phase_a', name: 'Phase A' },
    { key: 'phase_b', name: 'Phase B' },
  ],
  ingredients: [
    {
      id: 1,
      name: 'Purified Water',
      inci_name: 'AQUA',
      category: 'liquids',
      available_phases: ['phase_a', 'phase_b'],
    },
    {
      id: 2,
      name: 'Jojoba Oil',
      inci_name: 'SIMMONDSIA CHINENSIS SEED OIL',
      category: 'lipids',
      available_phases: ['phase_a', 'phase_b'],
    },
    {
      id: 3,
      name: 'Glycerin',
      inci_name: 'GLYCERIN',
      category: 'humectants',
      available_phases: ['phase_a', 'phase_b'],
    },
    {
      id: 4,
      name: 'Vitamin E',
      inci_name: 'TOCOPHEROL',
      category: 'actives',
      available_phases: ['phase_a', 'phase_b'],
    },
  ],
});

workbench.isCosmeticFormula = true;

workbench.phaseItems = {
  phase_a: [
    {
      id: 'phase-a-water',
      ingredient_id: 1,
      name: 'Purified Water',
      inci_name: 'AQUA',
      category: 'liquids',
      available_phases: ['phase_a', 'phase_b'],
      percentage: 60,
      weight: 60,
      note: '',
    },
    {
      id: 'phase-a-oil',
      ingredient_id: 2,
      name: 'Jojoba Oil',
      inci_name: 'SIMMONDSIA CHINENSIS SEED OIL',
      category: 'lipids',
      available_phases: ['phase_a', 'phase_b'],
      percentage: 25,
      weight: 25,
      note: 'Warm with Phase A.',
    },
    {
      id: 'phase-a-glycerin',
      ingredient_id: 3,
      name: 'Glycerin',
      inci_name: 'GLYCERIN',
      category: 'humectants',
      available_phases: ['phase_a', 'phase_b'],
      percentage: 10,
      weight: 10,
      note: '',
    },
  ],
  phase_b: [
    {
      id: 'phase-b-vitamin-e',
      ingredient_id: 4,
      name: 'Vitamin E',
      inci_name: 'TOCOPHEROL',
      category: 'actives',
      available_phases: ['phase_a', 'phase_b'],
      percentage: 5,
      weight: 5,
      note: 'Add below 40°C.',
    },
    {
      id: 'phase-b-preservative',
      ingredient_id: 5,
      name: 'Preservative',
      inci_name: 'PRESERVATIVE',
      category: 'preservatives',
      available_phases: ['phase_a', 'phase_b'],
      percentage: 0.8,
      weight: 0.8,
      note: '',
    },
  ],
};

const rowIds = (phaseKey) => workbench.phaseItems[phaseKey].map((row) => row.id);
const delegatedCalls = [];
const realMoveFormulaRow = workbench.moveFormulaRow;

workbench.moveFormulaRow = (...args) => {
  delegatedCalls.push(args);

  return realMoveFormulaRow?.apply(workbench, args);
};

const eventFor = (clientY, targetRow) => ({
  clientY,
  currentTarget: {
    getBoundingClientRect: () => ({ top: 200, height: 40 }),
  },
  preventDefault() {},
  dataTransfer: {
    effectAllowed: '',
    dropEffect: '',
    setData() {},
  },
  targetRow,
});

const previewRow = { getBoundingClientRect: () => ({ left: 20, top: 200, width: 500, height: 40 }) };
let preview;
let transferPayload;
const previewEvent = eventFor(500);
previewEvent.clientX = -10;
previewEvent.currentTarget.closest = selector => { assert.equal(selector, '[data-workbench-row-id]'); return previewRow; };
previewEvent.dataTransfer.setDragImage = (...args) => { preview = args; };
previewEvent.dataTransfer.setData = (...args) => { transferPayload = args; };
workbench.beginRowDrag('phase_a', 'phase-a-oil', previewEvent);
assert.deepEqual(preview, [previewRow, 0, 40]);
assert.deepEqual(transferPayload, ['text/plain', 'phase_a:phase-a-oil']);
assert.equal(previewEvent.dataTransfer.effectAllowed, 'move');
workbench.endRowDrag();

const existingTargetRows = workbench.phaseItems.phase_b;
workbench.phaseItems.phase_b = [{ id: 'b1' }, { id: 'b2' }, { id: 'b3' }];
assert.equal(workbench.resolvedDropTargetRowId('phase_b', eventFor(210), 'b1'), 'b1');
assert.equal(workbench.resolvedDropTargetRowId('phase_b', eventFor(230), 'b1'), 'b2');
assert.equal(workbench.resolvedDropTargetRowId('phase_b', eventFor(230), 'b2'), 'b3');
assert.equal(workbench.resolvedDropTargetRowId('phase_b', eventFor(230), 'b3'), null);
workbench.phaseItems.phase_b = existingTargetRows;

const beforeTargetEvent = eventFor(210, 'phase-b-preservative');
workbench.beginRowDrag('phase_a', 'phase-a-oil', beforeTargetEvent);
workbench.allowPhaseDrop('phase_b', beforeTargetEvent, 'phase-b-preservative');
workbench.dropDraggedRow('phase_b', beforeTargetEvent, 'phase-b-preservative');

assert.deepEqual(rowIds('phase_a'), ['phase-a-water', 'phase-a-glycerin']);
assert.deepEqual(rowIds('phase_b'), ['phase-b-vitamin-e', 'phase-a-oil', 'phase-b-preservative']);
assert.strictEqual(workbench.draggedRowPhaseKey, null);
assert.strictEqual(workbench.draggedRowId, null);
assert.strictEqual(workbench.dropTargetPhaseKey, null);
assert.strictEqual(workbench.dropTargetRowId, null);

const phaseEndEvent = eventFor(250, 'phase-b-preservative');
workbench.beginRowDrag('phase_a', 'phase-a-glycerin', phaseEndEvent);
workbench.allowPhaseDrop('phase_b', phaseEndEvent, 'phase-b-preservative');
workbench.dropDraggedRow('phase_b', phaseEndEvent, 'phase-b-preservative');

assert.deepEqual(delegatedCalls, [
  ['phase_a', 'phase-a-oil', 'phase_b', 1],
  ['phase_a', 'phase-a-glycerin', 'phase_b', 3],
]);
assert.deepEqual(rowIds('phase_a'), ['phase-a-water']);
assert.deepEqual(rowIds('phase_b'), [
  'phase-b-vitamin-e',
  'phase-a-oil',
  'phase-b-preservative',
  'phase-a-glycerin',
]);
assert.strictEqual(workbench.draggedRowPhaseKey, null);
assert.strictEqual(workbench.draggedRowId, null);
assert.strictEqual(workbench.dropTargetPhaseKey, null);
assert.strictEqual(workbench.dropTargetRowId, null);

const preservedOil = { ...workbench.phaseItems.phase_b.find(row => row.id === 'phase-a-oil') };
const drop = (rowId, targetRowId, y = 210) => {
  const event = eventFor(y);
  workbench.beginRowDrag('phase_b', rowId, event);
  assert.equal(workbench.dropTargetPhaseKey, null);
  workbench.dropDraggedRow('phase_b', event, targetRowId);
};
drop('phase-a-glycerin', 'phase-b-vitamin-e');
assert.deepEqual(rowIds('phase_b'), ['phase-a-glycerin', 'phase-b-vitamin-e', 'phase-a-oil', 'phase-b-preservative']);
drop('phase-a-glycerin', 'phase-a-oil', 230);
assert.deepEqual(rowIds('phase_b'), ['phase-b-vitamin-e', 'phase-a-oil', 'phase-a-glycerin', 'phase-b-preservative']);
const unchanged = JSON.stringify(workbench.phaseItems);
drop('phase-a-oil', 'phase-a-oil');
drop('phase-a-oil', 'phase-a-glycerin');
assert.equal(JSON.stringify(workbench.phaseItems), unchanged);
assert.deepEqual(workbench.phaseItems.phase_b.find(row => row.id === 'phase-a-oil'), preservedOil);
workbench.phaseItems.phase_a.push({ ...preservedOil, id: 'duplicate-oil' });
const duplicateState = JSON.stringify(workbench.phaseItems);
workbench.beginRowDrag('phase_b', 'phase-a-oil', eventFor(210));
const validEvent = eventFor(210);
workbench.allowPhaseDrop('phase_b', validEvent, 'phase-b-preservative');
const child = {};
validEvent.currentTarget.contains = target => target === child;
workbench.leaveRowDropTarget({ currentTarget: validEvent.currentTarget, relatedTarget: child });
assert.equal(workbench.dropTargetPhaseKey, 'phase_b');
const newerEvent = eventFor(210);
workbench.allowPhaseDrop('phase_b', newerEvent, 'phase-b-vitamin-e');
workbench.leaveRowDropTarget({ currentTarget: validEvent.currentTarget, relatedTarget: null });
assert.equal(workbench.dropTargetRowId, 'phase-b-vitamin-e');
workbench.leaveRowDropTarget({ currentTarget: newerEvent.currentTarget, relatedTarget: null });
assert.equal(workbench.dropTargetPhaseKey, null);
const invalidEvent = eventFor(210);
workbench.allowPhaseDrop('phase_a', invalidEvent);
assert.equal(invalidEvent.dataTransfer.dropEffect, 'none');
assert.equal(workbench.dropTargetPhaseKey, null);
assert.equal(workbench.dropTargetRowId, null);
workbench.dropDraggedRow('phase_a', invalidEvent);
assert.equal(JSON.stringify(workbench.phaseItems), duplicateState);
assert.equal(workbench.draggedRowId, null);
const ticks = [];
const animations = [];
let reduceMotion = false;
window.matchMedia = () => ({ matches: reduceMotion });
workbench.$nextTick = callback => ticks.push(callback);
const renderedRows = () => workbench.phaseItems.phase_b.map(row => ({
  dataset: { workbenchRowId: row.id },
  animate(keyframes, options) {
    const animation = { rowId: row.id, keyframes, options, cancelled: false, cancel() { this.cancelled = true; } };
    animations.push(animation);
    return animation;
  },
}));
const root = { closest: () => root, querySelectorAll(selector) { assert.equal(selector, '[data-workbench-row-id]'); return renderedRows(); } };
workbench.$el = root;
drop('phase-b-preservative', 'phase-b-vitamin-e');
workbench.endRowDrag();
assert.equal(animations.length, 0);
ticks.shift()();
assert.equal(animations.length, 1);
assert.equal(animations[0].rowId, 'phase-b-preservative');
assert.deepEqual(animations[0].keyframes, [{ transform: 'translateY(-4px)', opacity: 0.75 }, { transform: 'translateY(0)', opacity: 1 }]);
assert.equal(animations[0].options.duration, 260);
assert.equal(animations[0].options.easing, 'cubic-bezier(0.25, 1, 0.5, 1)');
drop('phase-b-preservative', 'phase-b-vitamin-e');
assert.equal(animations[0].cancelled, true);
assert.equal(ticks.length, 0);
drop('phase-b-preservative', null);
assert.equal(ticks.length, 1);
workbench.beginRowDrag('phase_b', 'phase-a-oil', eventFor(210));
ticks.shift()();
assert.equal(animations.length, 1);
workbench.endRowDrag();
reduceMotion = true;
drop('phase-a-oil', null);
assert.equal(ticks.length, 0);
reduceMotion = false;
drop('phase-a-oil', 'phase-b-vitamin-e');
reduceMotion = true;
ticks.shift()();
assert.equal(animations.length, 1);
reduceMotion = false;
workbench.phaseItems.phase_a.push({ ...preservedOil, id: 'duplicate-oil-again' });
workbench.beginRowDrag('phase_b', 'phase-a-oil', eventFor(210));
workbench.dropDraggedRow('phase_a', eventFor(210));
assert.equal(ticks.length, 0);
workbench.phaseItems.phase_a.pop();
// Menu movement never queues native-drop feedback.
workbench.moveFormulaRowBy('phase_b', 'phase-a-oil', 'down');
assert.equal(ticks.length, 0);
drop('phase-a-oil', 'phase-b-vitamin-e');
workbench.removeUnsavedChangesGuard = () => {};
workbench.destroyEditingProtection = () => {};
workbench.destroy();
ticks.shift()();
assert.equal(animations.length, 1);

// Restore the original result for the PHP-facing contract below.
workbench.phaseItems.phase_a.pop();
workbench.phaseItems.phase_b = ['phase-b-vitamin-e', 'phase-a-oil', 'phase-b-preservative', 'phase-a-glycerin'].map(id => workbench.phaseItems.phase_b.find(row => row.id === id));
delegatedCalls.splice(2);

console.log(JSON.stringify({
  delegatedCalls,
  phaseA: rowIds('phase_a'),
  phaseB: rowIds('phase_b'),
  dragState: {
    draggedRowPhaseKey: workbench.draggedRowPhaseKey,
    draggedRowId: workbench.draggedRowId,
    dropTargetPhaseKey: workbench.dropTargetPhaseKey,
    dropTargetRowId: workbench.dropTargetRowId,
  },
}));
JS;

    $process = Process::fromShellCommandline(
        'node --input-type=module -e '.escapeshellarg($script),
        base_path(),
    );

    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());

    $payload = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);

    expect($payload['delegatedCalls'])->toBe([
        ['phase_a', 'phase-a-oil', 'phase_b', 1],
        ['phase_a', 'phase-a-glycerin', 'phase_b', 3],
    ])
        ->and($payload['phaseA'])->toBe(['phase-a-water'])
        ->and($payload['phaseB'])->toBe([
            'phase-b-vitamin-e',
            'phase-a-oil',
            'phase-b-preservative',
            'phase-a-glycerin',
        ])
        ->and($payload['dragState'])->toBe([
            'draggedRowPhaseKey' => null,
            'draggedRowId' => null,
            'dropTargetPhaseKey' => null,
            'dropTargetRowId' => null,
        ]);
});

it('restores removed formula rows once and confirms cosmetic phase removals', function () {
    $script = <<<'JS'
import { createEditingSection } from './resources/js/recipe-workbench/editing.js';
import assert from 'node:assert/strict';
import fs from 'node:fs';

const formulaSource = fs
  .readFileSync('resources/js/recipe-workbench/sections/formula-section.js', 'utf8')
  .replace(/^import[\s\S]*?;\n/gm, '')
  .replace('export function createFormulaSection', 'function createFormulaSection');

const componentSource = fs
  .readFileSync('resources/js/recipe-workbench/component.js', 'utf8')
  .replace(/^import[\s\S]*?;\n/gm, '')
  .replace('export function createRecipeWorkbench', 'function createRecipeWorkbench');

const stubs = `
const buildCategoryOptions = () => [];
const buildFattyAcidLabels = () => [];
const filterIngredientCatalog = (ingredients) => ingredients;
const getIngredientCategoryCode = () => '';
const buildIngredientFattyAcidRows = () => [];
const buildIngredientInspectorRows = () => [];
const getIngredientMonogram = () => '';
const getNormalizedIfraProductCategoryId = (value) => value;
const resolveIngredientTargetPhase = (ingredient, requestedPhase = null) => requestedPhase ?? ingredient.available_phases?.[0] ?? null;
const findSelectedIfraProductCategory = () => null;
const getTargetPhaseForCategory = () => null;
const buildSerializedDraft = () => ({});
const buildSerializedRow = () => ({});
const persistWorkbench = async () => {};
const refreshWorkbenchCalculationPreview = async () => {};
const buildDraftStateFromDraft = () => null;
const buildSnapshotStateFromSnapshot = () => null;
const humanizeText = (value) => value;
const productSizesFromPayload = (rows) => rows ?? [];
const resolveNumberLocale = () => 'en_US';
const convertMass = (value) => Number(value) || 0;
const copyText = async () => true;
const MASS_UNITS = ['g', 'kg', 'oz', 'lb'];
const buildAverageFattyAcidProfile = () => ({});
const calculateCuredBatchWeight = () => 0;
const calculateFinalBatchWeight = () => 0;
const buildLyeBreakdown = () => ({});
const getOilPercentageTotal = () => 0;
const calculateRowWeight = () => 0;
const calculateSumPercentages = () => 0;
const calculateTotalAdditionPercentage = () => 0;
const calculateTotalFormulaPercentage = () => 0;
const buildFormulaPercentagesFromWeights = () => {};
const calculateTotalLyeToWeigh = () => 0;
const buildOilPercentagesFromWeights = () => {};
const calculatePercentageFromWeight = () => 0;
const clampPercentageValue = (value) => value;
const formatNumber = (value) => String(value);
const ensureNonNegativeNumber = (value) => Number(value) || 0;
const coerceNumber = (value) => Number(value) || 0;
const parseDecimal = (value) => Number(value) || 0;
const roundNumberTo = (value) => value;
const chooseMassDisplayDecimals = () => 2;
const createPackagingSection = () => ({});
const createCostingSection = () => ({});
const createPresentationSection = () => ({});
const createVersionSection = () => ({});
`;

globalThis.window = {
  location: { hash: '' },
  localStorage: {
    getItem: () => null,
    setItem: () => {},
  },
};
globalThis.document = {
  addEventListener() {},
  removeEventListener() {},
};

eval(`${stubs}\n${formulaSource}\n${componentSource}\nglobalThis.createRecipeWorkbench = createRecipeWorkbench;`);

const translations = {
  header: { new_cosmetic: 'New cosmetic product' },
  messages: { ingredient_removed: 'Translated ingredient removed: :ingredient' },
};

const workbench = globalThis.createRecipeWorkbench({
  productFamily: { slug: 'cosmetic' },
  phases: [
    { key: 'phase_a', name: 'Phase A' },
    { key: 'phase_b', name: 'Phase B' },
  ],
  ingredients: [],
  translations,
});

workbench.$nextTick = (callback) => callback();

const phaseARows = [
  {
    id: 'phase-a-water',
    ingredient_id: 101,
    name: 'Purified Water',
    inci_name: 'AQUA',
    category: 'liquids',
    percentage: 70,
    weight: 70,
    note: 'Heat to 70°C.',
  },
  {
    id: 'phase-a-oil',
    ingredient_id: 102,
    name: 'Jojoba Oil',
    inci_name: 'SIMMONDSIA CHINENSIS SEED OIL',
    category: 'lipids',
    percentage: 20,
    weight: 20,
    note: 'Warm with Phase A.',
  },
];
const phaseBRows = [
  {
    id: 'phase-b-preservative',
    ingredient_id: 201,
    name: 'Preservative',
    inci_name: 'PRESERVATIVE',
    category: 'preservatives',
    percentage: 1,
    weight: 1,
    note: '',
  },
  {
    id: 'phase-b-fragrance',
    ingredient_id: 202,
    name: 'Fragrance',
    inci_name: 'FRAGRANCE',
    category: 'fragrance',
    percentage: 4,
    weight: 4,
    note: 'Add below 40°C.',
  },
  {
    id: 'phase-b-vitamin',
    ingredient_id: 203,
    name: 'Vitamin E',
    inci_name: 'TOCOPHEROL',
    category: 'actives',
    percentage: 5,
    weight: 5,
    note: '',
  },
];

workbench.phaseItems = {
  phase_a: phaseARows,
  phase_b: phaseBRows,
};

const firstRemovedRow = phaseARows[1];
workbench.removeFormulaRowWithUndo('phase_a', firstRemovedRow.id);

assert.deepEqual(workbench.phaseItems.phase_a, [phaseARows[0]]);
assert.deepEqual(Object.keys(workbench.removedFormulaRowUndo), [
  'phaseKey',
  'row',
  'index',
  'message',
]);
assert.strictEqual(workbench.removedFormulaRowUndo.row, firstRemovedRow);
assert.deepEqual(workbench.removedFormulaRowUndo, {
  phaseKey: 'phase_a',
  row: firstRemovedRow,
  index: 1,
  message: 'Translated ingredient removed: Jojoba Oil',
});
assert.deepEqual(JSON.parse(JSON.stringify(workbench.removedFormulaRowUndo)), {
  phaseKey: 'phase_a',
  row: firstRemovedRow,
  index: 1,
  message: 'Translated ingredient removed: Jojoba Oil',
});

const secondRemovedRow = phaseBRows[1];
workbench.removeFormulaRowWithUndo('phase_b', secondRemovedRow.id);

assert.deepEqual(workbench.phaseItems.phase_b, [phaseBRows[0], phaseBRows[2]]);
assert.strictEqual(workbench.removedFormulaRowUndo.row, secondRemovedRow);
assert.deepEqual(workbench.removedFormulaRowUndo, {
  phaseKey: 'phase_b',
  row: secondRemovedRow,
  index: 1,
  message: 'Translated ingredient removed: Fragrance',
});

workbench.undoFormulaRowRemoval();

assert.deepEqual(workbench.phaseItems.phase_b, phaseBRows);
assert.strictEqual(workbench.phaseItems.phase_b[1], secondRemovedRow);
assert.strictEqual(workbench.removedFormulaRowUndo, null);

const phaseAAfterUndo = JSON.stringify(workbench.phaseItems.phase_a);
const phaseBAfterUndo = JSON.stringify(workbench.phaseItems.phase_b);
workbench.undoFormulaRowRemoval();
assert.equal(JSON.stringify(workbench.phaseItems.phase_a), phaseAAfterUndo);
assert.equal(JSON.stringify(workbench.phaseItems.phase_b), phaseBAfterUndo);
assert.strictEqual(workbench.removedFormulaRowUndo, null);

const conflictRemovedRow = phaseARows[0];
workbench.removeFormulaRowWithUndo('phase_a', conflictRemovedRow.id);
const duplicateRow = {
  id: 'phase-a-water-duplicate',
  ingredient_id: conflictRemovedRow.ingredient_id,
  name: 'Purified Water (duplicate)',
  inci_name: 'AQUA',
  category: 'liquids',
  percentage: 70,
  weight: 70,
  note: '',
};
workbench.phaseItems.phase_a.push(duplicateRow);

workbench.undoFormulaRowRemoval();

assert.deepEqual(workbench.phaseItems.phase_a, [duplicateRow]);
assert.strictEqual(workbench.phaseItems.phase_a[0], duplicateRow);
assert.deepEqual(workbench.phaseItems.phase_b, phaseBRows);
assert.strictEqual(workbench.removedFormulaRowUndo, null);

workbench.phaseItems = {
  phase_a: phaseARows,
  phase_b: phaseBRows,
};
workbench.phaseOrder = [
  { key: 'phase_a', name: 'Phase A' },
  { key: 'phase_b', name: 'Phase B' },
];

const phaseOrderBeforeCancel = JSON.stringify(workbench.phaseOrder);
const phaseItemsBeforeCancel = JSON.stringify(workbench.phaseItems);
let cancelTriggerFocusCount = 0;
const cancelTrigger = { focus() { cancelTriggerFocusCount += 1; } };

workbench.requestCosmeticPhaseRemoval('phase_a', cancelTrigger);

assert.deepEqual(workbench.pendingCosmeticPhaseRemoval, {
  phaseKey: 'phase_a',
  phaseName: 'Phase A',
  rowCount: 2,
});
assert.strictEqual(workbench.pendingCosmeticPhaseRemovalTrigger, cancelTrigger);
assert.equal(Object.hasOwn(workbench.pendingCosmeticPhaseRemoval, 'trigger'), false);
assert.deepEqual(JSON.parse(JSON.stringify(workbench.pendingCosmeticPhaseRemoval)), {
  phaseKey: 'phase_a',
  phaseName: 'Phase A',
  rowCount: 2,
});

workbench.cancelCosmeticPhaseRemoval();

assert.strictEqual(workbench.pendingCosmeticPhaseRemoval, null);
assert.strictEqual(workbench.pendingCosmeticPhaseRemovalTrigger, null);
assert.equal(cancelTriggerFocusCount, 1);
assert.equal(JSON.stringify(workbench.phaseOrder), phaseOrderBeforeCancel);
assert.equal(JSON.stringify(workbench.phaseItems), phaseItemsBeforeCancel);

const untouchedPhaseB = workbench.phaseItems.phase_b;
const confirmTrigger = { focus() {} };
workbench.requestCosmeticPhaseRemoval('phase_a', confirmTrigger);
workbench.confirmCosmeticPhaseRemoval();

assert.deepEqual(workbench.phaseOrder, [{ key: 'phase_b', name: 'Phase B' }]);
assert.equal(Object.hasOwn(workbench.phaseItems, 'phase_a'), false);
assert.strictEqual(workbench.phaseItems.phase_b, untouchedPhaseB);
assert.deepEqual(workbench.phaseItems.phase_b, phaseBRows);
assert.strictEqual(workbench.pendingCosmeticPhaseRemoval, null);
assert.strictEqual(workbench.pendingCosmeticPhaseRemovalTrigger, null);

const finalPhaseOrder = JSON.stringify(workbench.phaseOrder);
const finalPhaseItems = JSON.stringify(workbench.phaseItems);
const finalTrigger = { focus() {} };
workbench.requestCosmeticPhaseRemoval('phase_b', finalTrigger);

assert.strictEqual(workbench.pendingCosmeticPhaseRemoval, null);
assert.strictEqual(workbench.pendingCosmeticPhaseRemovalTrigger, null);
assert.equal(JSON.stringify(workbench.phaseOrder), finalPhaseOrder);
assert.equal(JSON.stringify(workbench.phaseItems), finalPhaseItems);

console.log(JSON.stringify({
  removedFormulaRowUndo: workbench.removedFormulaRowUndo,
  pendingCosmeticPhaseRemoval: workbench.pendingCosmeticPhaseRemoval,
  pendingCosmeticPhaseRemovalTrigger: workbench.pendingCosmeticPhaseRemovalTrigger,
  phaseOrder: workbench.phaseOrder,
  phaseItems: workbench.phaseItems,
}));
JS;

    $process = Process::fromShellCommandline(
        'node --input-type=module -e '.escapeshellarg($script),
        base_path(),
    );

    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
});

it('only schedules the soap calculation preview when reaction-core rows change', function () {
    $script = <<<'JS'
import { createEditingSection } from './resources/js/recipe-workbench/editing.js';
import fs from 'node:fs';

const source = fs
  .readFileSync('resources/js/recipe-workbench/component.js', 'utf8')
  .replace(/^import[\s\S]*?;\n/gm, '')
  .replace('export function createRecipeWorkbench', 'function createRecipeWorkbench');

const stubs = `
const buildCategoryOptions = () => [];
const buildFattyAcidLabels = () => [];
const filterIngredientCatalog = (ingredients) => ingredients;
const getIngredientCategoryCode = () => '';
const buildIngredientFattyAcidRows = () => [];
const buildIngredientInspectorRows = () => [];
const getIngredientMonogram = () => '';
const getNormalizedIfraProductCategoryId = (value) => value;
const resolveIngredientTargetPhase = (ingredient, requestedPhase = null) => requestedPhase ?? ingredient.available_phases?.[0] ?? null;
const findSelectedIfraProductCategory = () => null;
const getTargetPhaseForCategory = () => null;
const buildSerializedDraft = () => ({});
const buildSerializedRow = () => ({});
const persistWorkbench = async () => {};
const refreshWorkbenchCalculationPreview = async () => {};
const buildDraftStateFromDraft = () => null;
const buildSnapshotStateFromSnapshot = () => null;
const humanizeText = (value) => value;
const productSizesFromPayload = (rows) => rows ?? [];
const createFormulaSection = () => ({});
const createPackagingSection = () => ({});
const createCostingSection = () => ({});
const createPresentationSection = () => ({});
const createVersionSection = () => ({});
`;

globalThis.window = { location: { hash: '' } };

eval(`${stubs}\n${source}\nglobalThis.createRecipeWorkbench = createRecipeWorkbench;`);

const workbench = globalThis.createRecipeWorkbench({
  phases: [],
  ingredients: [],
});

workbench.phaseItems = {
  saponified_oils: [
    { id: 'oil-1', ingredient_id: 1, percentage: 100 },
  ],
  additives: [],
  fragrance: [],
};

let calculationSchedules = 0;
let labelingSchedules = 0;

workbench.scheduleCalculationPreview = () => {
  calculationSchedules += 1;
};

workbench.scheduleLabelingPreview = () => {
  labelingSchedules += 1;
};

workbench.lastCalculationPhaseSignature = workbench.currentCalculationPhaseSignature();
workbench.phaseItems.fragrance.push({ id: 'frag-1', ingredient_id: 9, percentage: 2 });
workbench.schedulePhaseItemPreviews();

console.log(JSON.stringify({
  calculationSchedules,
  labelingSchedules,
}));
JS;

    $process = Process::fromShellCommandline(
        'node --input-type=module -e '.escapeshellarg($script),
        base_path(),
    );

    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());

    $payload = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);

    expect($payload['calculationSchedules'])->toBe(0)
        ->and($payload['labelingSchedules'])->toBe(1);
});

it('uses the calculation response for labeling when reaction-core rows change', function () {
    $script = <<<'JS'
import { createEditingSection } from './resources/js/recipe-workbench/editing.js';
import fs from 'node:fs';

const source = fs
  .readFileSync('resources/js/recipe-workbench/component.js', 'utf8')
  .replace(/^import[\s\S]*?;\n/gm, '')
  .replace('export function createRecipeWorkbench', 'function createRecipeWorkbench');

const stubs = `
const buildCategoryOptions = () => [];
const buildFattyAcidLabels = () => [];
const filterIngredientCatalog = (ingredients) => ingredients;
const getIngredientCategoryCode = () => '';
const buildIngredientFattyAcidRows = () => [];
const buildIngredientInspectorRows = () => [];
const getIngredientMonogram = () => '';
const getNormalizedIfraProductCategoryId = (value) => value;
const resolveIngredientTargetPhase = (ingredient, requestedPhase = null) => requestedPhase ?? ingredient.available_phases?.[0] ?? null;
const findSelectedIfraProductCategory = () => null;
const getTargetPhaseForCategory = () => null;
const buildSerializedDraft = () => ({});
const buildSerializedRow = () => ({});
const persistWorkbench = async () => {};
const refreshWorkbenchCalculationPreview = async () => {};
const buildDraftStateFromDraft = () => null;
const buildSnapshotStateFromSnapshot = () => null;
const humanizeText = (value) => value;
const productSizesFromPayload = (rows) => rows ?? [];
const createFormulaSection = () => ({});
const createPackagingSection = () => ({});
const createCostingSection = () => ({});
const createPresentationSection = () => ({});
const createVersionSection = () => ({});
`;

globalThis.window = { location: { hash: '' } };

eval(`${stubs}\n${source}\nglobalThis.createRecipeWorkbench = createRecipeWorkbench;`);

const workbench = globalThis.createRecipeWorkbench({
  phases: [],
  ingredients: [],
});

workbench.phaseItems = {
  saponified_oils: [
    { id: 'oil-1', ingredient_id: 1, percentage: 100 },
  ],
  additives: [],
  fragrance: [],
};

let calculationSchedules = 0;
let labelingSchedules = 0;

workbench.scheduleCalculationPreview = () => {
  calculationSchedules += 1;
};

workbench.scheduleLabelingPreview = () => {
  labelingSchedules += 1;
};

workbench.lastCalculationPhaseSignature = workbench.currentCalculationPhaseSignature();
workbench.phaseItems.saponified_oils[0].percentage = 85;
workbench.schedulePhaseItemPreviews();

console.log(JSON.stringify({
  calculationSchedules,
  labelingSchedules,
}));
JS;

    $process = Process::fromShellCommandline(
        'node --input-type=module -e '.escapeshellarg($script),
        base_path(),
    );

    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());

    $payload = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);

    expect($payload['calculationSchedules'])->toBe(1)
        ->and($payload['labelingSchedules'])->toBe(0);
});

it('coalesces overlapping calculation and labeling preview timers', function () {
    $script = <<<'JS'
import { createEditingSection } from './resources/js/recipe-workbench/editing.js';
import fs from 'node:fs';

const source = fs
  .readFileSync('resources/js/recipe-workbench/component.js', 'utf8')
  .replace(/^import[\s\S]*?;\n/gm, '')
  .replace('export function createRecipeWorkbench', 'function createRecipeWorkbench');

const stubs = `
const buildCategoryOptions = () => [];
const buildFattyAcidLabels = () => [];
const filterIngredientCatalog = (ingredients) => ingredients;
const getIngredientCategoryCode = () => '';
const buildIngredientFattyAcidRows = () => [];
const buildIngredientInspectorRows = () => [];
const getIngredientMonogram = () => '';
const getNormalizedIfraProductCategoryId = (value) => value;
const resolveIngredientTargetPhase = () => null;
const findSelectedIfraProductCategory = () => null;
const getTargetPhaseForCategory = () => null;
const buildSerializedDraft = () => ({});
const buildSerializedRow = () => ({});
const persistWorkbench = async () => {};
const refreshWorkbenchCalculationPreview = async (workbench) => {
  workbench.calculationRequests += 1;
  workbench.isPreviewingCalculation = false;
  workbench.calculationPreviewTimer = null;
};
const refreshWorkbenchLabelingPreview = async (workbench) => {
  workbench.labelingRequests += 1;
  workbench.labelingPreviewTimer = null;
};
const buildDraftStateFromDraft = () => null;
const buildSnapshotStateFromSnapshot = () => null;
const humanizeText = (value) => value;
const productSizesFromPayload = (rows) => rows ?? [];
const createFormulaSection = () => ({});
const createPackagingSection = () => ({});
const createCostingSection = () => ({});
const createPresentationSection = () => ({});
const createVersionSection = () => ({});
`;

globalThis.window = { location: { hash: '' } };

let nextTimerId = 1;
const timers = new Map();
globalThis.setTimeout = (callback) => {
  const timerId = nextTimerId++;
  timers.set(timerId, callback);

  return timerId;
};
globalThis.clearTimeout = (timerId) => timers.delete(timerId);

eval(`${stubs}\n${source}\nglobalThis.createRecipeWorkbench = createRecipeWorkbench;`);

const workbench = globalThis.createRecipeWorkbench({ phases: [], ingredients: [] });
workbench.calculationRequests = 0;
workbench.labelingRequests = 0;

workbench.scheduleLabelingPreview();
workbench.scheduleCalculationPreview();
workbench.scheduleLabelingPreview();

const pendingTimerCount = timers.size;
const [runPendingTimer] = timers.values();
await runPendingTimer();
timers.clear();

workbench.isPreviewingCalculation = true;
workbench.scheduleLabelingPreview();
const timersDuringCalculationRequest = timers.size;
const calculationQueuedDuringCalculation = workbench.calculationPreviewPending;

workbench.isPreviewingCalculation = false;
workbench.releasePendingPreview();
const timersAfterCalculationRequest = timers.size;
const [runQueuedCalculationTimer] = timers.values();
await runQueuedCalculationTimer();

console.log(JSON.stringify({
  pendingTimerCount,
  calculationRequests: workbench.calculationRequests,
  labelingRequests: workbench.labelingRequests,
  timersDuringCalculationRequest,
  calculationQueuedDuringCalculation,
  timersAfterCalculationRequest,
}));
JS;

    $process = Process::fromShellCommandline(
        'node --input-type=module -e '.escapeshellarg($script),
        base_path(),
    );

    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());

    $payload = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);

    expect($payload)->toMatchArray([
        'pendingTimerCount' => 1,
        'calculationRequests' => 2,
        'labelingRequests' => 0,
        'timersDuringCalculationRequest' => 0,
        'calculationQueuedDuringCalculation' => true,
        'timersAfterCalculationRequest' => 1,
    ]);
});

it('keeps the save-only packaging success message visible after closing the modal', function () {
    $script = <<<'JS'
import fs from 'node:fs';

const state = {
  costingCurrency: 'EUR',
  packagingCatalog: [],
  packagingCostRows: [],
  packagingCatalogStatus: null,
  packagingCatalogMessage: '',
  packagingCatalogForm: {
    id: null,
    name: 'Amber Jar',
    unit_cost: 1.2345,
    currency: 'EUR',
    notes: 'For boxed bars',
  },
  hasSavedRecipe: true,
  costingSaveTimer: null,
  scheduleCostingSave() {},
  makeLocalPackagingRowId() {
    return `row-${this.packagingCostRows.length + 1}`;
  },
  resetPackagingCatalogForm() {
    this.packagingCatalogForm = {
      id: null,
      name: '',
      unit_cost: '',
      currency: this.costingCurrency ?? 'EUR',
      notes: '',
    };
  },
  $wire: {
    async savePackagingCatalogItem(payload) {
      return {
        ok: true,
        message: 'Packaging item saved.',
        packaging_catalog: [
          {
            id: 41,
            name: payload.name,
            unit_cost: payload.unit_cost,
            currency: payload.currency,
            notes: payload.notes,
          },
        ],
        packaging_item: {
          id: 41,
          name: payload.name,
          unit_cost: payload.unit_cost,
          currency: payload.currency,
          notes: payload.notes,
        },
      };
    },
  },
};

const bridgeSource = fs
  .readFileSync('resources/js/recipe-workbench/bridge.js', 'utf8')
  .replace(/^import[\s\S]*?;\n/gm, '')
  .replace(/export (async )?function /g, '$1function ');

const costingSource = fs
  .readFileSync('resources/js/recipe-workbench/sections/costing-section.js', 'utf8')
  .replace(/^import[\s\S]*?;\n/gm, '')
  .replace('export function createCostingSection', 'function createCostingSection');

globalThis.persistPackagingCatalogItem = undefined;
globalThis.persistCosting = async () => {};
globalThis.createCostingSection = undefined;
eval(`${bridgeSource}\nglobalThis.persistPackagingCatalogItem = persistPackagingCatalogItem;`);
eval(`const persistCosting = globalThis.persistCosting;\n${costingSource}\nglobalThis.createCostingSection = createCostingSection;`);

Object.defineProperties(state, Object.getOwnPropertyDescriptors(createCostingSection({})));

await state.savePackagingCatalogItemOnly();

console.log(JSON.stringify({
  packagingCatalogCount: state.packagingCatalog.length,
  packagingCatalogStatus: state.packagingCatalogStatus,
  packagingCatalogMessage: state.packagingCatalogMessage,
  packagingCatalogModalOpen: state.packagingCatalogModalOpen,
  form: state.packagingCatalogForm,
}));
JS;

    $process = Process::fromShellCommandline(
        'node --input-type=module -e '.escapeshellarg($script),
        base_path(),
    );

    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());

    $payload = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);

    expect($payload['packagingCatalogCount'])->toBe(1)
        ->and($payload['packagingCatalogStatus'])->toBe('success')
        ->and($payload['packagingCatalogMessage'])->toBe('Packaging item saved.')
        ->and($payload['packagingCatalogModalOpen'])->toBeFalse()
        ->and($payload['form'])->toMatchArray([
            'id' => null,
            'name' => '',
            'unit_cost' => '',
            'currency' => 'EUR',
            'notes' => '',
        ]);
});

it('localizes soap costing phase labels while preserving cosmetic phase names', function () {
    $script = <<<'JS'
import fs from 'node:fs';

globalThis.rowWeightForOilWeight = () => 100;
globalThis.nonNegativeNumber = (value) => Number(value) || 0;
globalThis.number = (value) => Number(value) || 0;
globalThis.parseDecimalInput = (value) => Number(value) || 0;
globalThis.roundTo = (value) => value;
globalThis.formatDecimalInput = (value) => String(value);
globalThis.persistCosting = async () => {};
globalThis.persistPackagingCatalogItem = async () => null;

const costingSource = fs
  .readFileSync('resources/js/recipe-workbench/sections/costing-section.js', 'utf8')
  .replace(/^import[\s\S]*?;\n/gm, '')
  .replace('export function createCostingSection', 'function createCostingSection');

eval(`${costingSource}\nglobalThis.createCostingSection = createCostingSection;`);

function costingState({ isCosmeticFormula, phaseKey, phaseName }) {
  const state = {
    isCosmeticFormula,
    phaseOrder: [{ key: phaseKey, name: phaseName }],
    phaseItems: {
      [phaseKey]: [{ id: 1, ingredient_id: 2, name: 'Olive Oil', percentage: 100 }],
    },
    oilWeight: 100,
    oilUnit: 'g',
    costingOilWeight: 100,
    costingOilUnit: 'g',
    costingPriceByRowId: {},
    ingredientForRow() {
      return null;
    },
    t(path) {
      return {
        'costing.phases.saponification': 'Localized saponification',
        'costing.phases.additions': 'Localized additions',
        'costing.phases.fragrance': 'Localized fragrance',
      }[path] ?? path;
    },
  };

  Object.defineProperties(state, Object.getOwnPropertyDescriptors(createCostingSection({})));

  return state.costingFormulaRows[0].phaseLabel;
}

console.log(JSON.stringify({
  soap: costingState({
    isCosmeticFormula: false,
    phaseKey: 'saponified_oils',
    phaseName: 'Saponified Oils',
  }),
  cosmetic: costingState({
    isCosmeticFormula: true,
    phaseKey: 'additives',
    phaseName: 'Cool Down Additions',
  }),
}));
JS;

    $process = Process::fromShellCommandline(
        'node --input-type=module -e '.escapeshellarg($script),
        base_path(),
    );

    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());

    $payload = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);

    expect($payload)->toBe([
        'soap' => 'Localized saponification',
        'cosmetic' => 'Cool Down Additions',
    ]);
});

it('preserves a legacy recipe featured image when saving through the media-library form', function () {
    Storage::fake('local');

    config([
        'media.recipe_disk' => 'local',
        'media.recipe_visibility' => 'private',
    ]);

    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $recipe = Recipe::factory()->create([
        'product_family_id' => $soapFamily->id,
        'owner_id' => $user->id,
        'featured_image_path' => 'recipes/featured-images/original.webp',
        'featured_image_original_name' => 'Original recipe portrait.webp',
    ]);

    Storage::disk('local')->put('recipes/featured-images/original.webp', 'old-image');

    $this->actingAs($user);

    Livewire::test(RecipeWorkbench::class, ['recipe' => $recipe])
        ->call('beginEditing', (string) Str::uuid())
        ->set('data.description', '<p>Presentation only.</p>')
        ->set('data.manufacturing_instructions', '<p>Manufacturing only.</p>')
        ->call('saveRecipeContent')
        ->assertSet('recipeContentStatus', 'success');

    expect(Storage::disk('local')->exists('recipes/featured-images/original.webp'))->toBeTrue()
        ->and($recipe->fresh()->featured_image_path)->toBe('recipes/featured-images/original.webp')
        ->and((string) $recipe->fresh()->featured_image_original_name)->toBe('Original recipe portrait.webp');
});

it('keeps a shared rich content attachment when it is moved between recipe editors in one save', function () {
    Storage::fake('local');

    config([
        'media.recipe_disk' => 'local',
        'media.recipe_visibility' => 'private',
    ]);

    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $sharedAttachment = 'recipes/rich-content/shared.webp';
    $sharedHtml = '<p><img data-id="'.$sharedAttachment.'" src="/storage/'.$sharedAttachment.'"></p>';

    $recipe = Recipe::factory()->create([
        'product_family_id' => $soapFamily->id,
        'owner_id' => $user->id,
        'description' => '<p>Presentation intro.</p>',
        'manufacturing_instructions' => $sharedHtml,
    ]);

    Storage::disk('local')->put($sharedAttachment, 'shared-image');

    $this->actingAs($user);

    Livewire::test(RecipeWorkbench::class, ['recipe' => $recipe])
        ->call('beginEditing', (string) Str::uuid())
        ->set('data.description', $sharedHtml)
        ->set('data.manufacturing_instructions', '<p>Step 1: Warm the oils.</p>')
        ->call('saveRecipeContent')
        ->assertSet('recipeContentStatus', 'success');

    expect(Storage::disk('local')->exists($sharedAttachment))->toBeTrue()
        ->and($recipe->fresh()->description)->toContain($sharedAttachment)
        ->and($recipe->fresh()->manufacturing_instructions)->not->toContain($sharedAttachment);
})->skip('Inline recipe images were replaced by reusable Media Library selections.');

it('keeps comparison snapshots aligned with the version payload and backend calculation', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeCarrierOilIngredient();

    IngredientSapProfile::factory()->create([
        'ingredient_id' => $ingredient->id,
        'koh_sap_value' => 0.188,
    ]);

    $service = app(RecipeWorkbenchService::class);
    $draftVersion = $service->save(
        $user,
        $soapFamily,
        workbenchSoapDraftPayload($ingredient, name: 'Comparison Draft'),
    );

    $recipe = Recipe::withoutGlobalScopes()->findOrFail($draftVersion->recipe_id);

    $service->saveAsNewVersion(
        $user,
        $soapFamily,
        workbenchSoapDraftPayload($ingredient, name: 'Comparison Baseline'),
        $recipe,
    );

    $publishedVersion = RecipeVersion::withoutGlobalScopes()
        ->where('recipe_id', $recipe->id)
        ->where('is_current', false)
        ->latest('version_number')
        ->firstOrFail();

    $expectedSnapshot = $service->versionSnapshot($recipe, $publishedVersion->id);

    $this->actingAs($user);

    $component = app(RecipeWorkbench::class);
    $component->recipeId = $recipe->id;
    $component->mount($recipe);
    $component->beginEditing((string) Str::uuid());

    $result = $component->comparisonVersion(
        $publishedVersion->id,
        $service,
    );

    expect($result['ok'])->toBeTrue()
        ->and($result['snapshot'])->toEqual($expectedSnapshot);
});

it('loads saved versions with the same snapshot contract used for comparison', function () {
    $user = User::factory()->create();
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);
    $ingredient = makeCarrierOilIngredient();

    IngredientSapProfile::factory()->create([
        'ingredient_id' => $ingredient->id,
        'koh_sap_value' => 0.188,
    ]);

    $service = app(RecipeWorkbenchService::class);
    $draftVersion = $service->save(
        $user,
        $soapFamily,
        workbenchSoapDraftPayload($ingredient, name: 'Workbench Draft'),
    );

    $recipe = Recipe::withoutGlobalScopes()->findOrFail($draftVersion->recipe_id);

    $service->saveAsNewVersion(
        $user,
        $soapFamily,
        workbenchSoapDraftPayload($ingredient, name: 'Opened Baseline'),
        $recipe,
    );

    $publishedVersion = RecipeVersion::withoutGlobalScopes()
        ->where('recipe_id', $recipe->id)
        ->where('is_current', false)
        ->latest('version_number')
        ->firstOrFail();

    $expectedSnapshot = $service->versionSnapshot($recipe, $publishedVersion->id);

    $this->actingAs($user);

    $component = app(RecipeWorkbench::class);
    $component->recipeId = $recipe->id;
    $component->mount($recipe);
    $component->beginEditing((string) Str::uuid());

    $result = $component->loadVersion(
        $publishedVersion->id,
        $service,
    );

    expect($result['ok'])->toBeTrue()
        ->and($result['snapshot'])->toEqual($expectedSnapshot)
        ->and($result['message'])->toContain('Saved version loaded');
});

it('returns no soap calculation preview for blend-only formulas', function () {
    ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);

    $ingredient = makeCarrierOilIngredient();

    IngredientSapProfile::factory()->create([
        'ingredient_id' => $ingredient->id,
        'koh_sap_value' => 0.188,
    ]);

    $component = app(RecipeWorkbench::class);
    $component->mount();

    $draft = workbenchSoapDraftPayload($ingredient, oilWeight: 1000);
    $draft['manufacturing_mode'] = 'blend_only';

    $result = $component->previewCalculation(
        $draft,
        app(RecipeWorkbenchService::class),
    );

    expect($result['ok'])->toBeTrue()
        ->and($result['calculation'])->toBeNull();
});

it('exposes workbench phase options for saponifiable oils, additive-only oils, and aromatics', function () {
    ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);

    $trustedCarrierIngredient = Ingredient::factory()->create([
        'category' => IngredientCategory::Lipids,
        'is_soap_saponification_trusted' => true,
        'is_active' => true,
    ]);
    $trustedCarrierIngredient->sapProfile()->create(['koh_sap_value' => 0.188]);

    $customCarrierIngredient = Ingredient::factory()->create([
        'category' => IngredientCategory::Lipids,
        'display_name' => 'Custom Fig Oil',
        'is_soap_saponification_trusted' => false,
        'is_active' => true,
    ]);

    $fragranceIngredient = Ingredient::factory()->create([
        'category' => IngredientCategory::AromaticMaterials,
        'display_name' => 'Rose Accord',
        'requires_aromatic_compliance' => true,
        'is_active' => true,
    ]);

    $component = app(RecipeWorkbench::class);
    $component->mount();

    $workbench = $component->render(app(RecipeWorkbenchService::class))->getData()['workbench'];
    $ingredients = collect($workbench['ingredients'])->keyBy('id');

    expect($ingredients)->toHaveKeys([
        $trustedCarrierIngredient->id,
        $customCarrierIngredient->id,
        $fragranceIngredient->id,
    ])
        ->and($ingredients[$trustedCarrierIngredient->id]['available_phases'])->toBe(['saponified_oils', 'additives'])
        ->and($ingredients[$trustedCarrierIngredient->id]['default_phase'])->toBe('saponified_oils')
        ->and($ingredients[$customCarrierIngredient->id]['available_phases'])->toBe(['additives'])
        ->and($ingredients[$customCarrierIngredient->id]['default_phase'])->toBe('additives')
        ->and($ingredients[$fragranceIngredient->id]['available_phases'])->toBe(['fragrance'])
        ->and($ingredients[$fragranceIngredient->id]['needs_compliance'])->toBeTrue();
});

it('orders IFRA categories naturally and exposes the Product Type suggestion', function () {
    $soapFamily = ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);

    $category10A = IfraProductCategory::factory()->create([
        'code' => '10A',
        'short_name' => 'Household hand contact',
        'is_active' => true,
    ]);
    $category9 = IfraProductCategory::factory()->create([
        'code' => '9',
        'short_name' => 'Soap / shower gel / rinse-off',
        'is_active' => true,
    ]);
    $category2 = IfraProductCategory::factory()->create([
        'code' => '2',
        'short_name' => 'Deodorants / axillae',
        'is_active' => true,
    ]);
    $productType = ProductType::factory()->create(['product_family_id' => $soapFamily->id]);
    $alternateProductType = ProductType::factory()->create(['product_family_id' => $soapFamily->id]);
    $alternateProductType->productFamilies()->sync([$soapFamily->id]);
    $amendment = IfraAmendment::factory()->create([
        'code' => '51',
        'notification_date' => '2023-06-30',
    ]);
    ProductTypeIfraCategory::factory()->create([
        'product_type_id' => $productType->id,
        'ifra_amendment_id' => $amendment->id,
        'ifra_product_category_id' => $category9->id,
        'is_default' => true,
    ]);
    ProductTypeIfraCategory::factory()->create([
        'product_type_id' => $alternateProductType->id,
        'ifra_amendment_id' => $amendment->id,
        'ifra_product_category_id' => $category2->id,
        'is_default' => true,
    ]);

    $component = app(RecipeWorkbench::class);
    $component->mount(productFamilySlug: $soapFamily->slug, productTypeSlug: $productType->slug);

    $workbench = $component->render(app(RecipeWorkbenchService::class))->getData()['workbench'];

    $alternateGuidance = $component->productTypeIfraGuidance(
        $alternateProductType->id,
        app(ProductTypeIfraOptionsBuilder::class),
    );

    expect(collect($workbench['ifraProductCategories'])->pluck('code')->all())
        ->toBe(['2', '9', '10A'])
        ->and($workbench['defaultIfraProductCategoryId'])->toBe($category9->id)
        ->and($workbench['ifraGuidance']['amendment']['code'])->toBe('51')
        ->and($alternateGuidance['ok'])->toBeTrue()
        ->and($alternateGuidance['guidance']['default_category_id'])
        ->toBe($category2->id);
});

it('keeps formula table controls stepped and visually aligned', function () {
    $reactionCore = view('livewire.dashboard.partials.recipe-workbench.reaction-core')->render();
    $postReaction = view('livewire.dashboard.partials.recipe-workbench.post-reaction')->render();

    expect($reactionCore)
        ->toContain('grid-cols-[2.75rem_minmax(0,1.8fr)_8.5rem_8.5rem_2.75rem]')
        ->toContain('type="text" inputmode="decimal"')
        ->toContain('row.percentage = format(clampPercentage($event.target.value), 2)')
        ->toContain('formatPercentageTotal(totalOilPercentage())')
        ->toContain("oilPercentageIsBalanced ? 'bg-[var(--color-field-muted)] text-[var(--color-ink-strong)]'")
        ->toContain('syncFormattedInput($el, row.percentage, 2)')
        ->toContain('oilWeightDecimals(rowWeight(row))')
        ->not->toContain(':value="format(rowWeight(row), 1)"')
        ->and($postReaction)
        ->toContain('grid-cols-[2.75rem_minmax(0,1.8fr)_8.5rem_8.5rem_2.75rem]')
        ->toContain('type="text" inputmode="decimal"')
        ->toContain('row.percentage = format(clampPercentage($event.target.value), 2)')
        ->toContain('syncFormattedInput($el, row.percentage, 2)')
        ->not->toContain(':value="format(rowWeight(row), 3)"');
});

it('keeps packaging catalog controls below the intro in a horizontal row', function () {
    $packagingTab = view('livewire.dashboard.partials.recipe-workbench.packaging-tab')->render();

    expect($packagingTab)
        ->toContain('max-w-3xl text-sm text-[var(--color-ink-soft)]')
        ->toContain('flex flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-center')
        ->toContain('sm:w-72')
        ->toContain('sm:min-w-72')
        ->not->toContain('lg:flex-row lg:items-start lg:justify-between');
});

it('keeps formula visual states distinct and softly selected', function () {
    $reactionCore = view('livewire.dashboard.partials.recipe-workbench.reaction-core')->render();
    $formulaAnalysis = view('livewire.dashboard.partials.recipe-workbench.formula-analysis')->render();
    $ingredientBrowser = view('livewire.dashboard.partials.recipe-workbench.ingredient-browser')->render();
    $fattyAcidProfile = view('livewire.dashboard.partials.recipe-workbench.fatty-acid-profile')->render();
    $navigation = view('livewire.dashboard.partials.recipe-workbench.navigation')->render();
    $appStylesSource = file_get_contents(resource_path('css/app.css'));

    expect($reactionCore)
        ->toContain('data-formula-balance-status')
        ->toContain('class="numeric font-semibold" x-text="`${formatPercentageTotal(totalOilPercentage())}%`"')
        ->not->toContain('numeric rounded-full bg-white')
        ->and($formulaAnalysis)
        ->toContain('border-r border-b px-4 py-3 text-sm')
        ->and($ingredientBrowser)
        ->toContain('max-h-[18rem] space-y-0.5 overflow-y-auto px-2 py-2 md:max-h-[22rem] lg:max-h-[24rem] xl:max-h-[600px]')
        ->and($fattyAcidProfile)
        ->toContain('flex min-w-0 items-center justify-between gap-3 rounded-lg bg-[var(--color-field)] px-3 py-2 text-xs')
        ->toContain('min-w-0 flex-1 truncate text-[var(--color-ink-strong)]')
        ->and($navigation)
        ->toContain('sk-workbench-tab')
        ->and($appStylesSource)
        ->toContain('.sk-workbench .sk-workbench-tab.is-active::before')
        ->toContain('background-color: transparent');
});

it('derives formula balance actions from the displayed two decimal total', function () {
    $script = <<<'JS'
import fs from 'node:fs';

const source = fs.readFileSync('resources/js/recipe-workbench/sections/formula-section.js', 'utf8');
const sectionSource = source
    .slice(source.indexOf('export function createFormulaSection'))
    .replace('export function createFormulaSection', 'function createFormulaSection');

eval(`${sectionSource}\nglobalThis.createFormulaSection = createFormulaSection;`);

const translations = {
    'status.add_percentage': 'Add :amount%',
    'status.balanced': 'Complete',
    'status.remove_percentage': 'Remove :amount%',
};

const readoutFor = (total) => {
    const workbench = {
        productFamilySlug: 'soap',
        t(path, replacements = {}) {
            return Object.entries(replacements).reduce(
                (translated, [key, replacement]) => translated.replaceAll(`:${key}`, String(replacement)),
                translations[path] ?? path,
            );
        },
    };

    Object.defineProperties(
        workbench,
        Object.getOwnPropertyDescriptors(globalThis.createFormulaSection()),
    );
    Object.defineProperties(workbench, {
        totalOilPercentage: {
            configurable: true,
            value: () => total,
        },
        format: {
            configurable: true,
            value: (value, decimals = 2) => Number(value).toFixed(decimals),
        },
        number: {
            configurable: true,
            value: (value) => Number.parseFloat(String(value).replace(',', '.')),
        },
    });

    return {
        displayedTotal: workbench.format(total, 2),
        canonicalBalanced: workbench.oilPercentageIsBalanced,
        canSaveDraft: workbench.canSaveDraft,
        canSaveRecipe: workbench.canSaveRecipe,
        label: workbench.oilPercentageStatusLabel,
    };
};

console.log(JSON.stringify([
    readoutFor(99.994),
    readoutFor(99.996),
    readoutFor(100),
    readoutFor(100.004),
    readoutFor(100.006),
]));
JS;

    $process = Process::fromShellCommandline(
        'node --input-type=module -e '.escapeshellarg($script),
        base_path(),
    );

    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());

    expect(json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR))
        ->toBe([
            ['displayedTotal' => '99.99', 'canonicalBalanced' => false, 'canSaveDraft' => false, 'canSaveRecipe' => false, 'label' => 'Add 0.01%'],
            ['displayedTotal' => '100.00', 'canonicalBalanced' => true, 'canSaveDraft' => true, 'canSaveRecipe' => true, 'label' => 'Complete'],
            ['displayedTotal' => '100.00', 'canonicalBalanced' => true, 'canSaveDraft' => true, 'canSaveRecipe' => true, 'label' => 'Complete'],
            ['displayedTotal' => '100.00', 'canonicalBalanced' => true, 'canSaveDraft' => true, 'canSaveRecipe' => true, 'label' => 'Complete'],
            ['displayedTotal' => '100.01', 'canonicalBalanced' => false, 'canSaveDraft' => false, 'canSaveRecipe' => false, 'label' => 'Remove 0.01%'],
        ]);
});

it('parses localized lye liquid percentages and costs their real oil-basis share plus the implicit water', function () {
    $script = <<<'JS'
import assert from 'node:assert/strict';
import fs from 'node:fs';

const parseDecimalInput = (value) => Number.parseFloat(String(value ?? 0).replace(',', '.')) || 0;
const parseDecimal = parseDecimalInput;
const nonNegativeNumber = (value) => Math.max(0, parseDecimalInput(value));
const number = parseDecimalInput;
const rowWeightForOilWeight = (oilWeight, row) => nonNegativeNumber(oilWeight) * (nonNegativeNumber(row.percentage) / 100);
const convertCostingMass = (value, from, to) => {
  const grams = { g: 1, kg: 1000, oz: 28.349523125, lb: 453.59237 };

  return nonNegativeNumber(value) * grams[from] / grams[to];
};
const convertCostingPrice = (value) => nonNegativeNumber(value);

const formulaSource = fs.readFileSync('resources/js/recipe-workbench/sections/formula-section.js', 'utf8');
const formulaSectionSource = formulaSource
  .slice(formulaSource.indexOf('export function createFormulaSection'))
  .replace('export function createFormulaSection', 'function createFormulaSection');
const costingSource = fs.readFileSync('resources/js/recipe-workbench/sections/costing-section.js', 'utf8')
  .replace(/^import[\s\S]*?;\n/gm, '')
  .replace('export function createCostingSection', 'function createCostingSection');

eval(`${formulaSectionSource}\nglobalThis.createFormulaSection = createFormulaSection;`);
eval(`${costingSource}\nglobalThis.createCostingSection = createCostingSection;`);

const workbench = {
  productFamilySlug: 'soap',
  isCosmeticFormula: false,
  oilWeight: 1,
  oilUnit: 'kg',
  costingOilWeight: 2000,
  costingOilUnit: 'g',
  costingAlkaliIngredients: {},
  costingWaterIngredient: { ingredient_id: 3, name: 'Water', default_price_per_kg: null },
  phaseOrder: [
    { key: 'saponified_oils', name: 'Saponified Oils' },
    { key: 'lye_water', name: 'Lye Water' },
  ],
  phaseItems: {
    saponified_oils: [{ id: 'oil', ingredient_id: 1, name: 'Olive oil', percentage: 100 }],
    lye_water: [{ id: 'hydrosol', ingredient_id: 2, name: 'Rose hydrosol', percentage: '70,00' }],
  },
  backendCalculation: { lye: { water: { weight: '0,38' } } },
  ingredientForRow: () => null,
  t: (key) => ({
    'costing.phases.saponification': 'Saponification',
    'costing.phases.lye_liquid': 'Lye liquid',
    'costing.ingredients.lye_liquid_percentage': 'Translated % lye liquid',
  })[key] ?? key,
};

Object.defineProperties(workbench, Object.getOwnPropertyDescriptors(globalThis.createFormulaSection()));
Object.defineProperties(workbench, Object.getOwnPropertyDescriptors(globalThis.createCostingSection({})));
Object.defineProperties(workbench, {
  number: { configurable: true, value: number },
  nonNegativeNumber: { configurable: true, value: nonNegativeNumber },
});

assert.equal(workbench.lyeLiquidPercentageTotal(), 70);

const oil = workbench.costingFormulaRows.find((row) => row.phaseKey === 'saponified_oils');
const hydrosol = workbench.costingFormulaRows.find((row) => row.phaseKey === 'lye_water');
const water = workbench.costingFormulaRows.find((row) => row.phaseKey === 'implicit_water');

const roundToTwo = (value) => Math.round(value * 100) / 100;

assert.equal(oil.weight, 2000);
assert.equal(oil.percentageLabel, '%');
assert.equal(hydrosol.weight, 532);
assert.equal(roundToTwo(hydrosol.percentage), 26.6);
assert.equal(hydrosol.percentageLabel, '%');
assert.equal(hydrosol.phaseLabel, 'Lye liquid');
assert.equal(water.name, 'Water');
assert.equal(roundToTwo(water.weight), 228);
assert.equal(water.ingredient_id, 3);
assert.equal(roundToTwo(water.percentage), 11.4);
assert.equal(water.phaseLabel, 'Lye liquid');
JS;

    $process = Process::fromShellCommandline(
        'node --input-type=module -e '.escapeshellarg($script),
        base_path(),
    );

    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
});

it('keeps fatty acid chemistry compact with grouped profile first and collapsed details', function () {
    $fattyAcidProfile = view('livewire.dashboard.partials.recipe-workbench.fatty-acid-profile')->render();
    $presentationSection = file_get_contents(resource_path('js/recipe-workbench/sections/presentation-section.js'));

    expect($fattyAcidProfile)
        ->not->toContain('Live blend feedback.')
        ->toContain('fattyAcidChemistrySummaryRows()')
        ->toContain('grid grid-cols-3 gap-2')
        ->toContain('class="rounded-lg border border-[var(--color-line)] bg-[var(--color-field)]"', false)
        ->toContain(':aria-expanded="isFattyAcidDetailsOpen.toString()"', false)
        ->toContain(":class=\"isFattyAcidDetailsOpen ? 'grid-rows-[1fr]' : 'grid-rows-[0fr] invisible'\"", false)
        ->toContain('x-text="`${fattyAcidProfileRows.length} acids`"')
        ->toContain('grid gap-1.5 border-t border-[var(--color-line)] px-2 py-3')
        ->toContain('grid-cols-[minmax(0,5.5rem)_minmax(3rem,1fr)_3rem]')
        ->toContain('items-center gap-2 rounded-md bg-white/70 px-2 py-2 text-xs')
        ->toContain('group/fatty-row relative')
        ->toContain('lg:group-hover/fatty-row:opacity-100')
        ->toContain('aria-hidden="true"', false)
        ->toContain('bg-[var(--color-active)]')
        ->toContain('text-[var(--color-on-active)]')
        ->not->toContain(':title="segment.label"', false)
        ->toContain('backgroundColor: segment.softColor')
        ->toContain('color: segment.textColor')
        ->and($presentationSection)
        ->toContain('Sat / Unsat')
        ->toContain('Iodine')
        ->toContain('INS')
        ->toContain('qualityTargetRangeLabel(\'iodine\')')
        ->toContain('qualityTargetRangeLabel(\'ins\')')
        ->toContain('fattyAcidSatUnsatRatio')
        ->toContain("color: 'oklch(0.68 0.15 88)'")
        ->toContain("color: 'oklch(0.60 0.13 28)'")
        ->not->toContain('Unsaturation')
        ->not->toContain('Soap balance');
});

it('presents soap qualities as compact tabbed metric cards', function () {
    $formulaAnalysis = view('livewire.dashboard.partials.recipe-workbench.formula-analysis')->render();
    $formulaTabSource = file_get_contents(resource_path('views/livewire/dashboard/partials/recipe-workbench/formula-tab.blade.php'));

    expect($formulaAnalysis)
        ->not->toContain('xl:col-span-2')
        ->toContain("soapQualityPanel: 'bar_cure'")
        ->toContain('soapQualitiesExpanded: true')
        ->toContain('localStorage.getItem(this.soapQualitiesStorageKey)')
        ->toContain('localStorage.setItem(this.soapQualitiesStorageKey')
        ->toContain('These values are estimates. Process, additives and cure conditions affect the finished soap.')
        ->not->toContain('3–4% essential oils')
        ->not->toContain('sodium citrate')
        ->not->toContain('experimentation remains')
        ->toContain("soapQualityPanel = 'bar_cure'")
        ->toContain("soapQualityPanel = 'lather_feel'")
        ->toContain('barAndCureQualityRows()')
        ->toContain('latherAndFeelQualityRows()')
        ->not->toContain('defaultQualityRows()')
        ->not->toContain('advancedQualityRows()')
        ->toContain('-mr-px -mb-px grid sm:grid-cols-2 xl:grid-cols-4')
        ->toContain('block min-h-8 text-xs font-medium leading-4')
        ->toContain('numeric mt-1.5 text-xl')
        ->toContain('border-r border-b px-4 py-3 text-sm')
        ->toContain('qualityCardStyle(row.key, row.value)')
        ->toContain('qualityDisplayValue(row)')
        ->toContain('isQualityScored(row.key)')
        ->toContain('border border-[var(--color-line)] bg-transparent shadow-inner')
        ->toContain('qualityTargetLabel(row.key)')
        ->toContain('targetZoneStyle(row.key)')
        ->and($presentationSection = file_get_contents(resource_path('js/recipe-workbench/sections/presentation-section.js')))
        ->toContain('if (numeric <= zone.end) return \'ideal\';')
        ->toContain('return numeric < 85 ? \'high\' : \'excess\';')
        ->toContain('iodine: { start: 41, end: 70 }')
        ->toContain('ins: { start: 136, end: 165 }')
        ->toContain('qualityApplicability(key)')
        ->toContain('isQualityTendency(key)')
        ->toContain('return this.backendCalculation?.properties?.quality_applicability?.[key]')
        ->toContain("this.t('qualities.process_dependent')")
        ->toContain("this.t('qualities.not_applicable')")
        ->and($formulaAnalysis)
        ->not->toContain('sk-quality-pill shrink-0')
        ->not->toContain('Compact interpretation first, deeper chemistry second.')
        ->not->toContain('Deeper structure signals, including iodine and INS.')
        ->not->toContain('Advanced metrics')
        ->and($formulaTabSource)
        ->toContain('@include(\'livewire.dashboard.partials.recipe-workbench.formula-analysis\')')
        ->toContain('@include(\'livewire.dashboard.partials.recipe-workbench.post-reaction\')');
});

it('shows the water remainder and substitute liquids in the workbench lye summary', function () {
    $script = <<<'JS'
import assert from 'node:assert/strict';
import fs from 'node:fs';

const parseDecimal = (value) => Number.parseFloat(String(value ?? 0).replace(',', '.')) || 0;

const source = fs.readFileSync('resources/js/recipe-workbench/sections/formula-section.js', 'utf8');
const sectionSource = source
    .slice(source.indexOf('export function createFormulaSection'))
    .replace('export function createFormulaSection', 'function createFormulaSection');

eval(`${sectionSource}\nglobalThis.createFormulaSection = createFormulaSection;`);

const workbench = {
  productFamilySlug: 'soap',
  lyeType: 'naoh',
  kohPurity: 90,
  phaseItems: {
    saponified_oils: [],
    lye_water: [{ id: 'lavender', name: 'Lavender Hydrosol', percentage: 70 }],
    additives: [],
    fragrance: [],
  },
  backendCalculation: {
    lye: {
      selected: { naoh_weight: 145.83 },
      water: { weight: 259.26 },
      liquid_composition: {
        total_weight: 259.26,
        water_percentage: 30,
        water_weight: 77.778,
        substitutions: [{ id: 'lavender', name: 'Lavender Hydrosol', percentage: 70, weight: 181.482 }],
      },
    },
  },
  number: (value) => Number(value ?? 0),
  nonNegativeNumber: (value) => Math.max(0, Number(value ?? 0)),
  t: (key, replacements = {}) => {
    const translation = ({
      'settings.water': 'Water',
      'soap.naoh': 'Lye (NaOH)',
      'settings.lye_liquid_water_only': 'Dilution liquid: Water only',
      'settings.lye_liquid_selected_singular': 'Water + 1 selected liquid',
      'settings.lye_liquid_water_free_plural': ':count selected liquids · no water',
      'settings.lye_liquid_water_free_singular': '1 selected liquid · no water',
    })[key] ?? key;

    return Object.entries(replacements).reduce(
      (value, [name, replacement]) => value.replaceAll(`:${name}`, String(replacement)),
      translation,
    );
  },
};

Object.defineProperties(workbench, Object.getOwnPropertyDescriptors(globalThis.createFormulaSection()));
Object.defineProperties(workbench, {
  number: {
    configurable: true,
    value: (value) => Number(value ?? 0),
  },
  nonNegativeNumber: {
    configurable: true,
    value: (value) => Math.max(0, Number(value ?? 0)),
  },
});

assert.deepEqual(
  workbench.lyeSummaryCards.map(({ id, label, value }) => ({ id, label, value: Number(value.toFixed(3)) })),
  [
    { id: 'naoh-to-weigh', label: 'Lye (NaOH)', value: 145.83 },
    { id: 'water', label: 'Water', value: 77.778 },
    { id: 'lye-liquid-lavender', label: 'Lavender Hydrosol', value: 181.482 },
  ],
);

assert.equal(workbench.lyeLiquidSelectionSummary(), 'Water + 1 selected liquid');
workbench.phaseItems.lye_water[0].percentage = 100;
assert.equal(workbench.lyeLiquidSelectionSummary(), '1 selected liquid · no water');
assert.equal(workbench.lyeLiquidSelectionSummary().includes('Water +'), false);
workbench.phaseItems.lye_water = [
  { id: 'lavender', name: 'Lavender Hydrosol', percentage: 60 },
  { id: 'milk', name: 'Goat Milk', percentage: 40 },
];
assert.equal(workbench.lyeLiquidSelectionSummary(), '2 selected liquids · no water');

const summaryContext = {
  estimatedFreeFat: null,
  t: workbench.t,
  format: (value) => String(value),
  waterModeSummaryLabel: 'Lye 32%',
  get lyeLiquidRows() { return workbench.lyeLiquidRows; },
  lyeLiquidSelectionSummary: () => workbench.lyeLiquidSelectionSummary(),
};
const alkaliSummary = () => Object.getOwnPropertyDescriptor(
  globalThis.createFormulaSection(), 'formulaSetupSummaryCards',
).get.call(summaryContext).find((card) => card.id === 'formula-water').value;

assert.equal(alkaliSummary(), '2 selected liquids · no water · Lye 32%');
workbench.phaseItems.lye_water = [{ id: 'lavender', name: 'Lavender Hydrosol', percentage: 70 }];
assert.equal(alkaliSummary(), 'Water + 1 selected liquid · Lye 32%');
workbench.phaseItems.lye_water = [];
assert.equal(alkaliSummary(), 'Lye 32%');
assert.equal(workbench.lyeLiquidSelectionSummary(), 'Dilution liquid: Water only');
JS;

    $process = Process::fromShellCommandline(
        'node --input-type=module -e '.escapeshellarg($script),
        base_path(),
    );

    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
});

it('keeps the viewport on the lye liquid editor when selecting a substitute liquid', function () {
    $script = <<<'JS'
import { createEditingSection } from './resources/js/recipe-workbench/editing.js';
import assert from 'node:assert/strict';
import fs from 'node:fs';

const source = fs
  .readFileSync('resources/js/recipe-workbench/component.js', 'utf8')
  .replace(/^import[\s\S]*?;\n/gm, '')
  .replace('export function createRecipeWorkbench', 'function createRecipeWorkbench');

const stubs = `
const buildCategoryOptions = () => [];
const buildFattyAcidLabels = () => [];
const filterIngredientCatalog = (ingredients) => ingredients;
const getIngredientCategoryCode = () => '';
const buildIngredientFattyAcidRows = () => [];
const buildIngredientInspectorRows = () => [];
const getIngredientMonogram = () => '';
const getNormalizedIfraProductCategoryId = (value) => value;
const resolveIngredientTargetPhase = (ingredient, requestedPhase = null) => requestedPhase ?? ingredient.available_phases?.[0] ?? null;
const findSelectedIfraProductCategory = () => null;
const getTargetPhaseForCategory = () => null;
const buildSerializedDraft = () => ({});
const buildSerializedRow = () => ({});
const persistWorkbench = async () => {};
const refreshWorkbenchCalculationPreview = async () => {};
const buildDraftStateFromDraft = () => null;
const buildSnapshotStateFromSnapshot = () => null;
const humanizeText = (value) => value;
const productSizesFromPayload = (rows) => rows ?? [];
const createFormulaSection = () => ({});
const createPackagingSection = () => ({});
const createCostingSection = () => ({});
const createPresentationSection = () => ({});
const createVersionSection = () => ({});
`;

let scrollCount = 0;
const postReaction = {
  scrollIntoView() {
    scrollCount += 1;
  },
  classList: { add() {}, remove() {} },
};

globalThis.document = {
  getElementById: (id) => id === 'post-reaction-phases' ? postReaction : null,
};
globalThis.window = {
  location: { hash: '' },
  matchMedia: () => ({ matches: true }),
};

eval(`${stubs}\n${source}\nglobalThis.createRecipeWorkbench = createRecipeWorkbench;`);

const workbench = globalThis.createRecipeWorkbench({
  phases: [],
  ingredients: [{
    id: 7,
    name: 'Lavender Hydrosol',
    inci_name: 'Lavandula Water',
    category: 'hydrosols',
    available_phases: ['additives'],
    can_add_to_additives: true,
  }],
});

workbench.addLyeLiquidIngredient(7);

assert.equal(workbench.phaseItems.lye_water.length, 1);
assert.equal(workbench.phaseItems.additives.length, 0);
assert.equal(scrollCount, 0);
JS;

    $process = Process::fromShellCommandline(
        'node --input-type=module -e '.escapeshellarg($script),
        base_path(),
    );

    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
});

it('prevents a fifth dilution liquid through the shared browser add path', function () {
    $script = <<<'JS'
import { createEditingSection } from './resources/js/recipe-workbench/editing.js';
import assert from 'node:assert/strict';
import fs from 'node:fs';

const source = fs
  .readFileSync('resources/js/recipe-workbench/component.js', 'utf8')
  .replace(/^import[\s\S]*?;\n/gm, '')
  .replace('export function createRecipeWorkbench', 'function createRecipeWorkbench');

const stubs = `
const buildCategoryOptions = () => [];
const buildFattyAcidLabels = () => [];
const filterIngredientCatalog = (ingredients) => ingredients;
const getIngredientCategoryCode = () => '';
const buildIngredientFattyAcidRows = () => [];
const buildIngredientInspectorRows = () => [];
const getIngredientMonogram = () => '';
const getNormalizedIfraProductCategoryId = (value) => value;
const resolveIngredientTargetPhase = (ingredient, requestedPhase = null) => requestedPhase ?? ingredient.available_phases?.[0] ?? null;
const findSelectedIfraProductCategory = () => null;
const getTargetPhaseForCategory = () => null;
const buildSerializedDraft = () => ({});
const buildSerializedRow = () => ({});
const persistWorkbench = async () => {};
const refreshWorkbenchCalculationPreview = async () => {};
const buildDraftStateFromDraft = () => null;
const buildSnapshotStateFromSnapshot = () => null;
const humanizeText = (value) => value;
const productSizesFromPayload = (rows) => rows ?? [];
const createFormulaSection = () => ({});
const createPackagingSection = () => ({});
const createCostingSection = () => ({});
const createPresentationSection = () => ({});
const createVersionSection = () => ({});
`;

globalThis.document = { getElementById: () => null };
globalThis.window = {
  location: { hash: '' },
  matchMedia: () => ({ matches: true }),
};

eval(`${stubs}\n${source}\nglobalThis.createRecipeWorkbench = createRecipeWorkbench;`);

const workbench = globalThis.createRecipeWorkbench({
  phases: [],
  lyeLiquidRowLimit: 4,
  ingredients: [],
});

workbench.phaseItems.lye_water = [
  { id: 'one', ingredient_id: 1 },
  { id: 'two', ingredient_id: 2 },
  { id: 'three', ingredient_id: 3 },
  { id: 'four', ingredient_id: 4 },
];

assert.equal(workbench.lyeLiquidAdditionLimitReached(), true);
workbench.addIngredient({ id: 5, name: 'Fifth liquid' }, 'lye_water', false);
assert.equal(workbench.phaseItems.lye_water.length, 4);
workbench.removeIngredient('lye_water', 'four');
assert.equal(workbench.lyeLiquidAdditionLimitReached(), false);
workbench.addIngredient({ id: 5, name: 'Fifth liquid' }, 'lye_water', false);
assert.equal(workbench.phaseItems.lye_water.length, 4);
assert.equal(workbench.phaseItems.lye_water.some((row) => row.ingredient_id === 5), true);
JS;

    $process = Process::fromShellCommandline(
        'node --input-type=module -e '.escapeshellarg($script),
        base_path(),
    );

    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
});

it('keeps allergen mass inside its source oil when rendering cured soap output', function () {
    $script = <<<'JS'
import assert from 'node:assert/strict';
import fs from 'node:fs';

const source = fs
  .readFileSync('resources/js/recipe-workbench/sections/presentation-section.js', 'utf8')
  .replace('export function createPresentationSection', 'function createPresentationSection');

eval(`${source}\nglobalThis.createPresentationSection = createPresentationSection;`);

const workbench = {
  productFamilySlug: 'soap',
  backendLabeling: {
    basis: {
      formula_weight: 1093.62,
      cured_weight: 1000.22,
      residual_water_weight: 110.0242,
    },
    default_variant_key: 'saponified_with_superfat',
    list_variants: [{
      key: 'saponified_with_superfat',
      ingredient_rows: [
        { label: 'SODIUM ALMONDATE', weight: 553.8132, kind: 'saponified_oil' },
        { label: 'SODIUM COCOATE', weight: 186.6521, kind: 'saponified_oil' },
        { label: 'AQUA', weight: 203.43, kind: 'water' },
        { label: 'GLYCERIN', weight: 80.43, kind: 'derived' },
        { label: 'PRUNUS AMYGDALUS DULCIS OIL', weight: 40.425, kind: 'theoretical_superfat' },
        { label: 'COCOS NUCIFERA OIL', weight: 13.475, kind: 'theoretical_superfat' },
        { label: 'LAVANDULA HYBRIDA OIL', weight: 15.4, kind: 'ingredient' },
      ],
      declaration_rows: [{
        label: 'LINALOOL',
        percent_of_formula: 0.14082,
        percent_of_cured_basis: 0.15397,
        included_in_inci: true,
      }],
    }],
  },
  number: (value) => Number(value ?? 0),
};

Object.defineProperties(workbench, Object.getOwnPropertyDescriptors(globalThis.createPresentationSection()));

const ingredientRows = workbench.curedSoapIngredientRows;
const lavender = ingredientRows.find((row) => row.label === 'LAVANDULA HYBRIDA OIL');
const linalool = workbench.curedSoapDeclarationRows[0];

assert.ok(lavender);
assert.ok(linalool);
assert.ok(Math.abs(workbench.curedSoapIngredientTotalWeight - 1000.22) < 0.001);
assert.ok(Math.abs(lavender.adjusted_weight - 15.4) < 0.001);
assert.ok(Math.abs(lavender.percent_of_cured_basis - 1.53966) < 0.001);
assert.ok(Math.abs(linalool.adjusted_weight - 1.54) < 0.001);
assert.ok(Math.abs(linalool.percent_of_cured_basis - 0.15397) < 0.001);

console.log(JSON.stringify({
  totalWeight: workbench.curedSoapIngredientTotalWeight,
  lavenderWeight: lavender.adjusted_weight,
  lavenderPercent: lavender.percent_of_cured_basis,
  linaloolWeight: linalool.adjusted_weight,
  linaloolPercent: linalool.percent_of_cured_basis,
}));
JS;

    $process = Process::fromShellCommandline(
        'node --input-type=module -e '.escapeshellarg($script),
        base_path(),
    );

    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());

    $result = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);

    expect($result['totalWeight'])->toBeGreaterThan(1000.219)
        ->toBeLessThan(1000.221)
        ->and($result['lavenderWeight'])->toBeGreaterThan(15.399)
        ->toBeLessThan(15.401)
        ->and($result['linaloolPercent'])->toBeGreaterThan(0.153)
        ->toBeLessThan(0.155);
});

it('keeps water and substitute lye liquids inside the eleven percent cured liquid pool', function () {
    $script = <<<'JS'
import assert from 'node:assert/strict';
import fs from 'node:fs';

const source = fs
  .readFileSync('resources/js/recipe-workbench/sections/presentation-section.js', 'utf8')
  .replace('export function createPresentationSection', 'function createPresentationSection');

eval(`${source}\nglobalThis.createPresentationSection = createPresentationSection;`);

const workbench = {
  productFamilySlug: 'soap',
  backendLabeling: {
    basis: {
      formula_weight: 1270,
      cured_weight: 1000,
      residual_water_weight: 110,
    },
    default_variant_key: 'saponified_with_superfat',
    list_variants: [{
      key: 'saponified_with_superfat',
      ingredient_rows: [
        { label: 'SODIUM OLIVATE', weight: 860, lye_liquid_weight: 0, kind: 'saponified_oil' },
        { label: 'AQUA', weight: 200, lye_liquid_weight: 190, kind: 'water' },
        { label: 'LAVANDULA ANGUSTIFOLIA FLOWER WATER', weight: 210, lye_liquid_weight: 190, kind: 'lye_liquid' },
      ],
      declaration_rows: [],
    }],
  },
  number: (value) => Number(value ?? 0),
};

Object.defineProperties(workbench, Object.getOwnPropertyDescriptors(globalThis.createPresentationSection()));

const rows = workbench.curedSoapIngredientRows;
const water = rows.find((row) => row.label === 'AQUA');
const hydrosol = rows.find((row) => row.label === 'LAVANDULA ANGUSTIFOLIA FLOWER WATER');

assert.ok(water);
assert.ok(hydrosol);
assert.equal(water.adjusted_weight, 65);
assert.equal(hydrosol.adjusted_weight, 75);
assert.equal(water.percent_of_cured_basis, 6.5);
assert.equal(hydrosol.percent_of_cured_basis, 7.5);
assert.equal(workbench.curedSoapIngredientTotalWeight, 1000);
assert.equal(workbench.curedSoapIngredientTotalPercent, 100);
JS;

    $process = Process::fromShellCommandline(
        'node --input-type=module -e '.escapeshellarg($script),
        base_path(),
    );

    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
});

it('keeps the incorporated composition collapsed and exclusive to the soap output', function (): void {
    $soapOutput = view('livewire.dashboard.partials.recipe-workbench.output-tab', [
        'isCosmeticWorkbench' => false,
        'isPublicCalculator' => true,
    ])->render();
    $cosmeticOutput = view('livewire.dashboard.partials.recipe-workbench.output-tab', [
        'isCosmeticWorkbench' => true,
        'isPublicCalculator' => true,
    ])->render();
    $document = new DOMDocument;
    @$document->loadHTML($soapOutput);
    $xpath = new DOMXPath($document);

    expect($xpath->query('//details[@data-incorporated-composition and not(@open)]'))->toHaveCount(1);
    expect($xpath->query('//details[@data-incorporated-composition]//table'))->toHaveCount(1);
    $headings = $xpath->query('//details[@data-incorporated-composition]//th');
    expect(array_map(fn (DOMNode $heading): string => trim($heading->textContent), iterator_to_array($headings)))
        ->toBe(['#', 'Ingredient', 'INCI name', '% total formula', '% of oils']);
    expect($xpath->query('//details[@data-incorporated-composition]//tbody/template/tr/td'))->toHaveCount(5);
    expect($xpath->query('//details[@data-incorporated-composition]//tbody/tr/td[@colspan="2"]'))->toHaveCount(1);
    expect($soapOutput)->toContain('outputIngredientCommonName(row) || row.display_label || row.label');
    $compositionTables = $xpath->query('//table[colgroup]');
    expect($compositionTables)->toHaveCount(2);
    foreach ($compositionTables as $table) {
        $columns = $xpath->query('./colgroup/col', $table);
        expect($columns->item(0)->getAttribute('class'))->toBe('w-12');
        expect($columns->item(1)->getAttribute('class'))->toBe('w-2/5');
    }
    expect($soapOutput)->toContain('ingredientListUndo = null');
    expect($cosmeticOutput)->not->toContain('data-incorporated-composition')->not->toContain('ingredientListUndo = null');
});

it('pins the cured composition table to the saponified variant while lists follow the selection', function () {
    $script = <<<'JS'
import assert from 'node:assert/strict';
import fs from 'node:fs';

const source = fs
  .readFileSync('resources/js/recipe-workbench/sections/presentation-section.js', 'utf8')
  .replace('export function createPresentationSection', 'function createPresentationSection');

eval(`${source}\nglobalThis.createPresentationSection = createPresentationSection;`);

const workbench = {
  productFamilySlug: 'soap',
  selectedIngredientListVariantKey: 'incorporated_ingredients',
  backendLabeling: {
    basis: {
      formula_weight: 1270,
      cured_weight: 1000,
      residual_water_weight: 110,
    },
    default_variant_key: 'saponified_with_superfat',
    plain_language_list: { final_label_text: 'Legacy plain text' },
    list_variants: [
      {
        key: 'saponified_with_superfat',
        final_label_text: 'SODIUM OLIVATE, AQUA, LAVANDULA ANGUSTIFOLIA FLOWER WATER',
        plain_label_text: 'Saponified Oils of (Olive Oil), Water, Glycerin',
        ingredient_rows: [
          { label: 'SODIUM OLIVATE', display_label: 'Sodium olivate', weight: 860, lye_liquid_weight: 0, kind: 'saponified_oil' },
          { label: 'AQUA', display_label: 'Aqua', weight: 200, lye_liquid_weight: 190, kind: 'water' },
          { label: 'LAVANDULA ANGUSTIFOLIA FLOWER WATER', display_label: 'Lavandula angustifolia flower water', weight: 210, lye_liquid_weight: 190, kind: 'lye_liquid' },
        ],
        declaration_rows: [{ label: 'LINALOOL', display_label: 'Linalool', percent_of_formula: 0.15, included_in_inci: true }],
      },
      {
        key: 'incorporated_ingredients',
        final_label_text: 'OLIVE OIL, AQUA, SODIUM HYDROXIDE',
        display_final_label_text: 'Olive oil, Aqua, Sodium hydroxide',
        plain_label_text: 'Lavender Water, Olive Oil, Sodium Hydroxide, Water',
        ingredient_rows: [
          { label: 'OLIVE OIL', weight: 800, percent_of_formula: 70, lye_liquid_weight: 0, kind: 'ingredient', source_ingredients: ['Olive oil'] },
          { label: 'AQUA', display_label: 'Aqua', weight: 200, percent_of_formula: 17.5, lye_liquid_weight: 200, kind: 'water' },
          { label: 'SODIUM HYDROXIDE', weight: 144, percent_of_formula: 12.5, lye_liquid_weight: 0, kind: 'lye' },
          { label: 'POTASSIUM HYDROXIDE', weight: 0, lye_liquid_weight: 0, kind: 'lye' },
        ],
        declaration_rows: [],
      },
    ],
  },
  number: (value) => Number(value ?? 0),
  oilWeightTotal: () => 800,
  t: (key) => ({ 'output.common.water': 'Water', 'output.common.glycerin': 'Glycerin' }[key] ?? key),
};

Object.defineProperties(workbench, Object.getOwnPropertyDescriptors(globalThis.createPresentationSection()));

const rows = workbench.curedSoapIngredientRows;
const labels = rows.map((row) => row.label);

assert.deepEqual(labels.sort(), ['AQUA', 'LAVANDULA ANGUSTIFOLIA FLOWER WATER', 'SODIUM OLIVATE']);
assert.equal(workbench.curedSoapIngredientTotalWeight, 1000);
assert.equal(workbench.curedSoapIngredientTotalPercent, 100);
assert.equal(workbench.curedSoapDeclarationRows.length, 1);
assert.equal(workbench.generatedIngredientListText.includes('OLIVE OIL'), true);
assert.equal(workbench.generatedPlainLanguageListText, 'Lavender Water, Olive Oil, Sodium Hydroxide, Water');

assert.equal(workbench.curedSoapOutputListText, 'Olive oil, Aqua, Sodium hydroxide');
workbench.useGeneratedIngredientListAsFinal();
assert.equal(workbench.finalIngredientList, 'Olive oil, Aqua, Sodium hydroxide');
assert.deepEqual(workbench.incorporatedSoapIngredientRows.map(row => row.label), ['OLIVE OIL', 'AQUA', 'SODIUM HYDROXIDE']);
assert.equal(workbench.incorporatedSoapIngredientRows[1].weight, 200);
assert.equal(workbench.incorporatedSoapIngredientTotalPercent, 100);
assert.deepEqual(workbench.incorporatedSoapIngredientRows.map(row => workbench.incorporatedPercentOfOils(row)), [100, 25, 18]);
workbench.oilWeightTotal = () => 0;
assert.equal(workbench.incorporatedPercentOfOils(workbench.incorporatedSoapIngredientRows[0]), null);
workbench.oilWeightTotal = () => 800;
assert.equal(workbench.outputIngredientCommonName({ label: 'SODIUM OLIVATE', display_label: 'Sodium olivate', source_ingredients: ['Olive oil'] }), 'Olive oil');
assert.equal(workbench.outputIngredientCommonName({ label: 'AQUA', display_label: 'Aqua', source_ingredients: ['Lye water'] }), 'Water');
assert.equal(workbench.outputIngredientCommonName({ label: 'GLYCERIN', source_ingredients: ['Saponification'] }), '');
assert.equal(workbench.outputIngredientCommonName({ label: 'PARFUM', source_ingredients: ['Lavender', 'Rose', 'Lavender'] }), 'Lavender, Rose');
assert.equal(workbench.outputIngredientCommonName({ label: 'UNKNOWN' }), '');

workbench.selectIngredientListVariant('saponified_with_superfat');
assert.equal(workbench.curedSoapOutputListText, 'Sodium olivate, Lavandula angustifolia flower water, Aqua, Linalool');
assert.equal(workbench.incorporatedSoapIngredientRows.length, 3);
workbench.useGeneratedIngredientListAsFinal();
assert.equal(workbench.finalIngredientList, 'Sodium olivate, Lavandula angustifolia flower water, Aqua, Linalool');

assert.equal(workbench.generatedPlainLanguageListText, 'Saponified Oils of (Olive Oil), Water, Glycerin');
assert.deepEqual(
  workbench.curedSoapIngredientRows.map((row) => row.label).sort(),
  ['AQUA', 'LAVANDULA ANGUSTIFOLIA FLOWER WATER', 'SODIUM OLIVATE'],
);

const legacyWorkbench = {
  productFamilySlug: 'soap',
  backendLabeling: {
    basis: { formula_weight: 1270, cured_weight: 1000, residual_water_weight: 110 },
    default_variant_key: 'saponified_with_superfat',
    plain_language_list: { final_label_text: 'Legacy plain text' },
    list_variants: [
      { key: 'saponified_with_superfat', ingredient_rows: [], declaration_rows: [] },
    ],
  },
  number: (value) => Number(value ?? 0),
  t: (key) => ({ 'output.common.water': 'Water', 'output.common.glycerin': 'Glycerin' }[key] ?? key),
};

Object.defineProperties(legacyWorkbench, Object.getOwnPropertyDescriptors(globalThis.createPresentationSection()));

assert.equal(legacyWorkbench.generatedPlainLanguageListText, 'Legacy plain text');
assert.deepEqual(legacyWorkbench.incorporatedSoapIngredientRows, []);
assert.equal(legacyWorkbench.incorporatedSoapIngredientTotalPercent, 0);
JS;

    $process = Process::fromShellCommandline(
        'node --input-type=module -e '.escapeshellarg($script),
        base_path(),
    );

    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
});

it('presents tendency quality metrics without score target treatment', function () {
    $script = <<<'JS'
import fs from 'node:fs';

const source = fs
  .readFileSync('resources/js/recipe-workbench/sections/presentation-section.js', 'utf8')
  .replace('export function createPresentationSection', 'function createPresentationSection');

eval(`${source}\nglobalThis.createPresentationSection = createPresentationSection;`);

const workbench = {
  t: (key, replacements = {}) => {
    const text = ({
      'qualities.process_dependent': 'Process-dependent tendency',
      'qualities.tendency_value': ':value tendency',
      'qualities.high_koh': 'High-KOH process context',
      'qualities.negative_superfat': 'Negative superfat needs pH control',
    })[key] ?? key;
    return Object.entries(replacements).reduce(
      (value, [name, replacement]) => value.replaceAll(`:${name}`, String(replacement)), text,
    );
  },
  backendCalculation: {
    properties: {
      quality_applicability: {
        cleansing_strength: { applies: true, confidence: 0.35, display: 'tendency' },
      },
    },
  },
  number: (value) => Number(value ?? 0),
  format: (value, decimals = 1) => Number(value ?? 0).toFixed(decimals),
};

Object.defineProperties(workbench, Object.getOwnPropertyDescriptors(globalThis.createPresentationSection()));

console.log(JSON.stringify({
  tendency: workbench.isQualityTendency('cleansing_strength'),
  targetLabel: workbench.qualityTargetLabel('cleansing_strength'),
  targetZone: workbench.targetZoneStyle('cleansing_strength'),
  tone: workbench.qualityTone('cleansing_strength', 70),
  displayValue: workbench.qualityDisplayValue({ key: 'cleansing_strength', value: 70 }),
}));
JS;

    $process = Process::fromShellCommandline(
        'node --input-type=module -e '.escapeshellarg($script),
        base_path(),
    );

    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());

    $result = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);

    expect($result['tendency'])->toBeTrue()
        ->and($result['targetLabel'])->toBe('Process-dependent tendency')
        ->and($result['targetZone'])->toBeNull()
        ->and($result['tone'])->toBe('neutral')
        ->and($result['displayValue'])->toBe('70.0 tendency');
});

it('maps backend calculation warnings into visible quality flags', function () {
    $script = <<<'JS'
import fs from 'node:fs';

const source = fs
  .readFileSync('resources/js/recipe-workbench/sections/presentation-section.js', 'utf8')
  .replace('export function createPresentationSection', 'function createPresentationSection');

eval(`${source}\nglobalThis.createPresentationSection = createPresentationSection;`);

const workbench = {
  t: (key, replacements = {}) => {
    const text = ({
      'qualities.process_dependent': 'Process-dependent tendency',
      'qualities.tendency_value': ':value tendency',
      'qualities.high_koh': 'High-KOH process context',
      'qualities.negative_superfat': 'Negative superfat needs pH control',
    })[key] ?? key;
    return Object.entries(replacements).reduce(
      (value, [name, replacement]) => value.replaceAll(`:${name}`, String(replacement)), text,
    );
  },
  backendCalculation: {
    properties: {
      fatty_acid_groups: {},
      qualities: {},
      warnings: [
        'high_koh_context_process_dependent',
        'negative_superfat_requires_neutralization_and_ph_control',
      ],
    },
  },
  number: (value) => Number(value ?? 0),
};

Object.defineProperties(workbench, Object.getOwnPropertyDescriptors(globalThis.createPresentationSection()));

console.log(JSON.stringify(workbench.qualityFlags()));
JS;

    $process = Process::fromShellCommandline(
        'node --input-type=module -e '.escapeshellarg($script),
        base_path(),
    );

    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());

    $flags = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);
    $labels = array_column($flags, 'label');

    expect($labels)
        ->toContain('High-KOH process context')
        ->toContain('Negative superfat needs pH control')
        ->and($flags[0]['explanation'])->not->toBe('');
});

it('does not show bar-cure Castile guidance when liquid context makes bar metrics not applicable', function () {
    $script = <<<'JS'
import fs from 'node:fs';

const source = fs
  .readFileSync('resources/js/recipe-workbench/sections/presentation-section.js', 'utf8')
  .replace('export function createPresentationSection', 'function createPresentationSection');

eval(`${source}\nglobalThis.createPresentationSection = createPresentationSection;`);

const workbench = {
  t: (key, replacements = {}) => {
    const text = ({
      'qualities.process_dependent': 'Process-dependent tendency',
      'qualities.tendency_value': ':value tendency',
      'qualities.high_koh': 'High-KOH process context',
      'qualities.negative_superfat': 'Negative superfat needs pH control',
    })[key] ?? key;
    return Object.entries(replacements).reduce(
      (value, [name, replacement]) => value.replaceAll(`:${name}`, String(replacement)), text,
    );
  },
  backendCalculation: {
    properties: {
      fatty_acid_groups: { mu: 72, vs: 4, hs: 12 },
      qualities: { cure_speed: 0, slime_risk: 0, cleansing_strength: 0, dos_risk: 0 },
      quality_applicability: {
        cure_speed: { applies: false, confidence: 0.2, display: 'hidden' },
        slime_risk: { applies: false, confidence: 0.2, display: 'hidden' },
      },
      warnings: ['high_koh_context_process_dependent'],
    },
  },
  number: (value) => Number(value ?? 0),
};

Object.defineProperties(workbench, Object.getOwnPropertyDescriptors(globalThis.createPresentationSection()));

console.log(JSON.stringify(workbench.qualityFlags().map((flag) => flag.label)));
JS;

    $process = Process::fromShellCommandline(
        'node --input-type=module -e '.escapeshellarg($script),
        base_path(),
    );

    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());

    $labels = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);

    expect($labels)
        ->toContain('High-KOH process context')
        ->not->toContain('Castile-like');
});

it('stores and restores one-level undo snapshots for every final ingredient list action', function (): void {
    $script = <<<'JS'
import assert from 'node:assert/strict';
import fs from 'node:fs';

const source = fs
  .readFileSync('resources/js/recipe-workbench/sections/presentation-section.js', 'utf8')
  .replace('export function createPresentationSection', 'function createPresentationSection');

eval(`${source}\nglobalThis.createPresentationSection = createPresentationSection;`);

function makeWorkbench() {
  const translationCalls = [];
  const workbench = {
    isCosmeticFormula: true,
    finalIngredientList: 'Old INCI',
    finalIngredientListBasisHash: 'old-inci',
    finalPlainIngredientList: 'Old plain list',
    finalPlainIngredientListBasisHash: 'old-plain',
    backendLabeling: {
      ingredient_list_basis_hash: 'new-basis',
      default_variant_key: 'incorporated_ingredients',
      list_variants: [{
        key: 'incorporated_ingredients',
        final_label_text: 'Generated INCI',
        plain_label_text: 'Generated plain list',
        ingredient_rows: [],
        declaration_rows: [],
      }],
    },
    selectedIngredientListVariantKey: 'incorporated_ingredients',
    translationCalls,
    t(key) {
      translationCalls.push(key);

      return `translated:${key}`;
    },
    number(value) {
      return Number(value ?? 0);
    },
  };

  Object.defineProperties(workbench, Object.getOwnPropertyDescriptors(globalThis.createPresentationSection()));

  return workbench;
}

const workbench = makeWorkbench();

workbench.useGeneratedIngredientListAsFinal();

assert.deepEqual(workbench.ingredientListUndo, {
  target: 'inci',
  value: 'Old INCI',
  basisHash: 'old-inci',
  message: 'translated:messages.ingredient_list_replaced',
});
assert.equal(workbench.finalIngredientList, 'Generated INCI');
assert.equal(workbench.finalIngredientListBasisHash, 'new-basis');

workbench.clearFinalPlainIngredientList();

assert.deepEqual(workbench.ingredientListUndo, {
  target: 'plain',
  value: 'Old plain list',
  basisHash: 'old-plain',
  message: 'translated:messages.ingredient_list_cleared',
});
assert.equal(workbench.finalIngredientList, 'Generated INCI');
assert.equal(workbench.undoIngredientListChange(), true);
assert.equal(workbench.finalPlainIngredientList, 'Old plain list');
assert.equal(workbench.finalPlainIngredientListBasisHash, 'old-plain');

workbench.clearFinalIngredientList();

assert.deepEqual(workbench.ingredientListUndo, {
  target: 'inci',
  value: 'Generated INCI',
  basisHash: 'new-basis',
  message: 'translated:messages.ingredient_list_cleared',
});
assert.equal(workbench.finalIngredientList, '');
assert.equal(workbench.finalIngredientListBasisHash, '');
assert.equal(workbench.undoIngredientListChange(), true);
assert.equal(workbench.finalIngredientList, 'Generated INCI');
assert.equal(workbench.finalIngredientListBasisHash, 'new-basis');
assert.equal(workbench.ingredientListUndo, null);
assert.equal(workbench.undoIngredientListChange(), false);

workbench.useGeneratedPlainIngredientListAsFinal();

assert.deepEqual(workbench.ingredientListUndo, {
  target: 'plain',
  value: 'Old plain list',
  basisHash: 'old-plain',
  message: 'translated:messages.ingredient_list_replaced',
});
assert.equal(workbench.finalPlainIngredientList, 'Generated plain list');
assert.equal(workbench.finalPlainIngredientListBasisHash, 'new-basis');

assert.equal(workbench.undoIngredientListChange(), true);
assert.equal(workbench.finalPlainIngredientList, 'Old plain list');
assert.equal(workbench.finalPlainIngredientListBasisHash, 'old-plain');

workbench.clearFinalPlainIngredientList();

assert.deepEqual(workbench.ingredientListUndo, {
  target: 'plain',
  value: 'Old plain list',
  basisHash: 'old-plain',
  message: 'translated:messages.ingredient_list_cleared',
});
assert.equal(workbench.finalPlainIngredientList, '');
assert.equal(workbench.finalPlainIngredientListBasisHash, '');
assert.equal(workbench.undoIngredientListChange(), true);
assert.equal(workbench.finalPlainIngredientList, 'Old plain list');
assert.equal(workbench.finalPlainIngredientListBasisHash, 'old-plain');

workbench.useGeneratedIngredientListAsFinal();
workbench.finalPlainIngredientList = 'Typed plain manually';
workbench.touchFinalPlainIngredientList();
assert.equal(workbench.ingredientListUndo?.target, 'inci');

workbench.finalIngredientList = 'Typed manually';
workbench.touchFinalIngredientList();
assert.equal(workbench.ingredientListUndo, null);

workbench.useGeneratedPlainIngredientListAsFinal();
workbench.finalPlainIngredientList = 'Typed plain manually';
workbench.touchFinalPlainIngredientList();
assert.equal(workbench.ingredientListUndo, null);
JS;

    $process = Process::fromShellCommandline(
        'node --input-type=module -e '.escapeshellarg($script),
        base_path(),
    );
    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
});

it('clears final ingredient list undo after a successful save and snapshot reload', function (): void {
    runRecipeWorkbenchScenario(<<<'JS'
workbench.ingredientListUndo = { target: 'inci', value: 'Previous INCI' };
workbench.removedFormulaRowUndo = { phaseKey: 'phase_a', row: { id: 'row-1' }, index: 0 };
workbench.applySnapshot({ draft: {} });
assert.equal(workbench.ingredientListUndo, null);
assert.equal(workbench.removedFormulaRowUndo, null);
workbench.ingredientListUndo = { target: 'plain', value: 'Previous plain list' };
workbench.$wire.save = async () => ({ ok: true });
await workbench.persist('save');
assert.equal(workbench.saveStatus, 'success');
assert.equal(workbench.ingredientListUndo, null);
JS);
});

function makeCarrierOilIngredient(): Ingredient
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
 * @return array{type: string, content: array<int, array<string, mixed>>}
 */
function recipeWorkbenchTipTapProcedure(string|array $temporaryIds): array
{
    $temporaryIds = is_array($temporaryIds) ? $temporaryIds : [$temporaryIds];

    return [
        'type' => 'doc',
        'content' => [[
            'type' => 'paragraph',
            'content' => collect($temporaryIds)
                ->map(fn (string $temporaryId): array => [
                    'type' => 'image',
                    'attrs' => [
                        'src' => '/livewire/preview-file/'.$temporaryId,
                        'alt' => null,
                        'title' => null,
                        'id' => $temporaryId,
                        'width' => null,
                        'height' => null,
                    ],
                ])
                ->all(),
        ]],
    ];
}

/**
 * @return array{type: string, content: array<int, array<string, mixed>>}
 */
function recipeWorkbenchTipTapMediaAssets(MediaAsset|array $assets): array
{
    $assets = is_array($assets) ? $assets : [$assets];

    return [
        'type' => 'doc',
        'content' => [[
            'type' => 'paragraph',
            'content' => collect($assets)
                ->map(fn (MediaAsset $asset): array => [
                    'type' => 'image',
                    'attrs' => [
                        'src' => route('media.show', [$asset, 'master']),
                        'alt' => null,
                        'title' => null,
                        'id' => RichContentAttachmentPaths::mediaAssetIdentity($asset->public_id),
                        'width' => null,
                        'height' => null,
                    ],
                ])
                ->all(),
        ]],
    ];
}

function recipeWorkbenchInlineMediaHtml(MediaAsset $asset): string
{
    return sprintf(
        '<img data-id="%s" src="%s">',
        RichContentAttachmentPaths::mediaAssetIdentity($asset->public_id),
        route('media.show', [$asset, 'master']),
    );
}

/**
 * @return array<string, mixed>
 */
function workbenchSoapDraftPayload(
    Ingredient $ingredient,
    string $name = 'Recipe',
    float $oilWeight = 1000,
    string $exposureMode = 'rinse_off',
): array {
    $soapFamily = ProductFamily::query()->where('slug', 'soap')->latest('id')->first();
    $productType = $soapFamily instanceof ProductFamily
        ? ProductType::query()
            ->whereHas('productFamilies', fn (Builder $query): Builder => $query->whereKey($soapFamily->id))
            ->first()
        : null;
    $productType ??= $soapFamily instanceof ProductFamily
        ? ProductType::factory()->create(['product_family_id' => $soapFamily->id])
        : null;

    return [
        'name' => $name,
        'product_type_id' => $productType?->id,
        'oil_unit' => 'g',
        'oil_weight' => $oilWeight,
        'manufacturing_mode' => 'saponify_in_formula',
        'exposure_mode' => $exposureMode,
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
                    'weight' => $oilWeight,
                    'note' => null,
                ],
            ],
            'additives' => [],
            'fragrance' => [],
        ],
    ];
}
