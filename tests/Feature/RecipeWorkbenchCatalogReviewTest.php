<?php

use App\Enums\OwnerType;
use App\Enums\Visibility;
use App\Enums\WorkspaceMemberRole;
use App\Livewire\Dashboard\RecipeWorkbench;
use App\Models\Ingredient;
use App\Models\Plan;
use App\Models\ProductFamily;
use App\Models\Recipe;
use App\Models\RecipeItem;
use App\Models\RecipePhase;
use App\Models\RecipeVersion;
use App\Models\User;
use App\Models\UserEntitlement;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\RecipeWorkbenchVersionDataService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * @return array{workspace: Workspace, recipe: Recipe, version: RecipeVersion, changed: Ingredient, unchanged: Ingredient}
 */
function catalogReviewFormula(array $recipeAttributes = []): array
{
    Carbon::setTestNow('2026-11-01 09:00:00');
    $workspace = Workspace::factory()->create();
    $family = ProductFamily::factory()->create(['slug' => 'soap']);
    $recipe = Recipe::factory()->create(['workspace_id' => $workspace->id, 'product_family_id' => $family->id, ...$recipeAttributes]);
    $version = RecipeVersion::factory()->create([
        'recipe_id' => $recipe->id,
        'workspace_id' => $workspace->id,
        'is_current' => true,
        'catalog_reviewed_at' => '2026-11-02 09:00:00',
    ]);
    $tenancy = ['owner_type' => OwnerType::Workspace, 'owner_id' => $workspace->id, 'workspace_id' => $workspace->id, 'visibility' => Visibility::Private];
    $phase = RecipePhase::factory()->for($version)->create([...$tenancy, 'name' => 'Oils', 'slug' => 'saponified_oils']);
    $platform = ['owner_type' => null, 'owner_id' => null, 'workspace_id' => null];
    $changed = Ingredient::factory()->create([...$platform, 'display_name' => 'Olive oil']);
    $unchanged = Ingredient::factory()->create([...$platform, 'display_name' => 'Coconut oil']);

    foreach ([$changed, $unchanged] as $position => $ingredient) {
        RecipeItem::factory()->for($version)->for($phase, 'recipePhase')->for($ingredient)->create([...$tenancy, 'position' => $position + 1, 'percentage' => 50]);
    }

    Carbon::setTestNow('2026-11-03 09:00:00');
    $changed->update(['inci_name' => 'Olea Europaea Fruit Oil (revised)']);
    $unchanged->update(['info_markdown' => 'New guidance only']);
    Carbon::setTestNow('2026-11-04 09:00:00');

    return compact('workspace', 'recipe', 'version', 'changed', 'unchanged');
}

it('lists only the linked ingredients that changed after the last review', function (): void {
    ['recipe' => $recipe, 'version' => $version, 'changed' => $changed] = catalogReviewFormula();
    $service = app(RecipeWorkbenchVersionDataService::class);

    $fromLoadedRelations = $service->currentVersionPayload($recipe)['catalogReview'];
    $fromDatabase = $service->catalogReviewStateForVersion($version->fresh());

    foreach ([$fromLoadedRelations, $fromDatabase] as $review) {
        expect($review['needs_review'])->toBeTrue()
            ->and($review['message'])->toBe(__('workbench.catalog_review.needs_review'))
            ->and($review['changed_ingredients'])->toHaveCount(1)
            ->and($review['changed_ingredients'][0]['ingredient_id'])->toBe($changed->id)
            ->and($review['changed_ingredients'][0]['name'])->toBe('Olive oil')
            ->and(Carbon::parse($review['changed_ingredients'][0]['changed_at'])->equalTo('2026-11-03 09:00:00'))->toBeTrue();
    }
});

it('asks for a first review without listing every ingredient when none was recorded', function (): void {
    ['version' => $version] = catalogReviewFormula();
    $version->forceFill(['catalog_reviewed_at' => null])->save();

    $review = app(RecipeWorkbenchVersionDataService::class)->catalogReviewStateForVersion($version->fresh());

    expect($review['needs_review'])->toBeTrue()
        ->and($review['changed_ingredients'])->toBe([])
        ->and($review['message'])->toBe(__('workbench.catalog_review.never_reviewed'));
});

it('records a review without saving the formula and advances the editing revision', function (): void {
    ['workspace' => $workspace, 'recipe' => $recipe, 'version' => $version] = catalogReviewFormula();
    $this->actingAs($workspace->owner);

    Livewire::test(RecipeWorkbench::class, ['recipe' => $recipe])
        ->call('beginEditing', (string) Str::uuid())
        ->call('markCatalogReviewed')
        ->assertReturned(fn (array $response): bool => $response['ok']
            && $response['catalogReview']['needs_review'] === false
            && $response['catalogReview']['changed_ingredients'] === []
            && $response['editing']['recipe_revision'] === 1)
        ->assertSet('expectedRecipeRevision', 1);

    expect($version->fresh()->catalog_reviewed_at->equalTo('2026-11-04 09:00:00'))->toBeTrue()
        ->and($version->fresh()->saved_at?->toDateTimeString())->toBe($version->saved_at?->toDateTimeString());
});

it('refuses to record a review on a locked formula', function (): void {
    ['workspace' => $workspace, 'recipe' => $recipe, 'version' => $version] = catalogReviewFormula(['locked_at' => now()]);
    $this->actingAs($workspace->owner);

    Livewire::test(RecipeWorkbench::class, ['recipe' => $recipe])
        ->call('beginEditing', (string) Str::uuid())
        ->call('markCatalogReviewed')
        ->assertReturned(fn (array $response): bool => ! $response['ok'] && $response['message'] === __('editing.formula_locked'));

    expect($version->fresh()->catalog_reviewed_at->toDateTimeString())->toBe('2026-11-02 09:00:00')
        ->and((int) $recipe->fresh()->edit_revision)->toBe(0);
});

it('refuses to record a review from a stale tab', function (): void {
    ['workspace' => $workspace, 'recipe' => $recipe, 'version' => $version] = catalogReviewFormula();
    $this->actingAs($workspace->owner);
    $component = Livewire::test(RecipeWorkbench::class, ['recipe' => $recipe])
        ->call('beginEditing', (string) Str::uuid());
    $recipe->increment('edit_revision');

    $component->call('markCatalogReviewed')
        ->assertReturned(fn (array $response): bool => ! $response['ok'] && isset($response['errors']['edit_revision']));

    expect($version->fresh()->catalog_reviewed_at->toDateTimeString())->toBe('2026-11-02 09:00:00');
});

it('refuses to let a workspace viewer record a review', function (): void {
    ['workspace' => $workspace, 'recipe' => $recipe, 'version' => $version] = catalogReviewFormula();
    UserEntitlement::factory()->for($workspace->owner)->for(Plan::factory()->create(['allows_collaboration' => true]))->create();
    $viewer = User::factory()->create(['email_verified_at' => now(), 'active_workspace_id' => $workspace->id]);
    WorkspaceMember::factory()->for($workspace)->for($viewer)->create(['role' => WorkspaceMemberRole::Viewer]);
    $this->actingAs($viewer);

    Livewire::test(RecipeWorkbench::class, ['recipe' => $recipe])
        ->call('markCatalogReviewed')
        ->assertForbidden();

    expect($version->fresh()->catalog_reviewed_at->toDateTimeString())->toBe('2026-11-02 09:00:00');
});
