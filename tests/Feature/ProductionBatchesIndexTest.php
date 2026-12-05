<?php

use App\Enums\OwnerType;
use App\Enums\WorkspaceMemberRole;
use App\Livewire\Dashboard\ProductionBatchesIndex;
use App\Models\Plan;
use App\Models\ProductionBatch;
use App\Models\Recipe;
use App\Models\RecipeVersion;
use App\Models\User;
use App\Models\UserEntitlement;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * @return array{owner: User, workspace: Workspace, member: User, soap: Recipe, balm: Recipe}
 */
function batchesIndexFixture(WorkspaceMemberRole $role = WorkspaceMemberRole::Editor): array
{
    $owner = User::factory()->create();
    $workspace = Workspace::factory()->create(['owner_user_id' => $owner->id]);
    $owner->forceFill(['active_workspace_id' => $workspace->id])->save();
    UserEntitlement::factory()->create(['user_id' => $owner->id, 'plan_id' => Plan::factory()->create(['allows_collaboration' => true])->id]);
    $member = User::factory()->create(['active_workspace_id' => $workspace->id]);
    WorkspaceMember::factory()->create(['workspace_id' => $workspace->id, 'user_id' => $member->id, 'role' => $role]);
    $soap = Recipe::factory()->create(['name' => 'Lavender soap', 'workspace_id' => $workspace->id, 'owner_type' => OwnerType::Workspace, 'owner_id' => $workspace->id]);
    $balm = Recipe::factory()->create(['name' => 'Lip balm', 'workspace_id' => $workspace->id, 'owner_type' => OwnerType::Workspace, 'owner_id' => $workspace->id]);

    return compact('owner', 'workspace', 'member', 'soap', 'balm');
}

function batchesIndexBatch(Recipe $recipe, User $user, array $attributes = []): ProductionBatch
{
    $version = RecipeVersion::withoutGlobalScopes()->where('recipe_id', $recipe->id)->first()
        ?? RecipeVersion::factory()->create(['recipe_id' => $recipe->id, 'workspace_id' => $recipe->workspace_id, 'owner_type' => OwnerType::Workspace, 'owner_id' => $recipe->workspace_id]);

    return ProductionBatch::factory()->create([
        'workspace_id' => $recipe->workspace_id,
        'user_id' => $user->id,
        'recipe_id' => $recipe->id,
        'recipe_version_id' => $version->id,
        'recipe_name' => $recipe->name,
        ...$attributes,
    ]);
}

it('lists batch records from every formula of the selected company and nothing from others', function (): void {
    ['owner' => $owner, 'member' => $member, 'soap' => $soap, 'balm' => $balm] = batchesIndexFixture();
    batchesIndexBatch($soap, $member, ['production_batch_number' => 'B-SOAP-1']);
    batchesIndexBatch($balm, $owner, ['production_batch_number' => 'B-BALM-1']);
    ['soap' => $foreignSoap, 'owner' => $foreignOwner] = batchesIndexFixture();
    batchesIndexBatch($foreignSoap, $foreignOwner, ['production_batch_number' => 'B-FOREIGN-1']);

    $this->actingAs($member)
        ->get(route('production-batches.index'))
        ->assertOk()
        ->assertSee(route('production-batches.index'), false)
        ->assertSee(__('navigation.items.batches'))
        ->assertSee('B-SOAP-1')
        ->assertSee('B-BALM-1')
        ->assertSee(route('recipes.saved', ['recipe' => $soap, 'tab' => 'batches']), false)
        ->assertDontSee('B-FOREIGN-1');
});

it('filters batch records by product or batch number and by manufacture date', function (): void {
    ['member' => $member, 'soap' => $soap, 'balm' => $balm] = batchesIndexFixture();
    batchesIndexBatch($soap, $member, ['production_batch_number' => 'B-JUNE', 'manufacture_date' => '2026-06-10']);
    batchesIndexBatch($balm, $member, ['production_batch_number' => 'B-JULY', 'manufacture_date' => '2026-07-20']);

    Livewire::actingAs($member)->test(ProductionBatchesIndex::class)
        ->set('search', 'balm')
        ->assertSee('B-JULY')
        ->assertDontSee('B-JUNE')
        ->set('search', 'B-JUNE')
        ->assertSee('B-JUNE')
        ->assertDontSee('B-JULY')
        ->set('search', '')
        ->set('dateFrom', '2026-07-01')
        ->assertSee('B-JULY')
        ->assertDontSee('B-JUNE')
        ->set('dateFrom', '')
        ->set('dateTo', '2026-06-30')
        ->assertSee('B-JUNE')
        ->assertDontSee('B-JULY')
        ->set('dateTo', 'not-a-date')
        ->assertSet('dateTo', '')
        ->assertSee('B-JUNE')
        ->assertSee('B-JULY')
        ->set('dateFrom', '2026-08-01 00:00:00')
        ->assertSet('dateFrom', '2026-08-01')
        ->set('dateTo', '2026-07-15')
        ->assertSet('dateFrom', '2026-07-15');
});

it('uses the app date pickers instead of native browser date inputs', function (): void {
    ['member' => $member] = batchesIndexFixture();

    $component = Livewire::actingAs($member)->test(ProductionBatchesIndex::class)
        ->assertDontSeeHtml('type="date"');

    expect($component->instance()->filterDatesForm->getComponent('dateFrom')->isNative())->toBeFalse()
        ->and($component->instance()->filterDatesForm->getComponent('dateTo')->isNative())->toBeFalse();
});

it('offers delete only where the batch policy allows it and returns to the list afterwards', function (): void {
    ['owner' => $owner, 'member' => $editor, 'soap' => $soap] = batchesIndexFixture();
    $ownBatch = batchesIndexBatch($soap, $editor, ['production_batch_number' => 'B-OWN']);
    $ownerBatch = batchesIndexBatch($soap, $owner, ['production_batch_number' => 'B-OWNER']);

    Livewire::actingAs($editor)->test(ProductionBatchesIndex::class)
        ->assertSeeHtml('wire:click="confirmDelete('.$ownBatch->id.')"')
        ->assertDontSeeHtml('wire:click="confirmDelete('.$ownerBatch->id.')"')
        ->call('confirmDelete', $ownerBatch->id)
        ->assertSet('pendingDeleteId', null)
        ->call('confirmDelete', $ownBatch->id)
        ->assertSet('pendingDeleteId', $ownBatch->id)
        ->assertSeeHtml('action="'.route('production-batches.destroy', $ownBatch).'"');

    $this->actingAs($editor)
        ->delete(route('production-batches.destroy', $ownBatch), ['return' => 'index'])
        ->assertRedirect(route('production-batches.index'));

    expect(ProductionBatch::query()->whereKey($ownBatch->id)->exists())->toBeFalse();
});

it('lets viewers browse and print batch records without delete controls', function (): void {
    ['member' => $viewer, 'owner' => $owner, 'soap' => $soap] = batchesIndexFixture(WorkspaceMemberRole::Viewer);
    $batch = batchesIndexBatch($soap, $owner, ['production_batch_number' => 'B-VIEW']);

    Livewire::actingAs($viewer)->test(ProductionBatchesIndex::class)
        ->assertSee('B-VIEW')
        ->assertSeeHtml('href="'.route('production-batches.print', $batch).'"')
        ->assertDontSeeHtml('confirmDelete(');
});

it('sorts batch records by manufacture date or product and ignores unknown columns', function (): void {
    ['member' => $member, 'soap' => $soap, 'balm' => $balm] = batchesIndexFixture();
    batchesIndexBatch($soap, $member, ['production_batch_number' => 'B-SOAP-OLD', 'manufacture_date' => '2026-05-01']);
    batchesIndexBatch($balm, $member, ['production_batch_number' => 'B-BALM-NEW', 'manufacture_date' => '2026-08-01']);

    Livewire::actingAs($member)->test(ProductionBatchesIndex::class)
        ->assertSeeInOrder(['B-BALM-NEW', 'B-SOAP-OLD'])
        ->assertSeeHtml('aria-sort="descending"')
        ->assertSeeHtml('data-sort-icon="descending"')
        ->call('sortBy', 'date')
        ->assertSet('sortDirection', 'asc')
        ->assertSeeHtml('data-sort-icon="ascending"')
        ->assertSeeInOrder(['B-SOAP-OLD', 'B-BALM-NEW'])
        ->call('sortBy', 'product')
        ->assertSet('sortField', 'product')
        ->assertSet('sortDirection', 'asc')
        ->assertSeeInOrder(['B-SOAP-OLD', 'B-BALM-NEW'])
        ->call('sortBy', 'product')
        ->assertSeeInOrder(['B-BALM-NEW', 'B-SOAP-OLD'])
        ->call('sortBy', 'user_id')
        ->assertSet('sortField', 'product')
        ->set('sortField', 'id; drop table')
        ->assertSeeInOrder(['B-BALM-NEW', 'B-SOAP-OLD']);
});
