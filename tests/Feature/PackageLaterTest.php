<?php

use App\Actions\Production\AssignProductionBatchNumbers;
use App\Actions\Production\CompleteProduction;
use App\Actions\Production\CreateProductionDraft;
use App\Actions\Production\PackageBulkProduction;
use App\Actions\Production\PrepareProductionStock;
use App\Actions\Production\ReleaseOutputLot;
use App\Actions\Production\SaveProductionActuals;
use App\Actions\Production\StartProduction;
use App\Enums\PackedLotSuffix;
use App\Enums\ProductionRequirementKind;
use App\Enums\ProductionRunStatus;
use App\Enums\StockMovementType;
use App\Models\Ingredient;
use App\Models\PackagingItem;
use App\Models\ProductFamily;
use App\Models\ProductionRunNumberSetting;
use App\Models\ProductSize;
use App\Models\Recipe;
use App\Models\RecipeVersion;
use App\Models\StockLot;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceProductionEntitlement;
use App\Services\Production\PackedLotCodeGenerator;
use App\Services\RecipeWorkbenchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\ProductionEditingFixture;

uses(RefreshDatabase::class);

it('checks the final truncated packed code when the same long SKU is packed again', function (): void {
    $workspace = Workspace::factory()->create();
    ProductionRunNumberSetting::query()->create(['workspace_id' => $workspace->id, 'packed_lot_suffix' => PackedLotSuffix::Sku]);
    $batch = str_repeat('B', 60);
    $sku = str_repeat('S', 32);
    $size = ProductSize::factory()->make(['sku' => $sku]);
    $generator = app(PackedLotCodeGenerator::class);
    $first = $generator->suggest($workspace, $batch, $size);
    StockLot::factory()->for($workspace)->create(['internal_lot_code' => strtolower($first)]);

    expect($first)->toBe(substr($batch, 0, 31).'-'.$sku)
        ->and($generator->suggest($workspace, $batch, $size))->toBe(substr($batch, 0, 29).'-'.$sku.'-2');
});

it('plans bulk without choosing a size or reserving packaging', function (): void {
    $workspace = Workspace::factory()->create();
    WorkspaceProductionEntitlement::factory()->for($workspace)->create();
    $product = Recipe::factory()->for($workspace)->for(ProductFamily::factory()->state(['calculation_basis' => 'total_formula']))->create();
    $version = RecipeVersion::factory()->for($product)->for($workspace)->create(['saved_at' => now(), 'manufacturing_mode' => 'blend_only']);
    $sizes = ProductSize::factory()->count(2)->for($product)->create();
    $version->productSizes()->attach($sizes->modelKeys());
    $packaging = $version->packagingItems()->create([
        'product_size_id' => $sizes->last()->id,
        'name' => 'Travel-size carton',
        'components_per_unit' => '1',
        'position' => 1,
    ]);

    $plan = fn () => app(CreateProductionDraft::class)->handle(
        actor: $workspace->owner,
        workspace: $workspace,
        recipe: $product,
        basisInputValue: '1',
        basisInputUnit: 'kg',
        expectedUnits: 1,
        idempotencyKey: 'bulk',
        packageLater: true,
    );
    expect($plan)->toThrow(ValidationException::class, 'Travel-size carton');
    expect($workspace->productionRuns()->exists())->toBeFalse();

    $packaging->update(['packaging_item_id' => PackagingItem::factory()->for($workspace)->create()->id]);
    $run = $plan();

    expect($run->package_later)->toBeTrue()
        ->and($run->product_size_id)->toBeNull()
        ->and($run->requirements()->where('kind', ProductionRequirementKind::Packaging)->exists())->toBeFalse();
});

it('packages a run after the formula was saved again with a new size', function (): void {
    $owner = User::factory()->create();
    $family = ProductFamily::factory()->create(['slug' => 'cosmetic', 'calculation_basis' => 'total_formula']);
    $ingredient = Ingredient::factory()->create();
    $payload = [
        'name' => 'Lotion', 'product_type_id' => testProductTypeIdForFamily('cosmetic'),
        'oil_unit' => 'g', 'oil_weight' => 1000, 'manufacturing_mode' => 'blend_only',
        'exposure_mode' => 'leave_on', 'regulatory_regime' => 'none', 'editing_mode' => 'percentage',
        'phases' => [['key' => 'phase_a', 'name' => 'Phase A']],
        'phase_items' => ['phase_a' => [['ingredient_id' => $ingredient->id, 'percentage' => 100]]],
        'product_sizes' => [[
            'key' => (string) Str::uuid(), 'name' => 'Original size',
            'declared_content_value' => 100, 'declared_content_unit' => 'g',
        ]],
    ];
    $workbench = app(RecipeWorkbenchService::class);
    $version = $workbench->publish($owner, $family, $payload);
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($version->recipe_id);
    $workspace = $owner->company();
    WorkspaceProductionEntitlement::factory()->for($workspace)->create();
    $run = app(CreateProductionDraft::class)->handle(
        actor: $owner, workspace: $workspace, recipe: $recipe, basisInputValue: '1', basisInputUnit: 'kg',
        expectedUnits: 1, idempotencyKey: 'before-size-change', status: ProductionRunStatus::Scheduled,
        plannedFor: today()->toDateString(), packageLater: true,
    );
    $originalLabel = $run->product_size_label_snapshot;
    $material = StockLot::factory()->for($workspace)->for($ingredient)->released()->create();
    StockMovement::factory()->for($material, 'stockLot')->create([
        'workspace_id' => $workspace->id, 'type' => StockMovementType::OpeningBalance, 'quantity_delta' => 1000,
    ]);
    app(PrepareProductionStock::class)->handle(
        actor: $owner, productionIds: [$run->id], idempotencyKey: 'reserve-before-size-change',
        editing: ProductionEditingFixture::command($owner, [$run->id]),
    );
    app(AssignProductionBatchNumbers::class)->handle(
        actor: $owner, workspace: $workspace, productionIds: [$run->id],
        editing: ProductionEditingFixture::command($owner, [$run->id]),
    );
    $run = app(StartProduction::class)->handle($owner, $run->fresh(), editing: ProductionEditingFixture::command($owner, $run->fresh()));
    app(SaveProductionActuals::class)->handle($owner, $run, [[
        'production_requirement_id' => $run->requirements()->where('ingredient_id', $ingredient->id)->sole()->id,
        'stock_lot_id' => $material->id, 'quantity' => '1000',
    ]], editing: ProductionEditingFixture::command($owner, $run));
    $run = app(CompleteProduction::class)->handle(
        actor: $owner, production: $run->fresh(), actualOutputQuantity: '1000', manufactureDate: today()->toDateString(),
        editing: ProductionEditingFixture::command($owner, $run->fresh()),
    );
    $bulk = $run->outputLot()->sole();
    app(ReleaseOutputLot::class)->handle($owner, $bulk, earlyReleaseConfirmed: true, editing: ProductionEditingFixture::command($owner, $bulk));

    $sizeKey = (string) Str::uuid();
    $payload['product_sizes'][] = [
        'key' => $sizeKey, 'name' => 'Travel size', 'declared_content_value' => 50, 'declared_content_unit' => 'g',
    ];
    $workbench->publish($owner, $family, $payload, $recipe);
    $size = $recipe->productSizes()->where('public_id', $sizeKey)->sole();
    $packaged = app(PackageBulkProduction::class)->handle(
        $owner, $run->fresh(), $size->public_id, 5, '250', (string) Str::uuid(),
        ProductionEditingFixture::command($owner, $run->fresh()),
    );

    expect($packaged->product_size_id)->toBe($size->id)
        ->and($packaged->product_size_label_snapshot)->toBe($size->label($owner->number_locale))
        ->and($run->fresh()->product_size_label_snapshot)->toBe($originalLabel);
});
