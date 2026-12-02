<?php

use App\Actions\Production\CreateProductionDraft;
use App\Livewire\Dashboard\RecipeWorkbench;
use App\Livewire\ProductionBench\Production\ProductionCreate;
use App\Models\Ingredient;
use App\Models\ProductFamily;
use App\Models\ProductType;
use App\Models\Recipe;
use App\Models\RecipeVersion;
use App\Models\RecipeVersionCosting;
use App\Models\User;
use App\Models\WorkspaceProductionEntitlement;
use App\Services\FormulaShareSnapshotBuilder;
use App\Services\RecipeEditingService;
use App\Services\RecipeMutationGuard;
use App\Services\RecipeWorkbenchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

it('keeps one version row when a new formula is saved', function (): void {
    [$user, $family, $payload] = singleFormulaFixture();

    $version = app(RecipeWorkbenchService::class)->publish($user, $family, $payload);
    $versions = RecipeVersion::withoutGlobalScopes()->where('recipe_id', $version->recipe_id);

    expect($versions->count())->toBe(1)
        ->and($version->is_current)->toBeTrue()
        ->and($version->saved_at)->not->toBeNull();
});

it('updates the same row on every save', function (): void {
    [$user, $family, $payload] = singleFormulaFixture();
    $service = app(RecipeWorkbenchService::class);
    $first = $service->publish($user, $family, $payload);
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($first->recipe_id);
    $payload['phase_items']['phase_a'][0]['percentage'] = 75;
    $payload['phase_items']['phase_a'][1]['percentage'] = 25;
    $this->travel(1)->minute();

    $second = $service->publish($user, $family, $payload, $recipe);

    expect($second->id)->toBe($first->id)
        ->and($second->version_number)->toBe($first->version_number)
        ->and($second->saved_at->greaterThan($first->saved_at))->toBeTrue()
        ->and($recipe->versions()->withoutGlobalScopes()->count())->toBe(1)
        ->and($second->items()->withoutGlobalScopes()->orderBy('position')->pluck('percentage')->map(fn ($value): float => (float) $value)->all())
        ->toBe([75.0, 25.0]);
});

it('keeps costing edited after the last save', function (): void {
    [$user, $family, $payload] = singleFormulaFixture();
    $service = app(RecipeWorkbenchService::class);
    $version = $service->publish($user, $family, $payload);
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($version->recipe_id);
    $ingredientId = $payload['phase_items']['phase_a'][0]['ingredient_id'];
    $service->saveCosting($user, $recipe, ['items' => [[
        'ingredient_id' => $ingredientId, 'phase_key' => 'phase_a', 'position' => 1, 'price_per_kg' => 12.5,
    ]]]);
    $costing = RecipeVersionCosting::query()->where('recipe_version_id', $version->id)->sole();
    $itemIds = $costing->items()->orderBy('id')->pluck('id')->all();

    $saved = $service->publish($user, $family, $payload, $recipe);
    $remaining = RecipeVersionCosting::query()->whereIn('recipe_version_id', $recipe->versions()->withoutGlobalScopes()->select('id'))->sole();

    expect($saved->id)->toBe($version->id)
        ->and($remaining->id)->toBe($costing->id)
        ->and($remaining->items()->orderBy('id')->pluck('id')->all())->toBe($itemIds)
        ->and((float) $remaining->items()->where('ingredient_id', $ingredientId)->sole()->price_per_kg)->toBe(12.5);
});

it('updates one price without replacing ingredient or packaging costing rows', function (): void {
    [$user, $family, $payload] = singleFormulaFixture();
    $service = app(RecipeWorkbenchService::class);
    $version = $service->publish($user, $family, $payload);
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($version->recipe_id);
    $costingPayload = [
        'items' => [
            ['ingredient_id' => $payload['phase_items']['phase_a'][0]['ingredient_id'], 'phase_key' => 'phase_a', 'position' => 1, 'price_per_kg' => 12],
            ['ingredient_id' => $payload['phase_items']['phase_a'][1]['ingredient_id'], 'phase_key' => 'phase_a', 'position' => 2, 'price_per_kg' => 8],
        ],
        'packaging_items' => [
            ['name' => 'Bottle', 'unit_cost' => 2, 'components_per_unit' => 1],
            ['name' => 'Bottle', 'unit_cost' => 3, 'components_per_unit' => 2],
        ],
    ];
    $service->saveCosting($user, $recipe, $costingPayload);
    $costing = RecipeVersionCosting::query()->where('recipe_version_id', $version->id)->sole();
    $itemIds = $costing->items()->orderBy('position')->pluck('id')->all();
    $unchangedItem = $costing->items()->where('position', 2)->sole();
    $packaging = $costing->packagingItems()->orderBy('id')->get()->toArray();
    $costingPayload['items'][0]['price_per_kg'] = 13;
    $this->travel(1)->minute();

    $service->saveCosting($user, $recipe, $costingPayload);

    $updated = $costing->items()->orderBy('position')->get();
    expect($updated->modelKeys())->toBe($itemIds)
        ->and($updated->map(fn ($item): float => (float) $item->price_per_kg)->all())->toBe([13.0, 8.0])
        ->and($unchangedItem->fresh()->updated_at->equalTo($unchangedItem->updated_at))->toBeTrue()
        ->and($costing->packagingItems()->orderBy('id')->get()->toArray())->toBe($packaging);
});

it('rejects a stale second tab after a save', function (): void {
    [$user, $family, $payload] = singleFormulaFixture();
    $service = app(RecipeWorkbenchService::class);
    $version = $service->publish($user, $family, $payload);
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($version->recipe_id);
    $token = (string) Str::uuid();
    $state = app(RecipeEditingService::class)->acquire($recipe, $user, $token);
    $submit = fn (string $name): RecipeVersion => app(RecipeMutationGuard::class)->run(
        $recipe, $user, $token, $state['recipe_revision'], $version->id,
        fn (Recipe $locked): RecipeVersion => $service->publish($user, $family, array_replace($payload, ['name' => $name]), $locked),
        expectedCostingRevision: $state['costing_revision'],
    );

    expect($submit('First tab')->id)->toBe($version->id);
    try {
        $submit('Second tab');
        $this->fail('The stale edit was accepted.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('edit_revision');
    }

    expect($recipe->fresh()->name)->toBe('First tab');
});

it('keeps a duplicated formula as a draft', function (): void {
    [$user, $family, $payload] = singleFormulaFixture();
    $service = app(RecipeWorkbenchService::class);
    $version = $service->publish($user, $family, $payload);
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($version->recipe_id);
    $workspace = $user->company();
    WorkspaceProductionEntitlement::factory()->for($workspace)->create();
    config(['workspaces.formula_sharing.enabled' => true]);

    $duplicate = $service->duplicateRecipe($user, $recipe);
    $duplicateRecipe = Recipe::withoutGlobalScopes()->findOrFail($duplicate->recipe_id);

    expect($duplicate->saved_at)->toBeNull()
        ->and($duplicateRecipe->hasSavedFormula())->toBeFalse();
    Livewire::actingAs($user)->test(ProductionCreate::class)
        ->assertViewHas('recipes', fn ($recipes): bool => $recipes->contains('id', $recipe->id)
            && ! $recipes->contains('id', $duplicate->recipe_id));
    expect(fn () => app(FormulaShareSnapshotBuilder::class)->capture($user, $duplicateRecipe, $workspace, []))
        ->toThrow(ValidationException::class);
});

it('refuses an incomplete draft over a saved formula', function (): void {
    [$user, $family, $payload] = singleFormulaFixture();
    $version = app(RecipeWorkbenchService::class)->publish($user, $family, $payload);
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($version->recipe_id);
    $items = $version->items()->withoutGlobalScopes()->orderBy('position')->pluck('percentage')->all();
    $payload['phase_items']['phase_a'][0]['percentage'] = 50;
    $this->travel(1)->minute();

    Livewire::actingAs($user)->test(RecipeWorkbench::class, ['recipe' => $recipe])
        ->call('beginEditing', (string) Str::uuid())
        ->call('save', $payload)
        ->assertReturned(fn (array $response): bool => ! $response['ok'] && isset($response['errors']['formula']));

    expect($version->fresh()->saved_at->equalTo($version->saved_at))->toBeTrue()
        ->and($version->items()->withoutGlobalScopes()->orderBy('position')->pluck('percentage')->all())->toBe($items);
});

it('still saves a draft for a formula that was never saved', function (): void {
    [$user, $family, $payload] = singleFormulaFixture();
    $service = app(RecipeWorkbenchService::class);
    $saved = $service->publish($user, $family, $payload);
    $duplicate = $service->duplicateRecipe($user, Recipe::withoutGlobalScopes()->findOrFail($saved->recipe_id));
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($duplicate->recipe_id);
    $payload['phase_items']['phase_a'][0]['percentage'] = 50;

    Livewire::actingAs($user)->test(RecipeWorkbench::class, ['recipe' => $recipe])
        ->call('beginEditing', (string) Str::uuid())
        ->call('save', $payload)
        ->assertReturned(fn (array $response): bool => $response['ok']);

    expect($duplicate->fresh()->saved_at)->toBeNull()
        ->and((float) $duplicate->items()->withoutGlobalScopes()->where('position', 1)->sole()->percentage)->toBe(50.0);
});

it('autosaves the procedure without touching the saved formula', function (): void {
    [$user, $family, $payload] = singleFormulaFixture();
    $version = app(RecipeWorkbenchService::class)->publish($user, $family, $payload + [
        'manufacturing_instructions' => '<p>Original procedure.</p>',
    ]);
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($version->recipe_id);
    $workspace = $user->company();
    WorkspaceProductionEntitlement::factory()->for($workspace)->create();
    $run = app(CreateProductionDraft::class)->handle(
        actor: $user, workspace: $workspace, recipe: $recipe, basisInputValue: '500', basisInputUnit: 'g',
        expectedUnits: 1, idempotencyKey: 'before-procedure-autosave',
    );
    $items = $version->items()->withoutGlobalScopes()->orderBy('position')->get()->toArray();
    $this->travel(2)->minutes();

    Livewire::actingAs($user)->test(RecipeWorkbench::class, ['recipe' => $recipe])
        ->call('beginEditing', (string) Str::uuid())
        ->set('data.manufacturing_instructions', '<p>Updated procedure.</p>')
        ->call('saveRecipeContent')
        ->assertReturned(fn (array $response): bool => $response['ok']);

    $updated = $version->fresh();
    expect($updated->manufacturing_instructions)->toBe('<p>Updated procedure.</p>')
        ->and($updated->saved_at)->not->toBeNull()
        ->and($updated->saved_at?->toISOString())->toBe($version->saved_at?->toISOString())
        ->and($updated->items()->withoutGlobalScopes()->orderBy('position')->get()->toArray())->toBe($items)
        ->and($run->fresh()->formula_context_snapshot['manufacturing_procedure_html'])->toBe('<p>Original procedure.</p>');
});

it('locks product type after the first save only', function (): void {
    [$user, $family, $payload] = singleFormulaFixture();
    $service = app(RecipeWorkbenchService::class);
    $initialTypeId = $payload['product_type_id'];
    $newType = ProductType::factory()->create(['product_family_id' => $family->id]);
    $version = $service->save($user, $family, $payload);
    $recipe = Recipe::withoutGlobalScopes()->findOrFail($version->recipe_id);

    $service->save($user, $family, array_replace($payload, ['product_type_id' => $newType->id]), $recipe);
    expect($recipe->fresh()->product_type_id)->toBe($newType->id);
    $service->publish($user, $family, array_replace($payload, ['product_type_id' => $newType->id]), $recipe->fresh());
    try {
        $service->publish($user, $family, array_replace($payload, ['product_type_id' => $initialTypeId]), $recipe->fresh());
        $this->fail('The saved product type was changed.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('product_type_id');
    }

    expect($recipe->fresh()->product_type_id)->toBe($newType->id);
});

/** @return array{User, ProductFamily, array<string, mixed>} */
function singleFormulaFixture(): array
{
    $user = User::factory()->create();
    $family = ProductFamily::factory()->create(['name' => 'Cosmetic', 'slug' => 'cosmetic', 'calculation_basis' => 'total_formula']);
    $ingredients = Ingredient::factory()->count(2)->create();

    return [$user, $family, [
        'name' => 'Body lotion', 'product_type_id' => testProductTypeIdForFamily('cosmetic'),
        'oil_unit' => 'g', 'oil_weight' => 500, 'manufacturing_mode' => 'blend_only',
        'exposure_mode' => 'leave_on', 'regulatory_regime' => 'none', 'editing_mode' => 'percentage',
        'phases' => [['key' => 'phase_a', 'name' => 'Phase A']],
        'phase_items' => ['phase_a' => [
            ['ingredient_id' => $ingredients[0]->id, 'percentage' => 60],
            ['ingredient_id' => $ingredients[1]->id, 'percentage' => 40],
        ]],
    ]];
}
