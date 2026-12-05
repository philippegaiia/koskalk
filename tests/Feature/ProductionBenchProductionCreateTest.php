<?php

use App\Actions\Production\SyncProductionTaskSetProducts;
use App\Enums\MassUnit;
use App\Enums\OwnerType;
use App\Enums\ProductionRunStatus;
use App\Enums\StockMovementType;
use App\Enums\Visibility;
use App\Livewire\ProductionBench\Production\ProductionCreate;
use App\Livewire\ProductionBench\Production\ProductionDetail;
use App\Livewire\ProductionBench\Production\ProductionIndex;
use App\Models\Brand;
use App\Models\Ingredient;
use App\Models\PackagingItem;
use App\Models\ProductCollection;
use App\Models\ProductFamily;
use App\Models\ProductionBatchPreset;
use App\Models\ProductionRun;
use App\Models\ProductionRunNumberSetting;
use App\Models\ProductionTaskSet;
use App\Models\ProductionTaskSetItem;
use App\Models\ProductionTaskType;
use App\Models\ProductSize;
use App\Models\Recipe;
use App\Models\RecipeItem;
use App\Models\RecipePhase;
use App\Models\RecipeVersion;
use App\Models\RecipeVersionPackagingItem;
use App\Models\StockLot;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceIngredientCode;
use App\Models\WorkspaceProductionEntitlement;
use App\Services\Production\ProductionRunPrintDataBuilder;
use Filament\Forms\Components\DatePicker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

it('makes a size choice available when creating a run even for unpackaged sizes', function (): void {
    $fixture = productionCreateFixture();
    $large = ProductSize::factory()->for($fixture['recipe'])->create(['name' => 'Large bar']);
    $small = ProductSize::factory()->for($fixture['recipe'])->create(['name' => 'Small bar']);
    $fixture['version']->productSizes()->attach([$large->id, $small->id]);
    $foreign = ProductSize::factory()->create();

    Livewire::actingAs($fixture['owner'])->test(ProductionCreate::class)
        ->set('recipeId', (string) $fixture['recipe']->id)
        ->assertSee('Large bar')
        ->assertSee('Small bar')
        ->set('basisInputValue', '5')
        ->set('expectedUnits', '30')
        ->set('productSizeKey', $foreign->public_id)
        ->call('saveDraft')
        ->assertHasErrors('packaging')
        ->set('productSizeKey', $small->public_id)
        ->call('saveDraft')
        ->assertHasNoErrors();

    $run = ProductionRun::query()->where('recipe_id', $fixture['recipe']->id)->sole();
    expect($run->product_size_id)->toBe($small->id)
        ->and($run->product_size_label_snapshot)->toBe('Small bar')
        ->and($run->expected_units)->toBe(30);
});

it('captures product organization when creating production and keeps the historical labels', function (): void {
    $fixture = productionCreateFixture();
    $brand = Brand::factory()->create(['workspace_id' => $fixture['workspace']->id, 'name' => 'Original umbrella']);
    $collection = ProductCollection::factory()->create(['workspace_id' => $fixture['workspace']->id, 'brand_id' => $brand->id, 'name' => 'Original range']);
    $fixture['recipe']->update(['brand_id' => $brand->id, 'product_collection_id' => $collection->id]);

    Livewire::actingAs($fixture['owner'])->test(ProductionCreate::class)
        ->set('recipeId', (string) $fixture['recipe']->id)
        ->set('basisInputValue', '5')
        ->set('expectedUnits', '30')
        ->call('saveDraft')
        ->assertHasNoErrors();

    $production = ProductionRun::query()->where('recipe_id', $fixture['recipe']->id)->sole();
    expect($production->brand_id)->toBe($brand->id)
        ->and($production->product_collection_id)->toBe($collection->id)
        ->and($production->brand_name_snapshot)->toBe('Original umbrella')
        ->and($production->collection_name_snapshot)->toBe('Original range');

    $brand->update(['name' => 'Renamed umbrella']);
    $collection->update(['name' => 'Renamed range']);
    $fixture['recipe']->update(['brand_id' => null, 'product_collection_id' => null]);
    $production->refresh();
    expect($production->brand_name_snapshot)->toBe('Original umbrella')
        ->and($production->collection_name_snapshot)->toBe('Original range');

    $document = app(ProductionRunPrintDataBuilder::class)->build($production);
    expect($document['organization'])->toBe('Original umbrella · Original range');

    Livewire::actingAs($fixture['owner'])->test(ProductionIndex::class)
        ->set('brandFilter', (string) $brand->id)
        ->assertSee('Original umbrella')
        ->assertSee('Original range');
});

it('distinguishes collection filters with the same name across brands', function (string $component): void {
    $fixture = productionCreateFixture();
    $firstBrand = Brand::factory()->create(['workspace_id' => $fixture['workspace']->id, 'name' => 'First umbrella']);
    $secondBrand = Brand::factory()->create(['workspace_id' => $fixture['workspace']->id, 'name' => 'Second umbrella']);
    ProductCollection::factory()->create(['workspace_id' => $fixture['workspace']->id, 'brand_id' => $firstBrand->id, 'name' => 'Classic']);
    ProductCollection::factory()->create(['workspace_id' => $fixture['workspace']->id, 'brand_id' => $secondBrand->id, 'name' => 'Classic']);

    Livewire::actingAs($fixture['owner'])->test($component)
        ->assertSee('First umbrella · Classic')
        ->assertSee('Second umbrella · Classic')
        ->set('brandFilter', (string) $firstBrand->id)
        ->assertSee('Classic')
        ->assertDontSee('First umbrella · Classic')
        ->assertDontSee('Second umbrella · Classic');
})->with([
    'production register' => ProductionIndex::class,
    'product chooser' => ProductionCreate::class,
]);

it('filters production products by organization and clears a hidden product selection', function (): void {
    $fixture = productionCreateFixture();
    $brand = Brand::factory()->create(['workspace_id' => $fixture['workspace']->id, 'name' => 'Chosen umbrella']);
    $collection = ProductCollection::factory()->create(['workspace_id' => $fixture['workspace']->id, 'brand_id' => $brand->id, 'name' => 'Chosen range']);
    $fixture['recipe']->update(['brand_id' => $brand->id, 'product_collection_id' => $collection->id]);
    productionCreateRecipe($fixture['workspace'], $fixture['family'], 'Another product');
    $foreignBrand = Brand::factory()->create(['name' => 'Other workspace umbrella']);

    Livewire::actingAs($fixture['owner'])->test(ProductionCreate::class)
        ->assertDontSee('Other workspace umbrella')
        ->set('recipeId', (string) $fixture['recipe']->id)
        ->set('brandFilter', (string) $brand->id)
        ->assertSet('recipeId', '')
        ->assertSee('Workshop soap')
        ->assertDontSee('Another product')
        ->set('collectionFilter', (string) $collection->id)
        ->assertSee('Workshop soap')
        ->set('brandFilter', (string) $foreignBrand->id)
        ->assertSet('collectionFilter', '')
        ->assertDontSee('Workshop soap');
});

it('filters the production register by captured organization rather than the current product', function (): void {
    $fixture = productionCreateFixture();
    $brand = Brand::factory()->create(['workspace_id' => $fixture['workspace']->id, 'name' => 'Historical umbrella']);
    $collection = ProductCollection::factory()->create(['workspace_id' => $fixture['workspace']->id, 'brand_id' => $brand->id, 'name' => 'Historical range']);
    $run = ProductionRun::factory()->create([
        'workspace_id' => $fixture['workspace']->id, 'recipe_id' => $fixture['recipe']->id, 'recipe_version_id' => $fixture['version']->id,
        'brand_id' => $brand->id, 'product_collection_id' => $collection->id,
        'brand_name_snapshot' => 'Historical umbrella', 'collection_name_snapshot' => 'Historical range',
        'recipe_name_snapshot' => 'Captured product',
    ]);
    ProductionRun::factory()->create(['workspace_id' => $fixture['workspace']->id, 'recipe_name_snapshot' => 'Unassigned product']);
    $otherWorkspace = Workspace::factory()->create();
    ProductionRun::factory()->create(['workspace_id' => $otherWorkspace->id, 'recipe_name_snapshot' => 'Foreign product']);

    Livewire::actingAs($fixture['owner'])->test(ProductionIndex::class)
        ->set('collectionFilter', (string) $collection->id)
        ->assertSee('Captured product')
        ->assertDontSee('Unassigned product')
        ->assertDontSee('Foreign product');
});

it('shows only published products and loads an optional default preset and task set', function (): void {
    $fixture = productionCreateFixture();
    $unpublished = productionCreateRecipe($fixture['workspace'], $fixture['family'], 'Draft product', true);

    Livewire::actingAs($fixture['owner'])->test(ProductionCreate::class)
        ->assertSee('Workshop soap')
        ->assertDontSee('Draft product')
        ->set('recipeId', (string) $fixture['recipe']->id)
        ->assertSet('basisInputValue', '12')
        ->assertSet('basisInputUnit', 'kg')
        ->assertSet('expectedUnits', '100')
        ->assertSet('presetId', (string) $fixture['preset']->id)
        ->assertSet('taskSetId', (string) $fixture['taskSet']->id);
});

it('hides archived products from the production selector', function (): void {
    $fixture = productionCreateFixture();
    $fixture['recipe']->update(['archived_at' => now()]);

    Livewire::actingAs($fixture['owner'])->test(ProductionCreate::class)
        ->assertDontSee('Workshop soap');
});

it('loads the only applicable task set when the product has no explicit default', function (): void {
    $fixture = productionCreateFixture();
    $fixture['recipe']->update(['name' => 'New Soap Formula §§']);
    DB::table('production_task_set_recipe')
        ->where('production_task_set_id', $fixture['taskSet']->id)
        ->where('recipe_id', $fixture['recipe']->id)
        ->update(['is_default' => false]);

    Livewire::actingAs($fixture['owner'])->test(ProductionCreate::class)
        ->set('recipeId', (string) $fixture['recipe']->id)
        ->assertSet('taskSetId', (string) $fixture['taskSet']->id);
});

it('loads the only applicable batch size when the product has no explicit default', function (): void {
    $fixture = productionCreateFixture();
    DB::table('production_batch_preset_recipe')
        ->where('production_batch_preset_id', $fixture['preset']->id)
        ->where('recipe_id', $fixture['recipe']->id)
        ->update(['is_default' => false]);

    Livewire::actingAs($fixture['owner'])->test(ProductionCreate::class)
        ->set('recipeId', (string) $fixture['recipe']->id)
        ->assertSet('presetId', (string) $fixture['preset']->id)
        ->assertSet('basisInputValue', '12');
});

it('previews scaled requirements, stock positions, shortages, and task dates without writing a production', function (): void {
    $fixture = productionCreateFixture();
    $fixture['owner']->update(['number_locale' => 'fr_FR']);
    WorkspaceIngredientCode::factory()->create([
        'workspace_id' => $fixture['workspace']->id,
        'ingredient_id' => $fixture['ingredient']->id,
        'material_code' => 'RM-OLIVE',
    ]);

    $page = Livewire::actingAs($fixture['owner'])->test(ProductionCreate::class)
        ->set('recipeId', (string) $fixture['recipe']->id)
        ->set('basisInputValue', '6')
        ->set('basisInputUnit', 'kg')
        ->set('expectedUnits', '20')
        ->set('plannedFor', '2026-08-10');

    $page->assertSee('Olive oil')
        ->assertSee('RM-OLIVE')
        ->assertSee('Soap box')
        ->assertSee('100,00%')
        ->assertSee('6.00 kg')
        ->assertSee('5.00 kg')
        ->assertSee('1.00 kg')
        ->assertSee('2026-08-11');

    expect($fixture['recipe']->productionRuns()->count())->toBe(0);
});

it('allows the user to edit a loaded preset and schedule one planned production', function (): void {
    $fixture = productionCreateFixture();

    $page = Livewire::actingAs($fixture['owner'])->test(ProductionCreate::class)
        ->set('recipeId', (string) $fixture['recipe']->id)
        ->set('basisInputValue', '6')
        ->set('expectedUnits', '20')
        ->set('plannedFor', null)->assertSet('plannedFor', '')
        ->set('plannedFor', '2026-08-10 00:00:00')->assertSet('plannedFor', '2026-08-10')
        ->call('plan')
        ->assertHasNoErrors()
        ->assertDispatched('app-notification', function (string $event, array $payload): bool {
            return $event === 'app-notification'
                && str_starts_with($payload['message'], __('production_bench.production.planned_success'))
                && $payload['type'] === 'success';
        });

    $production = $fixture['recipe']->productionRuns()->firstOrFail();

    expect($production->status)->toBe(ProductionRunStatus::Scheduled)
        ->and($production->planning_batch_number)->toBe('T00001')
        ->and($production->basis_quantity_grams)->toBe('6000.000000000')
        ->and($production->expected_units)->toBe(20)
        ->and($production->tasks()->count())->toBe(2)
        ->and(ProductionRunNumberSetting::query()->whereBelongsTo($fixture['workspace'])->sole()->next_planning_serial)->toBe(2)
        ->and($page->get('statusMessage'))->toContain($production->public_id);
});

it('requires a production date when planning while keeping drafts date-free', function (): void {
    $fixture = productionCreateFixture();

    Livewire::actingAs($fixture['owner'])->test(ProductionCreate::class)
        ->set('recipeId', (string) $fixture['recipe']->id)
        ->set('basisInputValue', '6')
        ->set('expectedUnits', '20')
        ->set('plannedFor', '')
        ->call('plan')
        ->assertHasErrors(['plannedFor' => 'required']);

    expect($fixture['recipe']->productionRuns()->count())->toBe(0);

    Livewire::actingAs($fixture['owner'])->test(ProductionCreate::class)
        ->set('recipeId', (string) $fixture['recipe']->id)
        ->set('basisInputValue', '6')
        ->set('expectedUnits', '20')
        ->set('plannedFor', '')
        ->call('saveDraft')
        ->assertHasNoErrors();

    expect($fixture['recipe']->productionRuns()->sole()->planned_for)->toBeNull();
});

it('warns about a non-working production date but keeps the date explicit', function (): void {
    $fixture = productionCreateFixture();
    $fixture['workspace']->update(['production_works_on_weekends' => false]);

    Livewire::actingAs($fixture['owner'])->test(ProductionCreate::class)
        ->set('recipeId', (string) $fixture['recipe']->id)
        ->set('plannedFor', '2026-08-09')
        ->assertSee(__('production_bench.production.non_working_date'));
});

it('keeps the planning form read-only after the bench is cancelled', function (): void {
    $fixture = productionCreateFixture();
    $fixture['workspace']->productionEntitlement()->update([
        'status' => 'cancelled',
        'cancelled_at' => now(),
    ]);

    Livewire::actingAs($fixture['owner'])->test(ProductionCreate::class)
        ->set('recipeId', (string) $fixture['recipe']->id)
        ->set('plannedFor', '2026-08-10')
        ->call('plan')
        ->assertHasErrors('production_bench');

    expect($fixture['recipe']->productionRuns()->count())->toBe(0);
});

/** @return array{owner: User, workspace: Workspace, family: ProductFamily, recipe: Recipe, version: RecipeVersion, ingredient: Ingredient, packaging: PackagingItem, preset: ProductionBatchPreset, taskSet: ProductionTaskSet} */
function productionCreateFixture(): array
{
    $owner = User::factory()->create();
    $workspace = Workspace::factory()->for($owner, 'owner')->create();
    WorkspaceProductionEntitlement::factory()->for($workspace)->create();
    $family = ProductFamily::factory()->create([
        'slug' => 'create-soap-'.fake()->unique()->numberBetween(1, 999999),
        'calculation_basis' => 'initial_oils',
    ]);
    $recipe = productionCreateRecipe($workspace, $family, 'Workshop soap');
    $version = RecipeVersion::withoutGlobalScopes()
        ->where('recipe_id', $recipe->id)
        ->whereNotNull('saved_at')
        ->firstOrFail();
    $ingredient = Ingredient::factory()->create(['display_name' => 'Olive oil']);
    $phase = RecipePhase::factory()->for($version)->create([
        'owner_type' => OwnerType::Workspace,
        'owner_id' => $workspace->id,
        'workspace_id' => $workspace->id,
        'visibility' => Visibility::Private,
        'name' => 'Oils',
        'slug' => 'oils',
        'sort_order' => 1,
    ]);
    RecipeItem::factory()->for($version)->for($phase, 'recipePhase')->for($ingredient)->create([
        'owner_type' => OwnerType::Workspace,
        'owner_id' => $workspace->id,
        'workspace_id' => $workspace->id,
        'visibility' => Visibility::Private,
        'percentage' => '100.0000',
        'position' => 1,
    ]);
    $packaging = PackagingItem::factory()->for($workspace)->create(['name' => 'Soap box']);
    RecipeVersionPackagingItem::query()->create([
        'recipe_version_id' => $version->id,
        'packaging_item_id' => $packaging->id,
        'name' => 'Soap box',
        'components_per_unit' => '1.000',
        'position' => 1,
    ]);
    $lot = StockLot::factory()->released()->for($workspace)->for($ingredient)->create();
    StockMovement::factory()->for($lot, 'stockLot')->create([
        'workspace_id' => $workspace->id,
        'type' => StockMovementType::OpeningBalance,
        'quantity_delta' => '5000.000000000',
        'original_quantity' => '5',
        'original_unit' => 'kg',
    ]);
    $preset = ProductionBatchPreset::factory()->for($workspace)->create([
        'name' => 'Default soap batch',
        'basis_quantity_grams' => '12000.000000000',
        'basis_input_value' => '12.000000000',
        'basis_input_unit' => MassUnit::Kilogram,
        'expected_units' => 100,
        'is_active' => true,
    ]);
    $preset->recipes()->attach($recipe->id, ['is_default' => true]);
    $taskType = ProductionTaskType::factory()->for($workspace)->create([
        'name' => 'Cure',
        'default_duration_minutes' => 30,
    ]);
    $taskSet = ProductionTaskSet::factory()->for($workspace)->create([
        'name' => 'Soap workflow',
    ]);
    ProductionTaskSetItem::factory()->for($taskSet, 'taskSet')->for($taskType, 'taskType')->create([
        'position' => 1,
        'days_after_production' => 0,
    ]);
    $secondType = ProductionTaskType::factory()->for($workspace)->create(['name' => 'Release']);
    ProductionTaskSetItem::factory()->for($taskSet, 'taskSet')->for($secondType, 'taskType')->create([
        'position' => 2,
        'days_after_production' => 1,
    ]);
    app(SyncProductionTaskSetProducts::class)->handle(
        actor: $owner,
        workspace: $workspace,
        taskSet: $taskSet,
        recipeIds: [$recipe->id],
        defaultRecipeId: $recipe->id,
    );

    return compact('owner', 'workspace', 'family', 'recipe', 'version', 'ingredient', 'packaging', 'preset', 'taskSet');
}

function productionCreateRecipe(Workspace $workspace, ProductFamily $family, string $name, bool $unpublished = false): Recipe
{
    $recipe = Recipe::factory()->for($family, 'productFamily')->create([
        'owner_type' => OwnerType::Workspace,
        'owner_id' => $workspace->id,
        'workspace_id' => $workspace->id,
        'visibility' => Visibility::Private,
        'name' => $name,
    ]);
    RecipeVersion::factory()->for($recipe)->create([
        'owner_type' => OwnerType::Workspace,
        'owner_id' => $workspace->id,
        'workspace_id' => $workspace->id,
        'visibility' => Visibility::Private,
        'saved_at' => $unpublished ? null : now(),
        'batch_mass_grams' => '1000.000000000',
        'manufacturing_mode' => 'blend_only',
    ]);

    return $recipe;
}

it('creates a draft production without a date and keeps it scheduleable', function (): void {
    $fixture = productionCreateFixture();

    $page = Livewire::actingAs($fixture['owner'])->test(ProductionCreate::class)
        ->set('recipeId', (string) $fixture['recipe']->id)
        ->set('basisInputValue', '5')
        ->set('expectedUnits', '30')
        ->call('saveDraft')
        ->assertHasNoErrors()
        ->assertDispatched('app-notification', function (string $event, array $payload): bool {
            return $event === 'app-notification'
                && str_starts_with($payload['message'], __('production_bench.production.draft_saved'))
                && $payload['type'] === 'success';
        });

    $production = $fixture['recipe']->productionRuns()->firstOrFail();

    expect($production->status)->toBe(ProductionRunStatus::Draft)
        ->and($production->planned_for)->toBeNull()
        ->and($production->planning_batch_number)->toBe('T00001')
        ->and($production->requirements()->count())->toBeGreaterThan(0)
        ->and($production->tasks()->count())->toBe(0);

    ProductionRun::factory()->for($fixture['workspace'])->create([
        'status' => ProductionRunStatus::Scheduled,
        'planned_for' => '2026-09-15',
    ]);

    // Schedule the draft from the index without blocking an over-capacity date.
    $page = Livewire::actingAs($fixture['owner'])->test(ProductionIndex::class)
        ->mountAction('scheduleDraft', ['productionId' => $production->id])
        ->fillForm(['planned_for' => null])->callMountedAction()->assertHasFormErrors(['planned_for' => 'required'])
        ->fillForm(['planned_for' => '2026-09-13'])->callMountedAction()->assertHasFormErrors(['planned_for'])
        ->set('mountedActions.0.data.planned_for', '2026-09-15 00:00:00')
        ->assertFormFieldExists('planned_for', fn (DatePicker $field): bool => str_contains((string) $field->toHtml(), __('locations.capacity_warning')))
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertDispatched('app-notification');

    $production->refresh();

    expect($production->status)->toBe(ProductionRunStatus::Scheduled)
        ->and($production->planned_for->format('Y-m-d'))->toBe('2026-09-15')
        ->and($production->tasks()->count())->toBeGreaterThan(0);
});

it('shows draft as a scheduleable status in the list and does not require a date for creation', function (): void {
    $fixture = productionCreateFixture();

    $page = Livewire::actingAs($fixture['owner'])->test(ProductionIndex::class)
        ->assertSee(__('production_bench.production.status.draft'))
        ->assertDontSee(__('production_bench.production.schedule_draft'));

    Livewire::actingAs($fixture['owner'])->test(ProductionCreate::class)
        ->set('recipeId', (string) $fixture['recipe']->id)
        ->set('basisInputValue', '2')
        ->set('expectedUnits', '15')
        ->call('saveDraft')
        ->assertHasNoErrors();

    Livewire::actingAs($fixture['owner'])->test(ProductionIndex::class)
        ->assertSee(__('production_bench.production.schedule_draft'));
});

it('rejects scheduling a draft on a non-working day and shows the error on the detail banner', function (): void {
    $fixture = productionCreateFixture();
    $fixture['workspace']->update(['production_works_on_weekends' => false]);

    Livewire::actingAs($fixture['owner'])->test(ProductionCreate::class)
        ->set('recipeId', (string) $fixture['recipe']->id)
        ->set('basisInputValue', '2')
        ->set('expectedUnits', '15')
        ->call('saveDraft')
        ->assertHasNoErrors();

    $production = $fixture['recipe']->productionRuns()->firstOrFail();

    // 2026-08-09 is a Sunday; the workspace does not work weekends.
    Livewire::actingAs($fixture['owner'])->test(ProductionDetail::class, ['productionId' => $production->id])
        ->call('beginEditing')
        ->set('scheduleDate', '2026-08-09')
        ->call('scheduleProduction')
        ->assertHasErrors(['scheduleDate'])
        ->assertSee('The production date must be a working day.')
        ->call('finishEditing');

    expect($production->fresh()->status)->toBe(ProductionRunStatus::Draft);
});

it('requires a production date when scheduling a draft from the index', function (): void {
    $fixture = productionCreateFixture();

    Livewire::actingAs($fixture['owner'])->test(ProductionCreate::class)
        ->set('recipeId', (string) $fixture['recipe']->id)
        ->set('basisInputValue', '2')
        ->set('expectedUnits', '15')
        ->call('saveDraft')
        ->assertHasNoErrors();

    $production = $fixture['recipe']->productionRuns()->firstOrFail();

    Livewire::actingAs($fixture['owner'])->test(ProductionIndex::class)
        ->callAction('scheduleDraft', ['planned_for' => null], ['productionId' => $production->id])
        ->assertHasErrors();

    expect($production->fresh()->status)->toBe(ProductionRunStatus::Draft);
});

it('schedules a draft from the index through the scheduling modal', function (): void {
    $fixture = productionCreateFixture();

    Livewire::actingAs($fixture['owner'])->test(ProductionCreate::class)
        ->set('recipeId', (string) $fixture['recipe']->id)
        ->set('basisInputValue', '2')
        ->set('expectedUnits', '15')
        ->call('saveDraft')
        ->assertHasNoErrors();

    $production = $fixture['recipe']->productionRuns()->firstOrFail();

    Livewire::actingAs($fixture['owner'])->test(ProductionIndex::class)
        ->callAction('scheduleDraft', ['planned_for' => '2026-09-15'], ['productionId' => $production->id])
        ->assertHasNoErrors()
        ->assertDispatched('app-notification');

    expect($production->fresh()->status)->toBe(ProductionRunStatus::Scheduled)
        ->and($production->fresh()->planned_for->format('Y-m-d'))->toBe('2026-09-15');
});

it('refuses to open the index scheduling modal for another workspace production', function (): void {
    $fixture = productionCreateFixture();
    $foreign = ProductionRun::factory()->create(['status' => ProductionRunStatus::Draft]);

    Livewire::actingAs($fixture['owner'])->test(ProductionIndex::class)
        ->mountAction('scheduleDraft', ['productionId' => $foreign->id])
        ->assertNotFound();

    expect($foreign->fresh()->status)->toBe(ProductionRunStatus::Draft);
});

it('starts a new production on the formula linked from its saved formula page', function (): void {
    $fixture = productionCreateFixture();
    $foreignRecipe = Recipe::factory()->create();

    Livewire::withQueryParams(['recipe' => $fixture['recipe']->public_id])
        ->actingAs($fixture['owner'])
        ->test(ProductionCreate::class)
        ->assertSet('recipeId', (string) $fixture['recipe']->id);

    Livewire::withQueryParams(['recipe' => $foreignRecipe->public_id])
        ->actingAs($fixture['owner'])
        ->test(ProductionCreate::class)
        ->assertSet('recipeId', '');

    Livewire::withQueryParams(['recipe' => 'not-a-uuid'])
        ->actingAs($fixture['owner'])
        ->test(ProductionCreate::class)
        ->assertSet('recipeId', '');
});
