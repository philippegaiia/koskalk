<?php

use App\Enums\MediaAssetUsageRole;
use App\Enums\OwnerType;
use App\Models\Ingredient;
use App\Models\MediaAsset;
use App\Models\MediaAssetUsage;
use App\Models\PackagingItem;
use App\Models\ProductionBatch;
use App\Models\ProductionFormulaLine;
use App\Models\ProductionRun;
use App\Models\ProductSize;
use App\Models\Recipe;
use App\Models\RecipeItem;
use App\Models\RecipePhase;
use App\Models\RecipeVersion;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\FormulaSharingFixtures;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    if (Schema::hasIndex('recipe_versions', 'recipe_versions_recipe_id_unique')) {
        collapseRecipeMigration()->down();
    }
});

it('previews without writing', function (): void {
    [$recipe, $current, $saved] = collapseRecipeFixture();

    $this->artisan('recipes:collapse-formula-versions')
        ->expectsOutputToContain('Preview: 1 kept, 1 removable, 0 skipped.')
        ->assertSuccessful();

    expect($recipe->versions()->withoutGlobalScopes()->count())->toBe(2)
        ->and($current->fresh()->saved_at)->toBeNull()
        ->and($saved->fresh())->not->toBeNull();
});

it('keeps the working copy and its newer costing', function (): void {
    [$recipe, $current, $saved] = collapseRecipeFixture();
    $current->update(['manufacturing_instructions' => '<p>Updated procedure.</p>']);
    $currentCosting = $current->costings()->create(['currency' => 'EUR']);
    $savedCosting = $saved->costings()->create(['currency' => 'EUR']);
    foreach ([[$current, $currentCosting, '13.50'], [$saved, $savedCosting, '7.00']] as [$version, $costing, $price]) {
        $costing->items()->create([
            'ingredient_id' => $version->items()->withoutGlobalScopes()->sole()->ingredient_id,
            'phase_key' => 'phase_a', 'position' => 1, 'price_per_kg' => $price,
        ]);
    }

    $this->artisan('recipes:collapse-formula-versions')
        ->expectsOutputToContain("Old saved-copy costing to drop for 1 recipe, keeping the working copy costing: {$recipe->id} (Old lotion).")
        ->assertSuccessful();
    expect($savedCosting->fresh())->not->toBeNull();

    $this->artisan('recipes:collapse-formula-versions', ['--apply' => true])
        ->expectsOutputToContain("Old saved-copy costing dropped for 1 recipe, keeping the working copy costing: {$recipe->id} (Old lotion).")
        ->assertSuccessful();

    $remaining = $recipe->versions()->withoutGlobalScopes()->sole();
    expect($remaining->id)->toBe($current->id)
        ->and($remaining->saved_at->toISOString())->toBe($saved->saved_at->toISOString())
        ->and($remaining->manufacturing_instructions)->toBe('<p>Updated procedure.</p>')
        ->and($remaining->costings()->sole()->id)->toBe($currentCosting->id)
        ->and((float) $remaining->costings()->sole()->items()->sole()->price_per_kg)->toBe(13.5);
});

it('repoints batches, runs and shares', function (): void {
    config(['workspaces.formula_sharing.enabled' => true, 'workspaces.collaboration_enabled' => true]);
    $fixture = FormulaSharingFixtures::offer('cosmetic', options: []);
    $recipe = $fixture['recipe'];
    $current = $fixture['saved'];
    $saved = legacyCopyForCollapse($current);
    $fixture['share']->update(['source_version_id' => $saved->id]);
    $batch = ProductionBatch::factory()->for($recipe)->for($saved, 'recipeVersion')->for($fixture['owner'])->create([
        'workspace_id' => $fixture['source']->id,
    ]);
    $run = ProductionRun::factory()->for($fixture['source'])->for($recipe)->for($saved, 'recipeVersion')->create([
        'recipe_name_snapshot' => $recipe->name, 'formula_snapshot_completed_at' => now(),
    ]);
    ProductionFormulaLine::factory()->for($run, 'productionRun')->create();

    $this->artisan('recipes:collapse-formula-versions', ['--apply' => true])->assertSuccessful();

    expect($batch->fresh()->recipe_version_id)->toBe($current->id)
        ->and($run->fresh()->recipe_version_id)->toBe($current->id)
        ->and($fixture['share']->fresh()->source_version_id)->toBe($current->id);
    $this->actingAs($fixture['owner'])->get(route('production-batches.show', $batch))->assertOk();
    $this->actingAs($fixture['recipient']->owner)->get(route('formula-shares.show', $fixture['share']))->assertOk();
});

it('leaves no orphan rows', function (): void {
    [$recipe, $current, $saved] = collapseRecipeFixture();
    $size = ProductSize::factory()->for($recipe)->create();
    $saved->productSizes()->attach($size);
    $saved->packagingItems()->create([
        'product_size_id' => $size->id,
        'packaging_item_id' => PackagingItem::factory()->create(['workspace_id' => $recipe->workspace_id])->id,
        'name' => 'Bottle', 'components_per_unit' => 1, 'position' => 1,
    ]);
    $asset = MediaAsset::factory()->ready()->create(['workspace_id' => $recipe->workspace_id]);
    MediaAssetUsage::query()->create([
        'media_asset_id' => $asset->id, 'usable_type' => $saved->getMorphClass(),
        'usable_id' => $saved->id, 'role' => MediaAssetUsageRole::RecipeSop,
    ]);
    $costing = $saved->costings()->create(['currency' => 'EUR']);

    $this->artisan('recipes:collapse-formula-versions', ['--apply' => true])
        ->doesntExpectOutputToContain('Old saved-copy costing')
        ->assertSuccessful();

    foreach (['recipe_phases', 'recipe_items', 'recipe_version_costings', 'recipe_version_packaging_items', 'recipe_version_product_sizes'] as $table) {
        expect(DB::table($table)->where('recipe_version_id', $saved->id)->exists())->toBeFalse();
    }
    expect($costing->fresh()->recipe_version_id)->toBe($current->id)
        ->and(MediaAssetUsage::query()->where('usable_type', $saved->getMorphClass())->where('usable_id', $saved->id)->exists())->toBeFalse()
        ->and($asset->fresh())->not->toBeNull();
});

it('promotes a lone unsaved formula row to the working copy', function (): void {
    $workspace = Workspace::factory()->create();
    $recipe = Recipe::factory()->for($workspace)->create();
    $only = RecipeVersion::factory()->for($recipe)->for($workspace)->create([
        'owner_type' => OwnerType::Workspace, 'owner_id' => $workspace->id, 'is_current' => false, 'saved_at' => null,
    ]);

    $this->artisan('recipes:collapse-formula-versions', ['--apply' => true])
        ->expectsOutputToContain('Applied: 1 kept, 0 removed, 0 skipped.')
        ->assertSuccessful();

    expect($only->fresh()->is_current)->toBeTrue()
        ->and($only->fresh()->saved_at)->toBeNull();
});

it('skips a recipe whose working formula differs', function (): void {
    [$recipe, $current] = collapseRecipeFixture();
    $current->items()->withoutGlobalScopes()->update(['percentage' => '95.0000']);

    $this->artisan('recipes:collapse-formula-versions', ['--apply' => true])
        ->expectsOutputToContain('1 skipped.')
        ->assertFailed();

    expect($recipe->versions()->withoutGlobalScopes()->count())->toBe(2);
});

it('refuses the unique index while duplicates remain', function (): void {
    [$recipe] = collapseRecipeFixture();
    $migration = collapseRecipeMigration();

    expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'recipes:collapse-formula-versions --apply');
    expect($recipe->versions()->withoutGlobalScopes()->count())->toBe(2);

    $this->artisan('recipes:collapse-formula-versions', ['--apply' => true])->assertSuccessful();
    $migration->up();
    expect(Schema::hasIndex('recipe_versions', 'recipe_versions_recipe_id_unique'))->toBeTrue();

    $migration->down();
    expect(Schema::hasIndex('recipe_versions', 'recipe_versions_recipe_id_unique'))->toBeFalse();
});

/** @return array{Recipe, RecipeVersion, RecipeVersion} */
function collapseRecipeFixture(): array
{
    $workspace = Workspace::factory()->create();
    $recipe = Recipe::factory()->for($workspace)->create(['name' => 'Old lotion']);
    $current = RecipeVersion::factory()->for($recipe)->for($workspace)->create([
        'version_number' => 2, 'owner_type' => OwnerType::Workspace, 'owner_id' => $workspace->id,
    ]);
    $phase = RecipePhase::factory()->for($current)->create(['slug' => 'phase_a', 'sort_order' => 1]);
    RecipeItem::factory()->for($current)->for($phase, 'recipePhase')->for(Ingredient::factory())->create([
        'percentage' => '100.0000', 'weight' => '1000.0000', 'position' => 1,
    ]);

    return [$recipe, $current, legacyCopyForCollapse($current)];
}

function legacyCopyForCollapse(RecipeVersion $current): RecipeVersion
{
    $savedAt = $current->saved_at ?? now()->subDay();
    $versionNumber = $current->version_number;
    $current->update(['version_number' => $versionNumber + 1, 'saved_at' => null]);
    $saved = RecipeVersion::factory()->create([
        ...Arr::except($current->getAttributes(), ['id', 'public_id', 'created_at', 'updated_at', 'calculation_context', 'water_settings']),
        'calculation_context' => $current->calculation_context, 'water_settings' => $current->water_settings,
        'is_current' => false, 'version_number' => $versionNumber, 'saved_at' => $savedAt,
    ]);

    foreach ($current->phases()->withoutGlobalScopes()->get() as $phase) {
        $copy = RecipePhase::factory()->create([
            ...Arr::except($phase->getAttributes(), ['id', 'created_at', 'updated_at']),
            'recipe_version_id' => $saved->id,
        ]);
        foreach ($phase->items()->withoutGlobalScopes()->get() as $item) {
            RecipeItem::factory()->create([
                ...Arr::except($item->getAttributes(), ['id', 'created_at', 'updated_at']),
                'recipe_version_id' => $saved->id, 'recipe_phase_id' => $copy->id,
            ]);
        }
    }

    return $saved;
}

function collapseRecipeMigration(): object
{
    $path = glob(database_path('migrations/*_add_unique_recipe_id_to_recipe_versions.php'))[0] ?? null;

    return require (string) $path;
}
