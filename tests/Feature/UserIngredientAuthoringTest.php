<?php

use App\Enums\IngredientCategory;
use App\Enums\OwnerType;
use App\Enums\Visibility;
use App\Enums\WorkspaceMemberRole;
use App\Livewire\Dashboard\IngredientEditor;
use App\Models\Allergen;
use App\Models\FattyAcid;
use App\Models\IfraAmendment;
use App\Models\IfraProductCategory;
use App\Models\Ingredient;
use App\Models\IngredientFattyAcid;
use App\Models\IngredientFunction;
use App\Models\IngredientSapProfile;
use App\Models\IngredientTranslation;
use App\Models\Plan;
use App\Models\ProductionOutputSetting;
use App\Models\Substance;
use App\Models\SupportedLocale;
use App\Models\User;
use App\Models\UserEntitlement;
use App\Models\Workspace;
use App\Models\WorkspaceIngredientCode;
use App\Models\WorkspaceIngredientGuidance;
use App\Models\WorkspaceMember;
use App\Services\EntitlementService;
use App\Services\LocalePreferenceResolver;
use App\Services\MediaStorage;
use App\Services\UserIngredientAuthoringService;
use App\Services\WorkspaceProvisioner;
use Database\Seeders\SupportedLocaleSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

use function Pest\Laravel\mock;

uses(RefreshDatabase::class);

it('rechecks workspace ownership after the quota lock opens', function (): void {
    $user = User::factory()->create();
    $otherOwner = User::factory()->create();
    $workspaceA = Workspace::factory()->for($user, 'owner')->create();
    $workspaceB = Workspace::factory()->for($otherOwner, 'owner')->create();
    $authoringService = app(UserIngredientAuthoringService::class);
    $ingredient = $authoringService->createInWorkspace([
        'name' => 'Before reassignment',
        'category' => IngredientCategory::Other->value,
    ], $user, $workspaceA);
    $state = [
        ...$authoringService->formData($ingredient->fresh()),
        'name' => 'Must not persist',
    ];

    $entitlementService = mock(EntitlementService::class);
    $entitlementService
        ->shouldReceive('withinWorkspaceQuotaLock')
        ->once()
        ->withArgs(fn (Workspace $workspace, Closure $callback): bool => $workspace->is($workspaceA))
        ->andReturnUsing(function (Workspace $workspace, Closure $callback) use ($ingredient, $workspaceB): Ingredient {
            $ingredient->forceFill([
                'owner_type' => OwnerType::Workspace,
                'owner_id' => $workspaceB->id,
                'workspace_id' => $workspaceB->id,
            ])->save();

            return $callback($workspace);
        });
    app()->instance(EntitlementService::class, $entitlementService);

    expect(fn (): Ingredient => app(UserIngredientAuthoringService::class)->update(
        $ingredient,
        $state,
        $user,
        $workspaceA,
    ))->toThrow(AuthorizationException::class);

    expect($ingredient->fresh()->display_name)->toBe('Before reassignment')
        ->and($ingredient->fresh()->workspace_id)->toBe($workspaceB->id);
});

it('holds the quota lock through a legacy three-argument update', function (): void {
    $user = User::factory()->create();
    $otherOwner = User::factory()->create();
    $workspaceA = Workspace::factory()->for($user, 'owner')->create();
    $workspaceB = Workspace::factory()->for($otherOwner, 'owner')->create();
    $authoringService = app(UserIngredientAuthoringService::class);
    $ingredient = $authoringService->createInWorkspace([
        'name' => 'Before legacy reassignment',
        'category' => IngredientCategory::Other->value,
    ], $user, $workspaceA);
    $state = [
        ...$authoringService->formData($ingredient->fresh()),
        'name' => 'Must not persist from legacy update',
    ];

    $entitlementService = mock(EntitlementService::class);
    $entitlementService
        ->shouldReceive('withinWorkspaceQuotaLock')
        ->once()
        ->withArgs(fn (Workspace $workspace, Closure $callback): bool => $workspace->is($workspaceA))
        ->andReturnUsing(function (Workspace $workspace, Closure $callback) use ($ingredient, $workspaceB): Ingredient {
            $ingredient->forceFill([
                'owner_type' => OwnerType::Workspace,
                'owner_id' => $workspaceB->id,
                'workspace_id' => $workspaceB->id,
            ])->save();

            return $callback($workspace);
        });
    app()->instance(EntitlementService::class, $entitlementService);

    expect(fn (): Ingredient => app(UserIngredientAuthoringService::class)->update(
        $ingredient,
        $state,
        $user,
    ))->toThrow(AuthorizationException::class);

    expect($ingredient->fresh()->display_name)->toBe('Before legacy reassignment')
        ->and($ingredient->fresh()->workspace_id)->toBe($workspaceB->id);
});

it('rejects an explicit null create after another user instance provisions a workspace', function (): void {
    $user = User::factory()->create();
    $warmedUser = User::query()->findOrFail($user->id);

    expect($warmedUser->company())->toBeNull()
        ->and($warmedUser->accessibleWorkspaceIds())->toBe([]);

    $otherInstance = User::query()->findOrFail($user->id);
    app(WorkspaceProvisioner::class)->ensureOwnerWorkspace($otherInstance);

    $before = [
        'workspaces' => Workspace::withoutGlobalScopes()->count(),
        'memberships' => WorkspaceMember::withoutGlobalScopes()->count(),
        'settings' => ProductionOutputSetting::query()->count(),
        'active_workspace_id' => User::query()->whereKey($user->id)->value('active_workspace_id'),
    ];

    expect(fn (): Ingredient => app(UserIngredientAuthoringService::class)->createInWorkspace([
        'name' => 'Rejected warmed draft',
        'category' => IngredientCategory::Other->value,
    ], $warmedUser, null))->toThrow(AuthorizationException::class);

    expect(Ingredient::query()->where('display_name', 'Rejected warmed draft')->exists())->toBeFalse()
        ->and(Workspace::withoutGlobalScopes()->count())->toBe($before['workspaces'])
        ->and(WorkspaceMember::withoutGlobalScopes()->count())->toBe($before['memberships'])
        ->and(ProductionOutputSetting::query()->count())->toBe($before['settings'])
        ->and(User::query()->whereKey($user->id)->value('active_workspace_id'))
        ->toBe($before['active_workspace_id']);
});

it('generates a classification prompt from the latest ingredient identity', function (): void {
    $user = User::factory()->create();
    IngredientFunction::factory()->create(['key' => 'humectant', 'name' => 'Humectant', 'is_active' => true]);

    $this->actingAs($user);

    $component = Livewire::test(IngredientEditor::class)
        ->set('data.name', 'Vegetable glycerin')
        ->set('data.inci_name', 'GLYCERIN')
        ->set('data.cas_number', '56-81-5');

    $component
        ->call('generateClassificationPrompt')
        ->assertSet('generatedClassificationPrompt', function (?string $prompt): bool {
            return is_string($prompt)
                && str_contains($prompt, '"name": "Vegetable glycerin"')
                && str_contains($prompt, '"inci_name": "GLYCERIN"')
                && str_contains($prompt, '"cas_number": "56-81-5"')
                && ! str_contains($prompt, '"name": null');
        })
        ->assertSeeText('Current ingredient:')
        ->assertSeeText('Copy prompt')
        ->assertDontSee('data-classification-prompt-copy disabled', escape: false);

    expect($component->get('generatedClassificationPrompt'))
        ->toContain('Answer in: English (en).');
});

it('requires a name or INCI before generating the classification prompt', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user);

    Livewire::test(IngredientEditor::class)
        ->call('generateClassificationPrompt')
        ->assertDispatched('app-notification', function (string $event, array $payload): bool {
            return $event === 'app-notification'
                && $payload['type'] === 'error'
                && $payload['message'] === 'Enter an ingredient name or INCI before generating the prompt.';
        })
        ->assertSet('generatedClassificationPrompt', null);
});

beforeEach(function () {
    Storage::fake(MediaStorage::publicDisk());
    Storage::fake(MediaStorage::userDisk());
});

it('creates a minimal private user ingredient from the public editor', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    $component = Livewire::test(IngredientEditor::class);

    expect(method_exists($component->instance(), 'mountAction'))->toBeTrue();

    $component->assertDontSee('Soap chemistry');

    $component
        ->set('data.is_soap_saponification_trusted', true)
        ->assertDontSee('Soap chemistry');

    $component
        ->set('data.name', 'French Green Clay')
        ->set('data.category', IngredientCategory::MineralsSaltsPowders->value)
        ->set('data.inci_name', 'ILLITE')
        ->set('data.cas_number', '1332-58-7')
        ->set('data.ec_number', '310-194-1')
        ->set('data.notes', 'Fine cosmetic-grade green clay')
        ->call('save');

    $workspace = $user->refresh()->company();
    $ingredient = Ingredient::query()
        ->where('owner_type', OwnerType::Workspace)
        ->where('owner_id', $workspace?->id)
        ->first();

    $ingredient?->load('identifiers');

    $component->assertDispatched('ingredient-editor:created', function (string $event, array $payload) use ($ingredient): bool {
        return $event === 'ingredient-editor:created'
            && $payload['scope'] === 'ingredient'
            && $payload['baseline']['name'] === 'French Green Clay'
            && $payload['redirect'] === route('ingredients.edit', $ingredient)
            && $payload['message'] === __('ingredients.editor.status.created');
    });

    expect($ingredient)->not->toBeNull()
        ->and($ingredient->visibility)->toBe(Visibility::Private)
        ->and($ingredient->is_soap_saponification_trusted)->toBeFalse()
        ->and($ingredient->display_name)->toBe('French Green Clay')
        ->and($ingredient->inci_name)->toBe('ILLITE')
        ->and($ingredient->identifiers->where('scheme', 'cas')->value('value'))->toBe('1332-58-7')
        ->and($ingredient->identifiers->where('scheme', 'ec')->value('value'))->toBe('310-194-1')
        ->and($ingredient->notes)->toBe('Fine cosmetic-grade green clay')
        ->and($ingredient->is_active)->toBeTrue();
});

it('saves an optional workspace material code without generating one', function (): void {
    $user = User::factory()->create();
    Workspace::factory()->for($user, 'owner')->create();

    $this->actingAs($user);

    $component = Livewire::test(IngredientEditor::class)
        ->set('data.name', 'French Green Clay')
        ->set('data.category', IngredientCategory::MineralsSaltsPowders->value)
        ->set('data.material_code', ' clay-01 ')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('data.material_code', 'CLAY-01')
        ->set('data.notes', 'Updated without changing the material code')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('data.material_code', 'CLAY-01');

    $ingredient = Ingredient::query()->where('display_name', 'French Green Clay')->sole();
    $workspace = $user->refresh()->company();

    $component->assertDispatched('ingredient-editor:saved', function (string $event, array $payload): bool {
        return $event === 'ingredient-editor:saved'
            && $payload['scope'] === 'ingredient'
            && $payload['baseline']['name'] === 'French Green Clay';
    });

    expect($workspace)->toBeInstanceOf(Workspace::class)
        ->and(WorkspaceIngredientCode::query()
            ->where('workspace_id', $workspace->id)
            ->where('ingredient_id', $ingredient->id)
            ->value('material_code'))->toBe('CLAY-01');
});

it('updates and clears the workspace material code while editing an ingredient', function (): void {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->for($user, 'owner')->create();
    $ingredient = app(UserIngredientAuthoringService::class)->create([
        'name' => 'Green Clay',
        'category' => IngredientCategory::MineralsSaltsPowders->value,
    ], $user);

    $this->actingAs($user);

    Livewire::test(IngredientEditor::class, ['ingredient' => $ingredient])
        ->assertSet('data.material_code', null)
        ->set('data.material_code', 'CLAY-OLD')
        ->call('save')
        ->assertHasNoErrors()
        ->set('data.material_code', 'CLAY-NEW')
        ->call('save')
        ->assertHasNoErrors();

    expect(WorkspaceIngredientCode::query()
        ->where('workspace_id', $workspace->id)
        ->where('ingredient_id', $ingredient->id)
        ->value('material_code'))->toBe('CLAY-NEW');

    Livewire::test(IngredientEditor::class, ['ingredient' => $ingredient->fresh()])
        ->set('data.material_code', '')
        ->call('save')
        ->assertHasNoErrors();

    expect(WorkspaceIngredientCode::query()
        ->where('workspace_id', $workspace->id)
        ->where('ingredient_id', $ingredient->id)
        ->exists())->toBeFalse();
});

it('keeps a deactivated ingredient inactive when it is edited and saved', function (): void {
    $user = User::factory()->create();
    Workspace::factory()->for($user, 'owner')->create();
    $ingredient = app(UserIngredientAuthoringService::class)->create([
        'name' => 'Retired Clay',
        'category' => IngredientCategory::MineralsSaltsPowders->value,
    ], $user);
    $ingredient->forceFill(['is_active' => false])->save();

    $this->actingAs($user);

    Livewire::test(IngredientEditor::class, ['ingredient' => $ingredient->fresh()])
        ->set('data.name', 'Retired Clay Renamed')
        ->call('save')
        ->assertHasNoErrors();

    expect($ingredient->fresh())
        ->display_name->toBe('Retired Clay Renamed')
        ->is_active->toBeFalse();
});

it('rejects duplicate workspace material codes and rolls back a new ingredient', function (): void {
    $user = User::factory()->create();
    Workspace::factory()->for($user, 'owner')->create();
    $this->actingAs($user);

    Livewire::test(IngredientEditor::class)
        ->set('data.name', 'First Ingredient')
        ->set('data.category', IngredientCategory::Other->value)
        ->set('data.material_code', 'SHARED-01')
        ->call('save')
        ->assertHasNoErrors();

    Livewire::test(IngredientEditor::class)
        ->set('data.name', 'Second Ingredient')
        ->set('data.category', IngredientCategory::Other->value)
        ->set('data.material_code', ' shared-01 ')
        ->call('save')
        ->assertHasErrors(['data.material_code']);

    expect(Ingredient::query()->where('display_name', 'Second Ingredient')->exists())->toBeFalse();
});

it('lets an editor assign a platform material code in the active workspace', function (): void {
    $owner = User::factory()->create();
    $workspace = Workspace::factory()->for($owner, 'owner')->create();
    UserEntitlement::factory()->for($owner)->for(Plan::factory()->create(['allows_collaboration' => true]))->create();
    $editor = User::factory()->create(['active_workspace_id' => $workspace->id]);
    WorkspaceMember::factory()->for($workspace)->for($editor)->create([
        'role' => WorkspaceMemberRole::Editor,
    ]);
    $platform = Ingredient::factory()->create([
        'owner_type' => null,
        'owner_id' => null,
        'workspace_id' => null,
        'is_active' => true,
    ]);

    $this->actingAs($editor);

    $component = Livewire::test(IngredientEditor::class, ['ingredient' => $platform])
        ->assertSet('workspaceMaterialCode', null)
        ->set('workspaceMaterialCode', 'PLAT-01')
        ->assertSet('workspaceMaterialCode', 'PLAT-01')
        ->set('statusMessage', 'An unrelated update')
        ->assertSet('workspaceMaterialCode', 'PLAT-01')
        ->call('saveWorkspaceMaterialCode')
        ->assertHasNoErrors();

    $component->assertDispatched('ingredient-editor:saved', function (string $event, array $payload): bool {
        return $event === 'ingredient-editor:saved'
            && $payload['scope'] === 'material-code'
            && $payload['baseline'] === 'PLAT-01';
    });

    expect(WorkspaceIngredientCode::query()
        ->where('workspace_id', $workspace->id)
        ->where('ingredient_id', $platform->id)
        ->value('material_code'))->toBe('PLAT-01');
});

it('keeps an invalid platform material code visible after validation fails', function (): void {
    $owner = User::factory()->create();
    $workspace = Workspace::factory()->for($owner, 'owner')->create();
    UserEntitlement::factory()->for($owner)->for(Plan::factory()->create(['allows_collaboration' => true]))->create();
    $editor = User::factory()->create(['active_workspace_id' => $workspace->id]);
    WorkspaceMember::factory()->for($workspace)->for($editor)->create([
        'role' => WorkspaceMemberRole::Editor,
    ]);
    $platform = Ingredient::factory()->create([
        'owner_type' => null,
        'owner_id' => null,
        'workspace_id' => null,
        'is_active' => true,
    ]);

    $this->actingAs($editor);

    Livewire::test(IngredientEditor::class, ['ingredient' => $platform])
        ->set('workspaceMaterialCode', 'INVALID CODE')
        ->call('saveWorkspaceMaterialCode')
        ->assertHasErrors(['workspaceMaterialCode'])
        ->assertSet('workspaceMaterialCode', 'INVALID CODE');
});

it('does not let a workspace viewer save a platform material code', function (): void {
    $owner = User::factory()->create();
    $workspace = Workspace::factory()->for($owner, 'owner')->create();
    UserEntitlement::factory()->for($owner)->for(Plan::factory()->create(['allows_collaboration' => true]))->create();
    $viewer = User::factory()->create(['active_workspace_id' => $workspace->id]);
    WorkspaceMember::factory()->for($workspace)->for($viewer)->create([
        'role' => WorkspaceMemberRole::Viewer,
    ]);
    $platform = Ingredient::factory()->create([
        'owner_type' => null,
        'owner_id' => null,
        'workspace_id' => null,
        'is_active' => true,
    ]);

    $this->actingAs($viewer);

    Livewire::test(IngredientEditor::class, ['ingredient' => $platform])
        ->set('workspaceMaterialCode', 'VIEW-01')
        ->call('saveWorkspaceMaterialCode')
        ->assertHasErrors(['workspaceMaterialCode']);

    expect(WorkspaceIngredientCode::query()->where('ingredient_id', $platform->id)->exists())->toBeFalse();
});

it('lets an editor customize and switch between localized platform and workspace guidance', function (): void {
    $this->seed(SupportedLocaleSeeder::class);
    SupportedLocale::query()->where('code', 'fr')->update(['is_active' => true]);
    $owner = User::factory()->create();
    $workspace = Workspace::factory()->for($owner, 'owner')->create();
    UserEntitlement::factory()->for($owner)->for(Plan::factory()->create(['allows_collaboration' => true]))->create();
    $editor = User::factory()->create([
        'active_workspace_id' => $workspace->id,
        'locale' => 'fr',
    ]);
    WorkspaceMember::factory()->for($workspace)->for($editor)->create([
        'role' => WorkspaceMemberRole::Editor,
    ]);
    $platform = Ingredient::factory()->create([
        'owner_type' => null,
        'owner_id' => null,
        'workspace_id' => null,
        'info_markdown' => 'Platform guidance in English',
    ]);
    IngredientTranslation::factory()->for($platform)->create([
        'locale' => 'fr',
        'info_markdown' => 'Conseils de la plateforme',
    ]);

    $this->actingAs($editor);
    app()->setLocale('fr');

    $component = Livewire::test(IngredientEditor::class, ['ingredient' => $platform])
        ->assertSeeText('Conseils de la plateforme')
        ->assertSee('sk-rich-content', escape: false)
        ->assertSet('isEditingWorkspaceGuidance', false)
        ->assertSeeText('Customize guidance')
        ->assertDontSeeText('Edit guidance')
        ->assertDontSeeText('Use platform guidance');

    expect(WorkspaceIngredientGuidance::query()
        ->where('workspace_id', $workspace->id)
        ->where('ingredient_id', $platform->id)
        ->exists())->toBeFalse();

    $component
        ->call('startWorkspaceGuidanceCustomization')
        ->assertSet('isEditingWorkspaceGuidance', true)
        ->tap(fn ($test) => expect($test->instance()->workspaceGuidanceForm->getState()['html'])->toBe('<p>Conseils de la plateforme</p>'))
        ->assertSee('fi-fo-rich-editor', escape: false)
        ->assertSeeText('Save guidance')
        ->assertSeeText('Cancel')
        ->assertDispatched('ingredient-editor:baseline', function (string $event, array $payload): bool {
            return $event === 'ingredient-editor:baseline'
                && $payload['scope'] === 'guidance'
                && $payload['baseline'] === ['html' => '<p>Conseils de la plateforme</p>'];
        });

    expect(WorkspaceIngredientGuidance::query()
        ->where('workspace_id', $workspace->id)
        ->where('ingredient_id', $platform->id)
        ->exists())->toBeFalse();

    $component
        ->set('workspaceGuidance.html', '<p>Workspace-authored guidance</p>')
        ->call('saveWorkspaceGuidance')
        ->assertHasNoErrors()
        ->assertSet('isEditingWorkspaceGuidance', false)
        ->assertSeeText('Workspace-authored guidance')
        ->assertSeeText('Workspace guidance')
        ->assertDispatched('ingredient-editor:saved', function (string $event, array $payload): bool {
            return $event === 'ingredient-editor:saved'
                && $payload['scope'] === 'guidance'
                && $payload['baseline'] === ['html' => '<p>Workspace-authored guidance</p>'];
        })
        ->assertDispatched('app-notification', function (string $event, array $payload): bool {
            return $event === 'app-notification'
                && $payload['message'] === 'Workspace guidance saved.';
        });

    expect(WorkspaceIngredientGuidance::query()
        ->where('workspace_id', $workspace->id)
        ->where('ingredient_id', $platform->id)
        ->value('guidance_html'))->toBe('<p>Workspace-authored guidance</p>');

    $editor->update(['locale' => 'en']);
    app()->setLocale('en');
    session()->put(LocalePreferenceResolver::SessionKey, 'en');

    $englishComponent = Livewire::test(IngredientEditor::class, ['ingredient' => $platform]);

    $englishComponent
        ->assertSet('workspaceGuidance.html', function (mixed $value): bool {
            return is_array($value);
        })
        ->assertSeeText('Workspace-authored guidance')
        ->assertSeeText('Edit workspace guidance')
        ->assertSeeText('Use platform guidance')
        ->assertSee('wire:confirm="Use the current platform guidance for this workspace? Your workspace guidance will be kept and can be restored later."', escape: false)
        ->call('usePlatformGuidance')
        ->assertSet('isEditingWorkspaceGuidance', false)
        ->assertSeeText('Platform guidance in English')
        ->assertDispatched('app-notification', function (string $event, array $payload): bool {
            return $event === 'app-notification'
                && $payload['message'] === 'Platform guidance selected.';
        });

    expect(WorkspaceIngredientGuidance::query()
        ->where('workspace_id', $workspace->id)
        ->where('ingredient_id', $platform->id)
        ->first())
        ->not->toBeNull()
        ->and(WorkspaceIngredientGuidance::query()
            ->where('workspace_id', $workspace->id)
            ->where('ingredient_id', $platform->id)
            ->value('is_active'))->toBeFalse();

    $englishComponent
        ->call('startWorkspaceGuidanceCustomization')
        ->tap(fn ($test) => expect($test->instance()->workspaceGuidanceForm->getState()['html'])->toBe('<p>Workspace-authored guidance</p>'))
        ->call('useWorkspaceGuidance')
        ->assertSeeText('Workspace-authored guidance')
        ->assertDispatched('app-notification', function (string $event, array $payload): bool {
            return $event === 'app-notification'
                && $payload['message'] === 'Workspace guidance selected.';
        });

    expect(WorkspaceIngredientGuidance::query()
        ->where('workspace_id', $workspace->id)
        ->where('ingredient_id', $platform->id)
        ->value('is_active'))->toBeTrue();

    app()->setLocale('en');
});

it('keeps guidance editing open through a draft and validation error', function (): void {
    $owner = User::factory()->create();
    $workspace = Workspace::factory()->for($owner, 'owner')->create();
    $owner->forceFill(['active_workspace_id' => $workspace->id])->save();
    $platform = Ingredient::factory()->create([
        'owner_type' => null,
        'owner_id' => null,
        'workspace_id' => null,
        'info_markdown' => 'Platform guidance',
    ]);

    $this->actingAs($owner);

    $component = Livewire::test(IngredientEditor::class, ['ingredient' => $platform])
        ->call('startWorkspaceGuidanceCustomization')
        ->assertSet('isEditingWorkspaceGuidance', true)
        ->set('workspaceGuidance.html', '<p>Draft guidance</p>')
        ->assertSet('isEditingWorkspaceGuidance', true)
        ->call('saveWorkspaceGuidance')
        ->assertHasNoErrors()
        ->assertSet('isEditingWorkspaceGuidance', false);

    $component
        ->call('startWorkspaceGuidanceCustomization')
        ->set('workspaceGuidance.html', null)
        ->assertSet('isEditingWorkspaceGuidance', true)
        ->call('saveWorkspaceGuidance')
        ->assertHasErrors(['workspaceGuidance.html'])
        ->assertSet('isEditingWorkspaceGuidance', true)
        ->assertSeeText('Enter ingredient guidance before saving.');
});

it('keeps workspace guidance read-only for viewers', function (): void {
    app()->setLocale('en');
    $owner = User::factory()->create();
    $workspace = Workspace::factory()->for($owner, 'owner')->create();
    $viewer = User::factory()->create(['active_workspace_id' => $workspace->id]);
    WorkspaceMember::factory()->for($workspace)->for($viewer)->create([
        'role' => WorkspaceMemberRole::Viewer,
    ]);
    $platform = Ingredient::factory()->create([
        'owner_type' => null,
        'owner_id' => null,
        'workspace_id' => null,
        'info_markdown' => 'Platform guidance',
    ]);

    $this->actingAs($viewer);

    Livewire::test(IngredientEditor::class, ['ingredient' => $platform])
        ->assertSeeText('Platform guidance')
        ->assertSeeText('Only workspace owners, admins, and editors can change this guidance.')
        ->assertDontSeeText('Customize guidance')
        ->assertDontSeeText('Edit guidance')
        ->assertDontSeeText('Use platform guidance')
        ->call('startWorkspaceGuidanceCustomization')
        ->assertHasErrors(['workspaceGuidance.html'])
        ->call('saveWorkspaceGuidance')
        ->assertHasErrors(['workspaceGuidance.html'])
        ->call('usePlatformGuidance')
        ->assertHasErrors(['workspaceGuidance.html']);

    expect(WorkspaceIngredientGuidance::query()
        ->where('workspace_id', $workspace->id)
        ->where('ingredient_id', $platform->id)
        ->exists())->toBeFalse();
});

it('limits workspace guidance by visible text instead of stored html length', function (): void {
    $owner = User::factory()->create();
    $workspace = Workspace::factory()->for($owner, 'owner')->create();
    $ingredient = Ingredient::factory()->create([
        'owner_type' => null,
        'owner_id' => null,
        'workspace_id' => null,
        'info_markdown' => 'Platform guidance',
    ]);
    $formattedGuidance = '<p>'.str_repeat('<strong>x</strong>', 700).'</p>';

    expect(mb_strlen($formattedGuidance))->toBeGreaterThan(10000);

    $this->actingAs($owner);

    Livewire::test(IngredientEditor::class, ['ingredient' => $ingredient])
        ->call('startWorkspaceGuidanceCustomization')
        ->set('workspaceGuidance.html', $formattedGuidance)
        ->call('saveWorkspaceGuidance')
        ->assertHasNoErrors();

    expect(WorkspaceIngredientGuidance::query()
        ->where('workspace_id', $workspace->id)
        ->where('ingredient_id', $ingredient->id)
        ->exists())->toBeTrue();
});

it('stores optional workspace-owned ingredient guidance in the shared rich editor', function (): void {
    $owner = User::factory()->create();
    $workspace = Workspace::factory()->for($owner, 'owner')->create();
    $ingredient = Ingredient::factory()->create([
        'owner_type' => OwnerType::Workspace,
        'owner_id' => $workspace->id,
        'workspace_id' => $workspace->id,
        'visibility' => Visibility::Private,
        'info_markdown' => null,
    ]);

    $this->actingAs($owner);

    $component = Livewire::test(IngredientEditor::class, ['ingredient' => $ingredient])
        ->assertDontSeeText('Workspace content')
        ->assertSee('fi-fo-rich-editor', escape: false)
        ->set('data.guidance_html', '<h2>Private guidance</h2><p>Updated private guidance</p>')
        ->call('save')
        ->assertHasNoErrors();

    expect($ingredient->fresh()->info_markdown)->toBeNull()
        ->and(WorkspaceIngredientGuidance::query()
            ->where('workspace_id', $workspace->id)
            ->where('ingredient_id', $ingredient->id)
            ->value('guidance_html'))->toBe('<h2>Private guidance</h2><p>Updated private guidance</p>');

    $component
        ->set('data.guidance_html', '<p><br></p>')
        ->call('save')
        ->assertHasNoErrors();

    expect(WorkspaceIngredientGuidance::query()
        ->where('workspace_id', $workspace->id)
        ->where('ingredient_id', $ingredient->id)
        ->exists())->toBeFalse();
});

it('lets a workspace manage bounded identity aliases and declared substances', function (): void {
    $this->seed(SupportedLocaleSeeder::class);
    SupportedLocale::query()->where('code', 'fr')->update(['is_active' => true]);
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $substance = Substance::factory()->create(['name' => 'Linalool']);
    $service = app(UserIngredientAuthoringService::class);

    $ingredient = $service->create([
        'name' => 'Lavender oil',
        'category' => IngredientCategory::AromaticMaterials->value,
        'inci_name' => 'LAVANDULA ANGUSTIFOLIA OIL',
        'cas_number' => '8000-28-0',
        'ec_number' => '289-995-2',
        'additional_identifiers' => [[
            'scheme' => 'unii',
            'value' => 'EXAMPLE123',
            'is_primary' => true,
        ]],
        'aliases' => [[
            'locale' => 'fr',
            'name' => 'Huile de lavande',
            'kind' => 'common',
        ]],
        'substance_entries' => [[
            'substance_id' => $substance->id,
            'concentration_percent' => 0.8,
        ]],
    ], $user);

    expect($service->formData($ingredient)['additional_identifiers'][0]['value'])->toBe('EXAMPLE123')
        ->and($ingredient->aliases->first()->locale)->toBe('fr')
        ->and((float) $ingredient->substanceEntries->first()->concentration_percent)->toBe(0.8);

    $ingredient->substanceEntries()->first()->update([
        'source_notes' => 'Supplier declaration',
        'source_data' => ['document' => 'supplier-sds.pdf'],
    ]);

    $state = $service->formData($ingredient->fresh());
    $state['additional_identifiers'][] = [
        'scheme' => 'echa_list',
        'value' => 'REACH-EXAMPLE',
        'is_primary' => false,
    ];
    $state['aliases'][0]['name'] = 'Huile essentielle de lavande';
    $state['substance_entries'][0]['concentration_percent'] = 1.2;

    $updated = $service->update($ingredient, $state, $user);

    expect($updated->identifiers)->toHaveCount(4)
        ->and($updated->aliases->first()->name)->toBe('Huile essentielle de lavande')
        ->and((float) $updated->substanceEntries->first()->concentration_percent)->toBe(1.2)
        ->and($updated->substanceEntries->first()->source_notes)->toBe('Supplier declaration')
        ->and($updated->substanceEntries->first()->source_data)->toBe(['document' => 'supplier-sds.pdf']);

    $service->update($updated, [
        ...$service->formData($updated),
        'cas_number' => null,
        'ec_number' => null,
        'additional_identifiers' => [],
        'aliases' => [],
        'substance_entries' => [],
    ], $user);

    expect($updated->fresh()->identifiers)->toHaveCount(0)
        ->and($updated->fresh()->aliases)->toHaveCount(0)
        ->and($updated->fresh()->substanceEntries)->toHaveCount(0);

    expect(fn () => $service->update($updated, $service->formData($updated), $otherUser))
        ->toThrow(AuthorizationException::class);

    $platformIngredient = Ingredient::factory()->create(['owner_type' => null, 'owner_id' => null]);

    expect(fn () => $service->update($platformIngredient, $service->formData($platformIngredient), $user))
        ->toThrow(AuthorizationException::class);
});

it('shows composition only when the user chooses a blend', function () {
    $user = User::factory()->create();
    $componentIngredient = Ingredient::factory()->create([
        'display_name' => 'A very long component ingredient name that should wrap on narrow screens',
        'owner_type' => OwnerType::User,
        'owner_id' => $user->id,
        'visibility' => Visibility::Private,
        'is_active' => true,
    ]);

    $this->actingAs($user);

    $component = Livewire::test(IngredientEditor::class)
        ->assertSet('data.ingredient_structure', 'ingredient')
        ->assertDontSee('Search by name or INCI')
        ->set('data.ingredient_structure', 'blend')
        ->assertSee('Search by name or INCI')
        ->assertSeeHtml('data-search-combobox="composition-ingredient-search"')
        ->assertSee('sk-combobox-control', false)
        ->assertSee('aria-autocomplete="list"', false)
        ->assertSee(':aria-activedescendant=', false)
        ->assertSeeHtml('x-on:ingredient-composition-added.window')
        ->assertSeeHtml('x-on:ingredient-composition-removed.window')
        ->assertSee('Add a new ingredient')
        ->assertSee('quickComponentName', false)
        ->assertSee('quickComponentCategory', false)
        ->assertSee('Add ingredient');

    $component
        ->call('addComponent', $componentIngredient->id)
        ->assertSeeText($componentIngredient->display_name);

    expect($component->html())
        ->toContain('break-words')
        ->not->toContain('class="min-w-0 truncate font-medium')
        ->not->toContain('title="'.$componentIngredient->display_name.'"');
});

it('tells verified and unverified oils apart in the blend composition picker', function () {
    $user = User::factory()->create();
    $verifiedSunflower = Ingredient::factory()->create([
        'category' => IngredientCategory::Lipids,
        'display_name' => 'Sunflower Oil High Oleic',
        'is_soap_saponification_trusted' => true,
    ]);
    IngredientSapProfile::factory()->create(['ingredient_id' => $verifiedSunflower->id, 'koh_sap_value' => 0.191]);
    $unverifiedSunflower = Ingredient::factory()->create([
        'category' => IngredientCategory::Lipids,
        'display_name' => 'Sunflower oil high oleic',
        'is_soap_saponification_trusted' => false,
    ]);
    $turmeric = Ingredient::factory()->create([
        'category' => IngredientCategory::BotanicalsExtracts,
        'display_name' => 'Turmeric Powder',
    ]);

    $this->actingAs($user);

    $component = Livewire::test(IngredientEditor::class)
        ->set('data.ingredient_structure', 'blend');
    $options = $component->instance()->componentIngredientOptions();

    expect($options[$verifiedSunflower->id]['soap_chemistry'])->toBe('verified')
        ->and($options[$unverifiedSunflower->id]['soap_chemistry'])->toBe('unavailable')
        ->and($options[$turmeric->id]['soap_chemistry'])->toBeNull();

    $component
        ->call('addComponent', $verifiedSunflower->id)
        ->call('addComponent', $unverifiedSunflower->id)
        ->call('addComponent', $turmeric->id)
        ->assertSeeHtml('data-sap-status="verified"')
        ->assertSeeHtml('data-sap-status="unavailable"')
        ->assertSeeText('Verified SAP')
        ->assertSeeText('SAP unavailable');

    expect(substr_count($component->html(), 'data-sap-status='))->toBe(2);
});

it('sends the SAP status with a component created inline so the picker shows it at once', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    Livewire::test(IngredientEditor::class)
        ->set('data.ingredient_structure', 'blend')
        ->set('quickComponentName', 'Pressed hemp oil')
        ->set('quickComponentCategory', IngredientCategory::Lipids->value)
        ->call('createAndAddComponent')
        ->assertHasNoErrors()
        ->assertDispatched('component-created', fn (string $event, array $payload): bool => $payload['ingredientLabel'] === 'Pressed hemp oil'
            && $payload['badgeTone'] === 'unavailable'
            && $payload['badge'] === 'SAP unavailable')
        ->set('quickComponentName', 'Calendula petals')
        ->set('quickComponentCategory', IngredientCategory::BotanicalsExtracts->value)
        ->call('createAndAddComponent')
        ->assertHasNoErrors()
        ->assertDispatched('component-created', fn (string $event, array $payload): bool => $payload['ingredientLabel'] === 'Calendula petals'
            && $payload['badgeTone'] === null
            && $payload['badge'] === null);
});

it('does not let a manually created ingredient enable soap chemistry', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    Livewire::test(IngredientEditor::class)
        ->set('data.is_soap_saponification_trusted', true)
        ->assertDontSee('Soap chemistry')
        ->assertSee('Regulatory data')
        ->set('data.requires_aromatic_compliance', true)
        ->assertSee('Regulatory data')
        ->assertDontSee('Soap chemistry');
});

it('saves a blend composition and its source from the custom editor rows', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $componentIngredient = Ingredient::factory()->create([
        'display_name' => 'Base Oil',
        'owner_type' => OwnerType::User,
        'owner_id' => $user->id,
        'visibility' => Visibility::Private,
        'is_active' => true,
    ]);

    $component = Livewire::test(IngredientEditor::class)
        ->set('data.name', 'My Blend')
        ->set('data.category', IngredientCategory::Lipids->value)
        ->set('data.ingredient_structure', 'blend')
        ->call('addComponent', $componentIngredient->id)
        ->set('data.components.0.percentage_in_parent', '100,0')
        ->set('data.composition_source_notes', 'Supplier blend spec')
        ->call('save')
        ->assertHasNoErrors();

    $canonicalData = json_decode(json_encode($component->instance()->data), true, 512, JSON_THROW_ON_ERROR);
    $component->assertDispatched('ingredient-editor:created', function (string $event, array $payload) use ($canonicalData): bool {
        return $event === 'ingredient-editor:created'
            && $payload['scope'] === 'ingredient'
            && $payload['baseline'] === $canonicalData
            && isset($payload['baseline']['components'][0]['percentage_in_parent']);
    });

    $workspace = $user->refresh()->company();
    $blend = Ingredient::query()
        ->where('owner_type', OwnerType::Workspace)
        ->where('owner_id', $workspace?->id)
        ->where('display_name', 'My Blend')
        ->first();

    expect($blend)->not->toBeNull()
        ->and($blend->components)->toHaveCount(1)
        ->and($blend->components->first()->component_ingredient_id)->toBe($componentIngredient->id)
        ->and((float) $blend->components->first()->percentage_in_parent)->toBe(100.0)
        ->and($blend->composition_source_notes)->toBe('Supplier blend spec');
});

it('refuses to discard a saved blend composition without confirmation', function (): void {
    $user = User::factory()->create();
    $firstComponent = Ingredient::factory()->create([
        'display_name' => 'First Blend Component',
        'owner_type' => OwnerType::User,
        'owner_id' => $user->id,
        'visibility' => Visibility::Private,
        'is_active' => true,
    ]);
    $secondComponent = Ingredient::factory()->create([
        'display_name' => 'Second Blend Component',
        'owner_type' => OwnerType::User,
        'owner_id' => $user->id,
        'visibility' => Visibility::Private,
        'is_active' => true,
    ]);
    $service = app(UserIngredientAuthoringService::class);
    $blend = $service->create([
        'name' => 'Saved Blend',
        'category' => IngredientCategory::Other->value,
        'ingredient_structure' => 'blend',
        'notes' => 'Original notes',
        'composition_source_notes' => 'Original supplier source',
        'components' => [
            [
                'component_ingredient_id' => $firstComponent->id,
                'percentage_in_parent' => 60,
            ],
            [
                'component_ingredient_id' => $secondComponent->id,
                'percentage_in_parent' => 40,
            ],
        ],
    ], $user);

    $this->actingAs($user);

    Livewire::test(IngredientEditor::class, ['ingredient' => $blend])
        ->set('data.name', 'Edited name')
        ->set('data.notes', 'Edited notes')
        ->set('data.composition_source_notes', 'Edited source')
        ->set('data.ingredient_structure', 'ingredient')
        ->call('save')
        ->assertHasErrors([
            'confirmCompositionRemoval' => __('ingredients.editor.validation.composition_removal_confirmation'),
        ])
        ->assertSet('data.name', 'Edited name')
        ->assertSet('confirmCompositionRemoval', false);

    $persistedBlend = $blend->fresh(['components']);

    expect($persistedBlend->display_name)->toBe('Saved Blend')
        ->and($persistedBlend->notes)->toBe('Original notes')
        ->and($persistedBlend->composition_source_notes)->toBe('Original supplier source')
        ->and($service->formData($persistedBlend)['ingredient_structure'])->toBe('blend')
        ->and($persistedBlend->components)->toHaveCount(2)
        ->and($persistedBlend->components->pluck('component_ingredient_id')->all())
        ->toBe([$firstComponent->id, $secondComponent->id])
        ->and($persistedBlend->components->pluck('percentage_in_parent')->map(fn (mixed $percentage): float => (float) $percentage)->all())
        ->toBe([60.0, 40.0]);
});

it('refuses removal when persisted blend relations are missing from the draft state', function (): void {
    $user = User::factory()->create();
    $firstComponent = Ingredient::factory()->create([
        'owner_type' => OwnerType::User,
        'owner_id' => $user->id,
        'visibility' => Visibility::Private,
        'is_active' => true,
    ]);
    $secondComponent = Ingredient::factory()->create([
        'owner_type' => OwnerType::User,
        'owner_id' => $user->id,
        'visibility' => Visibility::Private,
        'is_active' => true,
    ]);
    $service = app(UserIngredientAuthoringService::class);
    $blend = $service->create([
        'name' => 'Persisted Relation Fallback Blend',
        'category' => IngredientCategory::Other->value,
        'ingredient_structure' => 'blend',
        'notes' => 'Persisted notes',
        'composition_source_notes' => 'Persisted supplier source',
        'components' => [
            [
                'component_ingredient_id' => $firstComponent->id,
                'percentage_in_parent' => 65,
            ],
            [
                'component_ingredient_id' => $secondComponent->id,
                'percentage_in_parent' => 35,
            ],
        ],
    ], $user);

    $this->actingAs($user);

    Livewire::test(IngredientEditor::class, ['ingredient' => $blend])
        ->set('data.components', [])
        ->set('data.ingredient_structure', 'ingredient')
        ->set('data.notes', 'Edited notes that must not persist')
        ->call('save')
        ->assertHasErrors([
            'confirmCompositionRemoval' => __('ingredients.editor.validation.composition_removal_confirmation'),
        ])
        ->assertSet('data.notes', 'Edited notes that must not persist')
        ->assertSet('confirmCompositionRemoval', false);

    $persistedBlend = $blend->fresh(['components']);

    expect($persistedBlend->display_name)->toBe('Persisted Relation Fallback Blend')
        ->and($persistedBlend->notes)->toBe('Persisted notes')
        ->and($persistedBlend->composition_source_notes)->toBe('Persisted supplier source')
        ->and($service->formData($persistedBlend)['ingredient_structure'])->toBe('blend')
        ->and($persistedBlend->components)->toHaveCount(2)
        ->and($persistedBlend->components->pluck('component_ingredient_id')->all())
        ->toBe([$firstComponent->id, $secondComponent->id])
        ->and($persistedBlend->components->pluck('percentage_in_parent')->map(fn (mixed $percentage): float => (float) $percentage)->all())
        ->toBe([65.0, 35.0]);
});

it('rechecks persisted composition after locking before an unconfirmed single update', function (): void {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->for($user, 'owner')->create();
    $firstComponent = Ingredient::factory()->create([
        'owner_type' => OwnerType::User,
        'owner_id' => $user->id,
        'visibility' => Visibility::Private,
        'is_active' => true,
    ]);
    $secondComponent = Ingredient::factory()->create([
        'owner_type' => OwnerType::User,
        'owner_id' => $user->id,
        'visibility' => Visibility::Private,
        'is_active' => true,
    ]);
    $ingredient = Ingredient::factory()->create([
        'display_name' => 'Interleaving fallback blend',
        'owner_type' => OwnerType::Workspace,
        'owner_id' => $workspace->id,
        'workspace_id' => $workspace->id,
        'visibility' => Visibility::Private,
        'notes' => 'Persisted notes',
        'composition_source_notes' => 'Persisted supplier source',
        'is_active' => true,
    ]);
    $authoringService = app(UserIngredientAuthoringService::class);
    $state = [
        ...$authoringService->formData($ingredient),
        'ingredient_structure' => 'ingredient',
        'components' => [],
        'notes' => 'Edited notes that must not persist',
    ];

    expect($ingredient->components()->exists())->toBeFalse();

    $entitlementService = mock(EntitlementService::class);
    $entitlementService
        ->shouldReceive('withinWorkspaceQuotaLock')
        ->once()
        ->withArgs(fn (Workspace $destination, Closure $callback): bool => $destination->is($workspace))
        ->andReturnUsing(function (Workspace $lockedWorkspace, Closure $callback) use ($ingredient, $firstComponent, $secondComponent): Ingredient {
            $ingredient->fresh()->components()->createMany([
                [
                    'component_ingredient_id' => $firstComponent->id,
                    'percentage_in_parent' => 70,
                ],
                [
                    'component_ingredient_id' => $secondComponent->id,
                    'percentage_in_parent' => 30,
                ],
            ]);

            return $callback($lockedWorkspace);
        });
    app()->instance(EntitlementService::class, $entitlementService);

    $exception = null;

    try {
        app(UserIngredientAuthoringService::class)->update(
            $ingredient,
            $state,
            $user,
            $workspace,
            false,
        );
        test()->fail('Expected the persisted composition removal to require confirmation.');
    } catch (ValidationException $caught) {
        $exception = $caught;
    }

    expect($exception)->toBeInstanceOf(ValidationException::class)
        ->and($exception->errors()['confirmCompositionRemoval'][0])
        ->toBe(__('ingredients.editor.validation.composition_removal_confirmation'));

    $persistedIngredient = $ingredient->fresh(['components']);

    expect($persistedIngredient->display_name)->toBe('Interleaving fallback blend')
        ->and($persistedIngredient->notes)->toBe('Persisted notes')
        ->and($persistedIngredient->composition_source_notes)->toBe('Persisted supplier source')
        ->and($authoringService->formData($persistedIngredient)['ingredient_structure'])->toBe('blend')
        ->and($persistedIngredient->components)->toHaveCount(2)
        ->and($persistedIngredient->components->pluck('component_ingredient_id')->all())
        ->toBe([$firstComponent->id, $secondComponent->id])
        ->and($persistedIngredient->components->pluck('percentage_in_parent')->map(fn (mixed $percentage): float => (float) $percentage)->all())
        ->toBe([70.0, 30.0]);
});

it('removes a saved blend composition after confirmation', function (): void {
    $user = User::factory()->create();
    $firstComponent = Ingredient::factory()->create([
        'owner_type' => OwnerType::User,
        'owner_id' => $user->id,
        'visibility' => Visibility::Private,
        'is_active' => true,
    ]);
    $secondComponent = Ingredient::factory()->create([
        'owner_type' => OwnerType::User,
        'owner_id' => $user->id,
        'visibility' => Visibility::Private,
        'is_active' => true,
    ]);
    $service = app(UserIngredientAuthoringService::class);
    $blend = $service->create([
        'name' => 'Blend to Convert',
        'category' => IngredientCategory::Other->value,
        'ingredient_structure' => 'blend',
        'composition_source_notes' => 'Supplier specification',
        'components' => [
            ['component_ingredient_id' => $firstComponent->id, 'percentage_in_parent' => 55],
            ['component_ingredient_id' => $secondComponent->id, 'percentage_in_parent' => 45],
        ],
    ], $user);

    $this->actingAs($user);

    Livewire::test(IngredientEditor::class, ['ingredient' => $blend])
        ->set('data.ingredient_structure', 'ingredient')
        ->set('confirmCompositionRemoval', true)
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('confirmCompositionRemoval', false);

    $persistedIngredient = $blend->fresh(['components']);

    expect($persistedIngredient->components)->toHaveCount(0)
        ->and($persistedIngredient->composition_source_notes)->toBeNull()
        ->and($service->formData($persistedIngredient)['ingredient_structure'])->toBe('ingredient');
});

it('keeps draft blend constituents when switching back from a single ingredient', function (): void {
    $user = User::factory()->create();
    $firstComponent = Ingredient::factory()->create([
        'owner_type' => OwnerType::User,
        'owner_id' => $user->id,
        'visibility' => Visibility::Private,
        'is_active' => true,
    ]);
    $secondComponent = Ingredient::factory()->create([
        'owner_type' => OwnerType::User,
        'owner_id' => $user->id,
        'visibility' => Visibility::Private,
        'is_active' => true,
    ]);

    $this->actingAs($user);

    Livewire::test(IngredientEditor::class)
        ->set('data.ingredient_structure', 'blend')
        ->call('addComponent', $firstComponent->id)
        ->call('addComponent', $secondComponent->id)
        ->set('data.components.0.percentage_in_parent', '55')
        ->set('data.components.1.percentage_in_parent', '45')
        ->set('confirmCompositionRemoval', true)
        ->set('data.ingredient_structure', 'ingredient')
        ->assertSet('confirmCompositionRemoval', false)
        ->set('data.ingredient_structure', 'blend')
        ->assertSet('data.components.0.component_ingredient_id', $firstComponent->id)
        ->assertSet('data.components.0.percentage_in_parent', '55')
        ->assertSet('data.components.1.component_ingredient_id', $secondComponent->id)
        ->assertSet('data.components.1.percentage_in_parent', '45');
});

it('shows an immediate error when a component share is outside the allowed range', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $componentIngredient = Ingredient::factory()->create([
        'owner_type' => OwnerType::User,
        'owner_id' => $user->id,
        'visibility' => Visibility::Private,
        'is_active' => true,
    ]);

    Livewire::test(IngredientEditor::class)
        ->set('data.ingredient_structure', 'blend')
        ->call('addComponent', $componentIngredient->id)
        ->set('data.components.0.percentage_in_parent', '100,1')
        ->assertHasErrors(['data.components.0.percentage_in_parent'])
        ->set('data.components.0.percentage_in_parent', '100')
        ->assertHasNoErrors(['data.components.0.percentage_in_parent']);
});

it('associates composition and quick-create errors with stable controls', function (): void {
    $user = User::factory()->create();
    $componentIngredient = Ingredient::factory()->create([
        'display_name' => 'Base Oil',
        'owner_type' => OwnerType::User,
        'owner_id' => $user->id,
        'visibility' => Visibility::Private,
        'is_active' => true,
    ]);

    $this->actingAs($user);

    $composition = Livewire::test(IngredientEditor::class)
        ->set('data.ingredient_structure', 'blend')
        ->call('addComponent', $componentIngredient->id)
        ->assertSeeText('Percentage for Base Oil')
        ->assertDontSeeHtml('aria-describedby="composition-share-0-error"')
        ->set('data.components.0.percentage_in_parent', '100,1')
        ->assertSeeHtml('id="composition-share-0-error"')
        ->assertSeeHtml('aria-describedby="composition-share-0-error"');

    expect($composition->html())->toContain('for="composition-share-0"');

    Livewire::test(IngredientEditor::class)
        ->set('data.ingredient_structure', 'blend')
        ->call('createAndAddComponent')
        ->assertHasErrors([
            'quickComponentName' => 'required',
            'quickComponentCategory' => 'required',
        ])
        ->assertSeeHtml('id="quick-component-name-error"')
        ->assertSeeHtml('aria-describedby="quick-component-name-error"')
        ->assertSeeHtml('id="quick-component-category-error"')
        ->assertSeeHtml('aria-describedby="quick-component-category-error"');
});

it('dispatches focus targets only for successful composition changes', function (): void {
    $user = User::factory()->create();
    $firstComponent = Ingredient::factory()->create([
        'display_name' => 'First Oil',
        'owner_type' => OwnerType::User,
        'owner_id' => $user->id,
        'visibility' => Visibility::Private,
        'is_active' => true,
    ]);
    $secondComponent = Ingredient::factory()->create([
        'display_name' => 'Second Oil',
        'owner_type' => OwnerType::User,
        'owner_id' => $user->id,
        'visibility' => Visibility::Private,
        'is_active' => true,
    ]);
    $inaccessibleComponent = Ingredient::factory()->create([
        'owner_type' => OwnerType::User,
        'owner_id' => User::factory(),
        'visibility' => Visibility::Private,
        'is_active' => true,
    ]);

    $this->actingAs($user);

    $component = Livewire::test(IngredientEditor::class)
        ->set('data.ingredient_structure', 'blend')
        ->call('addComponent', $firstComponent->id)
        ->assertDispatched('ingredient-composition-added', function (string $event, array $payload): bool {
            return $event === 'ingredient-composition-added'
                && $payload['targetId'] === 'composition-share-0';
        })
        ->call('addComponent', $secondComponent->id)
        ->assertDispatched('ingredient-composition-added', function (string $event, array $payload): bool {
            return $event === 'ingredient-composition-added'
                && $payload['targetId'] === 'composition-share-1';
        })
        ->call('removeComponentRow', 0)
        ->assertDispatched('ingredient-composition-removed', function (string $event, array $payload): bool {
            return $event === 'ingredient-composition-removed'
                && $payload['targetId'] === 'composition-share-0';
        })
        ->call('removeComponentRow', 0)
        ->assertDispatched('ingredient-composition-removed', function (string $event, array $payload): bool {
            return $event === 'ingredient-composition-removed'
                && $payload['targetId'] === 'composition-ingredient-search';
        });

    expect($component->instance()->data['components'])->toBe([]);

    Livewire::test(IngredientEditor::class)
        ->set('data.ingredient_structure', 'blend')
        ->call('addComponent', $inaccessibleComponent->id)
        ->assertHasErrors(['data.components'])
        ->assertNotDispatched('ingredient-composition-added');

    Livewire::test(IngredientEditor::class)
        ->set('data.ingredient_structure', 'blend')
        ->set('data.components', [[
            'component_ingredient_id' => $firstComponent->id,
            'percentage_in_parent' => null,
        ]])
        ->call('removeComponentRow', 1)
        ->assertNotDispatched('ingredient-composition-removed')
        ->assertSet('data.components.0.component_ingredient_id', $firstComponent->id);
});

it('drops removed row errors while preserving aggregate composition errors', function (): void {
    $user = User::factory()->create();
    $firstComponent = Ingredient::factory()->create([
        'display_name' => 'Invalid Oil',
        'owner_type' => OwnerType::User,
        'owner_id' => $user->id,
        'visibility' => Visibility::Private,
        'is_active' => true,
    ]);
    $remainingComponent = Ingredient::factory()->create([
        'display_name' => 'Remaining Oil',
        'owner_type' => OwnerType::User,
        'owner_id' => $user->id,
        'visibility' => Visibility::Private,
        'is_active' => true,
    ]);
    $inaccessibleComponent = Ingredient::factory()->create([
        'owner_type' => OwnerType::User,
        'owner_id' => User::factory(),
        'visibility' => Visibility::Private,
        'is_active' => true,
    ]);

    $this->actingAs($user);

    Livewire::test(IngredientEditor::class)
        ->set('data.ingredient_structure', 'blend')
        ->set('data.components', [
            ['component_ingredient_id' => $firstComponent->id, 'percentage_in_parent' => null],
            ['component_ingredient_id' => $remainingComponent->id, 'percentage_in_parent' => '40'],
        ])
        ->call('createAndAddComponent')
        ->assertHasErrors(['quickComponentName', 'quickComponentCategory'])
        ->set('data.components.0.percentage_in_parent', '101')
        ->call('addComponent', $inaccessibleComponent->id)
        ->assertHasErrors([
            'data.components.0.percentage_in_parent',
            'data.components',
        ])
        ->call('removeComponentRow', 0)
        ->assertSet('data.components.0.component_ingredient_id', $remainingComponent->id)
        ->assertHasNoErrors(['data.components.0.percentage_in_parent'])
        ->assertHasErrors(['data.components', 'quickComponentName', 'quickComponentCategory'])
        ->assertDontSeeHtml('aria-describedby="composition-share-0-error"');
});

it('reindexes later row errors when an earlier component is removed', function (): void {
    $user = User::factory()->create();
    $components = collect([
        Ingredient::factory()->create([
            'display_name' => 'First Oil',
            'owner_type' => OwnerType::User,
            'owner_id' => $user->id,
            'visibility' => Visibility::Private,
            'is_active' => true,
        ]),
        Ingredient::factory()->create([
            'display_name' => 'Second Oil',
            'owner_type' => OwnerType::User,
            'owner_id' => $user->id,
            'visibility' => Visibility::Private,
            'is_active' => true,
        ]),
        Ingredient::factory()->create([
            'display_name' => 'Invalid Oil',
            'owner_type' => OwnerType::User,
            'owner_id' => $user->id,
            'visibility' => Visibility::Private,
            'is_active' => true,
        ]),
    ]);

    $this->actingAs($user);

    Livewire::test(IngredientEditor::class)
        ->set('data.ingredient_structure', 'blend')
        ->set('data.components', [
            ['component_ingredient_id' => $components[0]->id, 'percentage_in_parent' => '20'],
            ['component_ingredient_id' => $components[1]->id, 'percentage_in_parent' => '30'],
            ['component_ingredient_id' => $components[2]->id, 'percentage_in_parent' => null],
        ])
        ->set('data.components.2.percentage_in_parent', '101')
        ->assertHasErrors(['data.components.2.percentage_in_parent'])
        ->call('removeComponentRow', 0)
        ->assertDispatched('ingredient-composition-removed', function (string $event, array $payload): bool {
            return $event === 'ingredient-composition-removed'
                && $payload['targetId'] === 'composition-share-0';
        })
        ->assertSet('data.components.0.component_ingredient_id', $components[1]->id)
        ->assertSet('data.components.1.component_ingredient_id', $components[2]->id)
        ->assertHasErrors(['data.components.1.percentage_in_parent'])
        ->assertHasNoErrors(['data.components.2.percentage_in_parent'])
        ->assertSeeHtml('id="composition-share-1-error"')
        ->assertSeeHtml('aria-invalid="true"')
        ->assertSeeHtml('aria-describedby="composition-share-1-error"')
        ->assertDontSeeHtml('aria-describedby="composition-share-0-error"');
});

it('calculates composition totals with the server locale parser', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $component = Livewire::test(IngredientEditor::class)
        ->set('data.components', [
            ['percentage_in_parent' => '4 0,5'],
            ['percentage_in_parent' => '59,5'],
        ]);

    expect($component->instance()->componentPercentageTotal())->toBe(100.0);
});

it('shows composition totals with the server tolerance and an actionable status', function (): void {
    $user = User::factory()->create();
    $componentIngredient = Ingredient::factory()->create(['is_active' => true]);

    $this->actingAs($user);

    $component = Livewire::test(IngredientEditor::class)
        ->set('data.ingredient_structure', 'blend')
        ->set('data.components', [[
            'component_ingredient_id' => $componentIngredient->id,
            'percentage_in_parent' => '99.96',
        ]]);

    $component
        ->assertSeeText('99.96%')
        ->assertSeeText('Add 0.04%')
        ->assertDontSeeText('Complete');

    $component->set('data.components.0.percentage_in_parent', '99.99');

    $component
        ->assertSeeText('99.99%')
        ->assertSeeText('Complete')
        ->assertDontSeeText('Add 0.01%');

    $component->set('data.components.0.percentage_in_parent', '100.02');

    $component
        ->assertSeeText('100.02%')
        ->assertSeeText('Remove 0.02%');
});

it('formats composition totals and adjustments with the user number locale', function (): void {
    $user = User::factory()->create(['number_locale' => 'fr_FR']);
    $componentIngredient = Ingredient::factory()->create(['is_active' => true]);

    $this->actingAs($user);

    $component = Livewire::test(IngredientEditor::class)
        ->set('data.ingredient_structure', 'blend')
        ->set('data.components', [[
            'component_ingredient_id' => $componentIngredient->id,
            'percentage_in_parent' => '99.96',
        ]]);

    $component
        ->assertSeeText('99,96%')
        ->assertSeeText('Add 0,04%');

    $component->set('data.components.0.percentage_in_parent', '100.02');

    $component
        ->assertSeeText('100,02%')
        ->assertSeeText('Remove 0,02%');
});

it('quick creates an active private ingredient and immediately adds it to the composition', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    Livewire::test(IngredientEditor::class)
        ->set('data.ingredient_structure', 'blend')
        ->set('quickComponentName', 'Calendula Flowers')
        ->set('quickComponentCategory', IngredientCategory::BotanicalsExtracts->value)
        ->call('createAndAddComponent')
        ->assertHasNoErrors()
        ->assertDispatched('ingredient-composition-added', function (string $event, array $payload): bool {
            return $event === 'ingredient-composition-added'
                && $payload['targetId'] === 'composition-share-0';
        })
        ->assertSet('quickComponentName', '')
        ->assertSet('quickComponentCategory', null)
        ->assertSet('data.components.0.percentage_in_parent', null);

    $component = Ingredient::query()
        ->where('display_name', 'Calendula Flowers')
        ->sole();

    expect($component->owner_id)->toBe($user->id)
        ->and($component->visibility)->toBe(Visibility::Private)
        ->and($component->is_active)->toBeTrue();
});

it('keeps quick create values when required data is missing', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    Livewire::test(IngredientEditor::class)
        ->set('quickComponentName', 'Calendula Flowers')
        ->call('createAndAddComponent')
        ->assertHasErrors(['quickComponentCategory' => 'required'])
        ->assertSet('quickComponentName', 'Calendula Flowers')
        ->assertNotDispatched('ingredient-composition-added');

    expect(Ingredient::query()->where('display_name', 'Calendula Flowers')->exists())->toBeFalse();
});

it('shows the plan limit when quick ingredient creation is rejected', function () {
    $user = User::factory()->create();
    $plan = Plan::factory()
        ->hasLimit('private_ingredients', 20)
        ->create(['is_default' => true]);

    $user->entitlements()->create([
        'plan_id' => $plan->id,
        'status' => 'active',
        'starts_at' => now(),
    ]);

    Ingredient::factory()
        ->count(20)
        ->create([
            'owner_type' => OwnerType::User,
            'owner_id' => $user->id,
            'visibility' => Visibility::Private,
        ]);

    $this->actingAs($user);

    Livewire::test(IngredientEditor::class)
        ->set('data.ingredient_structure', 'blend')
        ->set('quickComponentName', 'Calendula Flowers')
        ->set('quickComponentCategory', IngredientCategory::BotanicalsExtracts->value)
        ->call('createAndAddComponent')
        ->assertHasErrors(['plan'])
        ->assertSee('Your current plan allows 20 private ingredients.');

    expect(Ingredient::query()->where('display_name', 'Calendula Flowers')->exists())->toBeFalse();
});

it('keeps every ingredient draft field after a create quota error', function (): void {
    $user = User::factory()->create();
    $plan = Plan::factory()
        ->hasLimit('private_ingredients', 1)
        ->create(['is_default' => true]);

    $user->entitlements()->create([
        'plan_id' => $plan->id,
        'status' => 'active',
        'starts_at' => now(),
    ]);

    Ingredient::factory()->create([
        'owner_type' => OwnerType::User,
        'owner_id' => $user->id,
        'visibility' => Visibility::Private,
    ]);

    $this->actingAs($user);

    expect(app(EntitlementService::class)->usageFor($user)['private_ingredients'])
        ->toMatchArray(['used' => 1, 'limit' => 1, 'allowed' => false]);

    $component = Livewire::test(IngredientEditor::class)
        ->set('data.name', 'Draft lipid')
        ->set('data.inci_name', 'DRAFT LIPID')
        ->set('data.category', IngredientCategory::Lipids->value)
        ->set('data.subcategory', 'vegetable_oils')
        ->set('data.requires_aromatic_compliance', true)
        ->set('data.notes', 'Keep this draft after the quota message.')
        ->set('data.additional_identifiers', [[
            'scheme' => 'unii',
            'value' => 'DRAFT-UNII',
            'is_primary' => true,
        ]])
        ->call('save');

    $planErrorHtml = $component->html();
    $planErrorStart = strpos($planErrorHtml, 'data-ingredient-plan-error');
    $planErrorEnd = strpos($planErrorHtml, '</div>', $planErrorStart);
    $planError = substr($planErrorHtml, $planErrorStart, $planErrorEnd - $planErrorStart);
    $recoveryLinkMarker = strpos($planError, 'data-ingredient-plan-recovery-link');
    $recoveryLinkStart = strrpos(substr($planError, 0, $recoveryLinkMarker), '<a');
    $recoveryLinkEnd = strpos($planError, '>', $recoveryLinkMarker);
    $recoveryLink = substr($planError, $recoveryLinkStart, $recoveryLinkEnd - $recoveryLinkStart + 1);

    expect($planError)
        ->toContain('role="alert"')
        ->toContain('Your current plan allows 1 private ingredient.')
        ->toContain('Review private ingredients')
        ->and($recoveryLink)->toContain('href="'.route('ingredients.index').'"');

    $component
        ->assertHasErrors(['data.plan'])
        ->assertSet('data.name', 'Draft lipid')
        ->assertSet('data.inci_name', 'DRAFT LIPID')
        ->assertSet('data.category', IngredientCategory::Lipids->value)
        ->assertSet('data.subcategory', 'vegetable_oils')
        ->assertSet('data.requires_aromatic_compliance', true)
        ->assertSet('data.notes', 'Keep this draft after the quota message.')
        ->assertSet('data.additional_identifiers.0.value', 'DRAFT-UNII');

    expect(Ingredient::query()->where('display_name', 'Draft lipid')->exists())->toBeFalse();
});

it('does not quick create an ingredient when the composition is full', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    Livewire::test(IngredientEditor::class)
        ->set('data.components', array_fill(0, 20, [
            'component_ingredient_id' => 1,
            'percentage_in_parent' => 5,
        ]))
        ->set('quickComponentName', 'Overflow Ingredient')
        ->set('quickComponentCategory', IngredientCategory::Other->value)
        ->call('createAndAddComponent')
        ->assertHasErrors(['data.components']);

    expect(Ingredient::query()->where('display_name', 'Overflow Ingredient')->exists())->toBeFalse();
});

it('rejects an empty blend and components inaccessible to the author', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $privateIngredient = Ingredient::factory()->create([
        'owner_type' => OwnerType::User,
        'owner_id' => $otherUser->id,
        'visibility' => Visibility::Private,
    ]);

    $service = app(UserIngredientAuthoringService::class);

    expect(fn () => $service->create([
        'name' => 'Empty Blend',
        'category' => IngredientCategory::Other->value,
        'ingredient_structure' => 'blend',
        'components' => [],
    ], $user))->toThrow(ValidationException::class, 'Add at least one ingredient');

    expect(fn () => $service->create([
        'name' => 'Tampered Blend',
        'category' => IngredientCategory::Other->value,
        'ingredient_structure' => 'blend',
        'components' => [[
            'component_ingredient_id' => $privateIngredient->id,
            'percentage_in_parent' => 100,
        ]],
    ], $user))->toThrow(ValidationException::class, 'no longer available to you');
});

it('rejects inactive blend components during server-side persistence validation', function () {
    $user = User::factory()->create();
    $inactiveIngredient = Ingredient::factory()->create([
        'owner_type' => OwnerType::User,
        'owner_id' => $user->id,
        'visibility' => Visibility::Private,
        'is_active' => false,
    ]);

    expect(fn () => app(UserIngredientAuthoringService::class)->create([
        'name' => 'Inactive Component Blend',
        'category' => IngredientCategory::Other->value,
        'ingredient_structure' => 'blend',
        'components' => [[
            'component_ingredient_id' => $inactiveIngredient->id,
            'percentage_in_parent' => 100,
        ]],
    ], $user))->toThrow(ValidationException::class, 'no longer available to you');
});

it('persists the parent allergen declaration source for aromatic user ingredients', function () {
    $user = User::factory()->create();
    $allergen = Allergen::factory()->create(['inci_name' => 'LINALOOL']);

    $ingredient = app(UserIngredientAuthoringService::class)->create([
        'name' => 'Lavender EO',
        'category' => IngredientCategory::AromaticMaterials->value,
        'requires_aromatic_compliance' => true,
        'inci_name' => 'LAVANDULA ANGUSTIFOLIA OIL',
        'allergen_source_notes' => 'IFRA allergen statement',
        'allergen_entries' => [
            ['allergen_id' => $allergen->id, 'concentration_percent' => 1.0],
        ],
        'ifra' => ['limits' => []],
    ], $user);

    expect($ingredient->allergen_source_notes)->toBe('IFRA allergen statement')
        ->and($ingredient->allergenEntries)->toHaveCount(1);
});

it('persists an optional ingredient icon separately from the main image', function () {
    $user = User::factory()->create();
    $ingredient = app(UserIngredientAuthoringService::class)->create([
        'name' => 'Green Clay',
        'category' => IngredientCategory::MineralsSaltsPowders->value,
        'featured_image_path' => 'ingredients/featured-images/green-clay.webp',
        'featured_image_original_name' => 'Green clay portrait.webp',
        'icon_image_path' => 'ingredients/icons/green-clay-icon.webp',
        'icon_image_original_name' => 'Green clay icon.webp',
    ], $user);

    expect($ingredient->fresh())
        ->featured_image_path->toBe('ingredients/featured-images/green-clay.webp')
        ->featured_image_original_name->toBe('Green clay portrait.webp')
        ->icon_image_path->toBe('ingredients/icons/green-clay-icon.webp')
        ->icon_image_original_name->toBe('Green clay icon.webp');

    $updated = app(UserIngredientAuthoringService::class)->update($ingredient, [
        'name' => 'French Green Clay',
        'category' => IngredientCategory::MineralsSaltsPowders->value,
        'featured_image_path' => 'ingredients/featured-images/french-green-clay.webp',
        'featured_image_original_name' => 'French green clay portrait.webp',
        'icon_image_path' => 'ingredients/icons/french-green-clay-icon.webp',
        'icon_image_original_name' => 'French green clay icon.webp',
    ], $user);

    expect($updated->fresh())
        ->featured_image_original_name->toBe('French green clay portrait.webp')
        ->icon_image_original_name->toBe('French green clay icon.webp');
});

it('falls back to the main ingredient image when no icon exists for picker surfaces', function () {
    $ingredient = Ingredient::factory()->make([
        'featured_image_path' => 'ingredients/featured-images/green-clay.webp',
        'icon_image_path' => null,
    ]);

    expect($ingredient->pickerImageUrl())->toBe($ingredient->featuredImageUrl());
});

it('persists optional allergen and current ifra data for aromatic user ingredients', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $linalool = Allergen::factory()->create(['inci_name' => 'LINALOOL']);
    $limonene = Allergen::factory()->create(['inci_name' => 'LIMONENE']);
    $perfuming = IngredientFunction::factory()->create([
        'key' => 'perfuming',
        'name' => 'Perfuming',
        'sort_order' => 10,
    ]);
    $skinConditioning = IngredientFunction::factory()->create([
        'key' => 'skin_conditioning',
        'name' => 'Skin conditioning',
        'sort_order' => 20,
    ]);
    $category3 = IfraProductCategory::factory()->create([
        'code' => '3',
        'name' => 'Soap products',
        'is_active' => true,
    ]);
    $amendment = IfraAmendment::factory()->create(['code' => '51']);

    $ingredient = Ingredient::factory()->create([
        'category' => IngredientCategory::AromaticMaterials,
        'display_name' => 'Rose Essential Oil',
        'inci_name' => 'ROSA DAMASCENA FLOWER OIL',
        'owner_type' => OwnerType::User,
        'owner_id' => $user->id,
        'visibility' => Visibility::Private,
        'catalog_key' => 'USR-EO',
        'requires_aromatic_compliance' => true,
    ]);

    Livewire::test(IngredientEditor::class, ['ingredient' => $ingredient])
        ->set('data.name', 'Rose Essential Oil')
        ->set('data.category', IngredientCategory::AromaticMaterials->value)
        ->set('data.inci_name', 'ROSA DAMASCENA FLOWER OIL')
        ->set('data.function_ids', [$skinConditioning->id, $perfuming->id])
        ->set('data.allergen_entries', [
            [
                'allergen_id' => $linalool->id,
                'concentration_percent' => '0,42',
                'source_notes' => null,
            ],
            [
                'allergen_id' => $limonene->id,
                'concentration_percent' => '0,08',
                'source_notes' => 'Trace supplier declaration',
            ],
        ])
        ->set('data.ifra.reference_label', 'Current supplier IFRA')
        ->set('data.ifra.ifra_amendment_id', $amendment->id)
        ->set('data.ifra.peroxide_value', '2,5')
        ->set('data.ifra.source_notes', 'Indicative only')
        ->set('data.ifra.limits', [
            [
                'ifra_product_category_id' => $category3->id,
                'max_percentage' => '0,8',
                'restriction_note' => 'Rinse-off reference',
            ],
        ])
        ->call('save');

    $freshIngredient = $ingredient->fresh(['allergenEntries', 'functions', 'ifraCertificates.limits']);
    $currentIfra = $freshIngredient?->ifraCertificates->first();

    expect($freshIngredient?->allergenEntries)->toHaveCount(2)
        ->and($freshIngredient?->functions)->toHaveCount(2)
        ->and($freshIngredient?->functions->pluck('id')->all())->toEqual([$perfuming->id, $skinConditioning->id])
        ->and($freshIngredient?->allergenEntries->pluck('allergen_id')->all())->toEqualCanonicalizing([$linalool->id, $limonene->id])
        ->and($currentIfra?->ifra_amendment_id)->toBe($amendment->id)
        ->and((float) $currentIfra?->peroxide_value)->toBe(2.5)
        ->and($currentIfra?->limits)->toHaveCount(1)
        ->and((float) $currentIfra?->limits->first()->max_percentage)->toBe(0.8);

    $allergenIds = $freshIngredient?->allergenEntries->pluck('allergen_id')->all();

    Livewire::test(IngredientEditor::class, ['ingredient' => $freshIngredient])
        ->assertSet('data.requires_aromatic_compliance', true)
        ->set('data.requires_aromatic_compliance', false)
        ->call('save')
        ->assertHasNoErrors();

    $aromaticOff = $ingredient->fresh(['allergenEntries', 'ifraCertificates.limits']);

    expect($aromaticOff?->allergenEntries->pluck('allergen_id')->all())->toEqualCanonicalizing($allergenIds)
        ->and($aromaticOff?->ifraCertificates)->toHaveCount(1)
        ->and($aromaticOff?->ifraCertificates->first()?->ifra_amendment_id)->toBe($amendment->id)
        ->and((float) $aromaticOff?->ifraCertificates->first()?->peroxide_value)->toBe(2.5)
        ->and($aromaticOff?->ifraCertificates->first()?->limits)->toHaveCount(1)
        ->and((float) $aromaticOff?->ifraCertificates->first()?->limits->first()?->max_percentage)->toBe(0.8)
        ->and($aromaticOff?->ifraCertificates->first()?->limits->first()?->restriction_note)->toBe('Rinse-off reference');

    Livewire::test(IngredientEditor::class, ['ingredient' => $aromaticOff])
        ->assertSet('data.requires_aromatic_compliance', false)
        ->set('data.requires_aromatic_compliance', true)
        ->call('save')
        ->assertHasNoErrors();

    $aromaticOn = $ingredient->fresh(['allergenEntries', 'ifraCertificates.limits']);

    expect($aromaticOn?->allergenEntries->pluck('allergen_id')->all())->toEqualCanonicalizing($allergenIds)
        ->and($aromaticOn?->ifraCertificates)->toHaveCount(1)
        ->and($aromaticOn?->ifraCertificates->first()?->ifra_amendment_id)->toBe($amendment->id)
        ->and((float) $aromaticOn?->ifraCertificates->first()?->peroxide_value)->toBe(2.5)
        ->and($aromaticOn?->ifraCertificates->first()?->limits)->toHaveCount(1)
        ->and((float) $aromaticOn?->ifraCertificates->first()?->limits->first()?->max_percentage)->toBe(0.8)
        ->and($aromaticOn?->ifraCertificates->first()?->limits->first()?->restriction_note)->toBe('Rinse-off reference');
});

it('keeps persisted inactive IFRA categories and rejects untrusted category ids', function (): void {
    $user = User::factory()->create();
    $olderInactiveCategory = IfraProductCategory::factory()->create([
        'is_active' => false,
    ]);
    $latestInactiveCategory = IfraProductCategory::factory()->create([
        'is_active' => false,
    ]);
    $untrustedInactiveCategory = IfraProductCategory::factory()->create([
        'is_active' => false,
    ]);
    $ingredient = Ingredient::factory()->create([
        'category' => IngredientCategory::AromaticMaterials,
        'display_name' => 'Legacy aromatic ingredient',
        'owner_type' => OwnerType::User,
        'owner_id' => $user->id,
        'visibility' => Visibility::Private,
        'requires_aromatic_compliance' => true,
    ]);
    $olderCertificate = $ingredient->ifraCertificates()->create([
        'certificate_name' => 'Older IFRA certificate',
        'is_current' => true,
    ]);
    $olderCertificate->limits()->create([
        'ifra_product_category_id' => $olderInactiveCategory->id,
        'max_percentage' => 0,
    ]);
    $latestCertificate = $ingredient->ifraCertificates()->create([
        'certificate_name' => 'Latest IFRA certificate',
        'is_current' => true,
    ]);
    $latestCertificate->limits()->create([
        'ifra_product_category_id' => $latestInactiveCategory->id,
        'max_percentage' => 0,
    ]);

    $service = app(UserIngredientAuthoringService::class);
    $state = $service->formData($ingredient->fresh());

    DB::enableQueryLog();
    $updated = $service->update($ingredient, $state, $user);
    $categoryValidationQueries = collect(DB::getQueryLog())
        ->filter(fn (array $query): bool => str_contains(strtolower($query['query']), 'select "id" from "ifra_product_categories"'));
    DB::disableQueryLog();

    $updatedLatestCertificate = $updated->fresh('ifraCertificates.limits')->ifraCertificates->sortByDesc('id')->first();

    expect($updatedLatestCertificate?->limits)
        ->toHaveCount(1)
        ->and($updatedLatestCertificate?->limits->first()?->ifra_product_category_id)
        ->toBe($latestInactiveCategory->id)
        ->and($categoryValidationQueries)->toHaveCount(2);

    expect($updated->requires_aromatic_compliance)->toBeTrue()
        ->and(data_get($state, 'ifra.limits.0.ifra_product_category_id'))->toBe($latestInactiveCategory->id);

    $assertRejectedCategory = function (int $categoryId) use ($service, $updated, $state, $user): void {
        $state['ifra']['limits'][0]['ifra_product_category_id'] = $categoryId;

        try {
            $service->update($updated, $state, $user);
            test()->fail('An untrusted IFRA category should be rejected before persistence.');
        } catch (ValidationException $exception) {
            expect($exception->errors())
                ->toHaveKey('ifra.limits')
                ->toHaveKey('ifra.limits.0.ifra_product_category_id')
                ->and($exception->errors()['ifra.limits'])
                ->toContain(__('ingredients.editor.validation.ifra_category_unavailable'))
                ->and($exception->errors()['ifra.limits.0.ifra_product_category_id'])
                ->toContain(__('ingredients.editor.validation.ifra_category_unavailable'));
        }
    };

    $assertRejectedCategory($untrustedInactiveCategory->id);
    $assertRejectedCategory($olderInactiveCategory->id);
    $assertRejectedCategory($latestInactiveCategory->id + 100000);
});

it('accepts comma decimals throughout user soap chemistry fields', function () {
    $user = User::factory()->create();
    $fattyAcid = FattyAcid::factory()->create(['is_active' => true]);
    $source = Ingredient::factory()->create([
        'category' => IngredientCategory::Lipids,
        'display_name' => 'Platform chemistry oil',
        'owner_type' => null,
        'owner_id' => null,
        'is_soap_saponification_trusted' => true,
    ]);
    $source->sapProfile()->create(['koh_sap_value' => 0.188]);
    $source->fattyAcidEntries()->create([
        'fatty_acid_id' => $fattyAcid->id,
        'percentage' => 80.2,
    ]);
    $ingredient = app(UserIngredientAuthoringService::class)->duplicate($source, $user);

    $this->actingAs($user);

    Livewire::test(IngredientEditor::class, ['ingredient' => $ingredient])
        ->set('data.sap_profile.koh_sap_value', '0,188')
        ->set('data.sap_profile.iodine_value', '86,4')
        ->set('data.sap_profile.ins_value', '102,8')
        ->set('data.fatty_acid_entries', [[
            'fatty_acid_id' => $fattyAcid->id,
            'percentage' => '80,2',
        ]])
        ->call('save')
        ->assertHasNoErrors();

    $freshIngredient = $ingredient->fresh(['sapProfile', 'fattyAcidEntries']);

    expect((float) $freshIngredient->sapProfile->koh_sap_value)->toBe(0.188)
        ->and((float) $freshIngredient->sapProfile->iodine_value)->toBe(86.4)
        ->and((float) $freshIngredient->sapProfile->ins_value)->toBe(102.8)
        ->and((float) $freshIngredient->fattyAcidEntries->first()->percentage)->toBe(80.2);
});

it('shows and clears the inherited KOH SAP range error before saving', function (): void {
    $user = User::factory()->create();
    $source = Ingredient::factory()->create([
        'category' => IngredientCategory::Lipids,
        'owner_type' => null,
        'owner_id' => null,
        'is_soap_saponification_trusted' => true,
    ]);
    IngredientSapProfile::factory()->create(['ingredient_id' => $source->id, 'koh_sap_value' => 0.188]);
    $ingredient = app(UserIngredientAuthoringService::class)->duplicate($source, $user);
    $field = 'data.sap_profile.koh_sap_value';

    Livewire::actingAs($user)->test(IngredientEditor::class, ['ingredient' => $ingredient])
        ->set($field, '0,200')
        ->assertHasErrors([$field])
        ->assertSeeText(__('ingredients.editor.validation.soap_koh_tolerance', ['tolerance' => 3]))
        ->set($field, '190')
        ->assertHasNoErrors([$field]);

    expect((float) $ingredient->fresh('sapProfile')->sapProfile->koh_sap_value)->toBe(0.188);
});

it('derives the same NaOH SAP from decimal and professional KOH notation', function () {
    $this->seed(SupportedLocaleSeeder::class);
    $user = User::factory()->create(['locale' => 'fr', 'number_locale' => 'en_US']);
    $source = Ingredient::factory()->create([
        'category' => IngredientCategory::Lipids,
        'owner_type' => null,
        'owner_id' => null,
        'is_soap_saponification_trusted' => true,
        'requires_aromatic_compliance' => true,
    ]);
    $source->sapProfile()->create(['koh_sap_value' => 0.176]);
    $ingredient = app(UserIngredientAuthoringService::class)->duplicate($source, $user);

    $this->actingAs($user);

    Livewire::test(IngredientEditor::class, ['ingredient' => $ingredient])
        ->set('data.sap_profile.koh_sap_value', '0,176')
        ->assertSee('meq O₂/kg')
        ->assertSee('0.125')
        ->set('data.sap_profile.koh_sap_value', '0.176')
        ->assertSee('0.125')
        ->set('data.sap_profile.koh_sap_value', '176')
        ->assertSee('0.125')
        ->call('save')
        ->assertHasNoErrors();

    expect((float) $ingredient->fresh('sapProfile')->sapProfile->koh_sap_value)->toBe(0.176);
});

it('formats derived NaOH SAP with a comma when the number locale requires it', function (): void {
    $this->seed(SupportedLocaleSeeder::class);
    $user = User::factory()->create(['locale' => 'en', 'number_locale' => 'fr_FR']);
    $source = Ingredient::factory()->create([
        'category' => IngredientCategory::Lipids,
        'owner_type' => null,
        'owner_id' => null,
        'is_soap_saponification_trusted' => true,
    ]);
    $source->sapProfile()->create(['koh_sap_value' => 0.188]);
    $ingredient = app(UserIngredientAuthoringService::class)->duplicate($source, $user);

    $this->actingAs($user);

    Livewire::test(IngredientEditor::class, ['ingredient' => $ingredient])
        ->set('data.sap_profile.koh_sap_value', '0,188')
        ->assertSee('0,134')
        ->assertDontSee('0,134044');
});

it('shows a placeholder when the editable KOH SAP input is missing', function (): void {
    $user = User::factory()->create();
    $source = Ingredient::factory()->create([
        'category' => IngredientCategory::Lipids,
        'owner_type' => null,
        'owner_id' => null,
        'is_soap_saponification_trusted' => true,
    ]);
    $source->sapProfile()->create(['koh_sap_value' => 0.188]);
    $ingredient = app(UserIngredientAuthoringService::class)->duplicate($source, $user);

    $this->actingAs($user);

    $component = Livewire::test(IngredientEditor::class, ['ingredient' => $ingredient])
        ->set('data.sap_profile.koh_sap_value', null)
        ->assertSet('data.sap_profile.koh_sap_value', null);

    $naohEntry = $component->instance()->form->getComponent('sap_profile.naoh_sap_value', withHidden: true);

    expect($naohEntry->getState())->toBe('Not available')
        ->and($component->html())->not->toContain('0.134');
});

it('returns professional KOH notation to the canonical decimal scale', function () {
    $user = User::factory()->create();
    $source = Ingredient::factory()->create([
        'category' => IngredientCategory::Lipids,
        'owner_type' => null,
        'owner_id' => null,
        'is_soap_saponification_trusted' => true,
    ]);
    $source->sapProfile()->create(['koh_sap_value' => 0.18]);
    $ingredient = app(UserIngredientAuthoringService::class)->duplicate($source, $user);

    $this->actingAs($user);

    Livewire::test(IngredientEditor::class, ['ingredient' => $ingredient])
        ->set('data.sap_profile.koh_sap_value', '180')
        ->assertSet('data.sap_profile.koh_sap_value', '0.180');
});

it('keeps invalid KOH input visible so validation can explain it', function () {
    $user = User::factory()->create();
    $source = Ingredient::factory()->create([
        'category' => IngredientCategory::Lipids,
        'owner_type' => null,
        'owner_id' => null,
        'is_soap_saponification_trusted' => true,
    ]);
    $source->sapProfile()->create(['koh_sap_value' => 0.18]);
    $ingredient = app(UserIngredientAuthoringService::class)->duplicate($source, $user);

    $this->actingAs($user);

    Livewire::test(IngredientEditor::class, ['ingredient' => $ingredient])
        ->set('data.sap_profile.koh_sap_value', 'not-a-number')
        ->assertSet('data.sap_profile.koh_sap_value', 'not-a-number')
        ->call('save')
        ->assertHasErrors(['data.sap_profile.koh_sap_value']);
});

it('shows one live fatty acid profile total without repeating the total rule on every row', function () {
    $this->seed(SupportedLocaleSeeder::class);
    $user = User::factory()->create(['locale' => 'en', 'number_locale' => 'fr_FR']);
    $oleic = FattyAcid::factory()->create(['name' => 'Oleic', 'is_active' => true]);
    $lauric = FattyAcid::factory()->create(['name' => 'Lauric', 'is_active' => true]);
    $source = Ingredient::factory()->create([
        'category' => IngredientCategory::Lipids,
        'owner_type' => null,
        'is_soap_saponification_trusted' => true,
    ]);
    $source->sapProfile()->create(['koh_sap_value' => 0.18]);
    $source->fattyAcidEntries()->createMany([
        ['fatty_acid_id' => $oleic->id, 'percentage' => 60],
        ['fatty_acid_id' => $lauric->id, 'percentage' => 20],
    ]);
    $copy = app(UserIngredientAuthoringService::class)->duplicate($source, $user);

    $this->actingAs($user);

    Livewire::test(IngredientEditor::class, ['ingredient' => $copy])
        ->assertSee('Fatty acid total')
        ->assertSee('80,0%')
        ->assertSee('Required total: 80–100%')
        ->assertSee('Allowed: 48,0%–72,0%.')
        ->assertDontSee('The complete profile must total 80%–100%.')
        ->set('data.fatty_acid_entries', [
            ['fatty_acid_id' => $oleic->id, 'percentage' => '60,5'],
            ['fatty_acid_id' => $lauric->id, 'percentage' => '24,5'],
        ])
        ->assertSee('85,0%')
        ->set('data.fatty_acid_entries', [])
        ->assertSee('No fatty-acid profile recorded. If you add one, its total must be 80–100%.')
        ->assertDontSee('Required total: 80–100%');
});

it('presents fatty acid entries to one decimal without changing untouched stored precision', function () {
    $user = User::factory()->create();
    $fattyAcid = FattyAcid::factory()->create(['is_active' => true]);
    $ingredient = Ingredient::factory()->create([
        'category' => IngredientCategory::Lipids,
        'owner_type' => OwnerType::User,
        'owner_id' => $user->id,
        'visibility' => Visibility::Private,
    ]);
    $ingredient->fattyAcidEntries()->create([
        'fatty_acid_id' => $fattyAcid->id,
        'percentage' => 0.25,
    ]);

    $this->actingAs($user);

    $component = Livewire::test(IngredientEditor::class, ['ingredient' => $ingredient]);
    $row = collect($component->get('data.fatty_acid_entries'))->first();

    expect((float) $row['percentage'])->toBe(0.3)
        ->and((float) $row['_original_percentage'])->toBe(0.25);

    $component
        ->set('data.name', 'Renamed oil')
        ->call('save')
        ->assertHasNoErrors();

    expect((float) $ingredient->fresh('fattyAcidEntries')->fattyAcidEntries->first()->percentage)->toBe(0.25);
});

it('shows trusted KOH validation errors in the customer ingredient form without partially saving', function () {
    $user = User::factory()->create();
    $source = Ingredient::factory()->create([
        'category' => IngredientCategory::Lipids,
        'display_name' => 'Platform olive oil',
        'owner_type' => null,
        'is_soap_saponification_trusted' => true,
    ]);
    $source->sapProfile()->create(['koh_sap_value' => 0.188]);
    $copy = app(UserIngredientAuthoringService::class)->duplicate($source, $user);

    $this->actingAs($user);

    Livewire::test(IngredientEditor::class, ['ingredient' => $copy])
        ->set('data.name', 'Should not persist')
        ->set('data.sap_profile.koh_sap_value', '0.195')
        ->set('data.is_soap_saponification_trusted', false)
        ->set('data.source_data.user_authoring.trusted_koh_sap_value', '0.195')
        ->call('save')
        ->assertHasErrors(['data.sap_profile.koh_sap_value'])
        ->assertSee('Allowed KOH SAP range: 0.182360–0.193640 g KOH/g oil');

    expect($copy->fresh()->display_name)->toBe('Platform olive oil')
        ->and($copy->fresh()->is_soap_saponification_trusted)->toBeTrue();
});

it('creates missing composite components as private ingredients before they are referenced', function () {
    $user = User::factory()->create();
    $service = app(UserIngredientAuthoringService::class);

    $component = $service->createInlineComponent([
        'name' => 'Calendula Flowers',
        'category' => IngredientCategory::Other->value,
        'inci_name' => 'CALENDULA OFFICINALIS FLOWER',
    ], $user);

    $macerate = $service->create([
        'name' => 'Calendula Macerate',
        'category' => IngredientCategory::Lipids->value,
        'inci_name' => 'HELIANTHUS ANNUUS SEED OIL, CALENDULA OFFICINALIS FLOWER',
        'components' => [
            [
                'component_ingredient_id' => $component->id,
                'percentage_in_parent' => 100,
                'source_notes' => 'Botanical fraction',
            ],
        ],
    ], $user);

    $workspace = $user->refresh()->company();

    expect($component->owner_type)->toBe(OwnerType::Workspace)
        ->and($component->owner_id)->toBe($workspace?->id)
        ->and($component->visibility)->toBe(Visibility::Private)
        ->and($component->is_active)->toBeTrue()
        ->and($macerate->components)->toHaveCount(1)
        ->and($macerate->components->first()->component_ingredient_id)->toBe($component->id);
});

it('keeps user carrier oils out of the soap saponification lane', function () {
    $user = User::factory()->create();

    $ingredient = app(UserIngredientAuthoringService::class)->create([
        'name' => 'My experimental oil',
        'category' => IngredientCategory::Lipids->value,
        'inci_name' => 'EXPERIMENTAL OIL',
        'sap_profile' => [
            'koh_sap_value' => 0.188,
            'iodine_value' => 86.4,
            'ins_value' => 102.8,
        ],
        'fatty_acid_entries' => [],
    ], $user);

    expect($ingredient->is_soap_saponification_trusted)->toBeFalse()
        ->and($ingredient->availableWorkbenchPhases())
        ->toContain('additives')
        ->not->toContain('saponified_oils');
});

it('ignores a tampered soap trust flag when creating a manual lipid', function (): void {
    $user = User::factory()->create();

    $ingredient = app(UserIngredientAuthoringService::class)->create([
        'name' => 'Tampered manual lipid',
        'category' => IngredientCategory::Lipids->value,
        'is_soap_saponification_trusted' => true,
        'sap_profile' => [
            'koh_sap_value' => 0.188,
        ],
        'source_data' => [
            'user_authoring' => [
                'trusted_koh_sap_value' => 0.188,
            ],
        ],
    ], $user);

    expect($ingredient->is_soap_saponification_trusted)->toBeFalse()
        ->and($ingredient->source_data)->not->toHaveKey('user_authoring');
});

it('preserves entered CAS and EC identifier values when saving a user ingredient', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $ingredient = Ingredient::factory()->create([
        'category' => IngredientCategory::Lipids,
        'display_name' => 'Olive oil virgin',
        'inci_name' => 'Olea europaea fruit oil',
        'owner_type' => OwnerType::User,
        'owner_id' => $user->id,
        'visibility' => Visibility::Private,
        'catalog_key' => 'USR-OLIVE',
        'is_soap_saponification_trusted' => true,
    ]);
    $ingredient->identifiers()->createMany([
        ['scheme' => 'cas', 'value' => '8001-25-00', 'normalized_value' => '8001-25-00', 'is_primary' => true],
        ['scheme' => 'ec', 'value' => '232-277-00', 'normalized_value' => '232-277-00', 'is_primary' => true],
    ]);

    Livewire::test(IngredientEditor::class, ['ingredient' => $ingredient])
        ->set('data.name', 'Olive oil virgin')
        ->set('data.category', IngredientCategory::Lipids->value)
        ->set('data.inci_name', 'Olea europaea fruit oil')
        ->set('data.cas_number', '8001-25-00')
        ->set('data.ec_number', '232-277-00')
        ->call('save')
        ->assertHasNoErrors();

    $ingredient->refresh();

    $ingredient->load('identifiers');

    expect($ingredient->identifiers->where('scheme', 'cas')->value('value'))->toBe('8001-25-00')
        ->and($ingredient->identifiers->where('scheme', 'ec')->value('value'))->toBe('232-277-00');
});

it('deletes replaced ingredient media from storage during update', function () {
    Storage::fake('public');

    config([
        'media.disk' => 'public',
        'media.visibility' => 'public',
    ]);

    $user = User::factory()->create();
    $ingredient = Ingredient::factory()->create([
        'owner_type' => OwnerType::User,
        'owner_id' => $user->id,
        'visibility' => Visibility::Private,
        'featured_image_path' => 'ingredients/featured-images/original.webp',
        'featured_image_original_name' => 'Original ingredient portrait.webp',
        'icon_image_path' => 'ingredients/icons/original-icon.webp',
        'icon_image_original_name' => 'Original ingredient icon.webp',
    ]);

    Storage::disk('public')->put('ingredients/featured-images/original.webp', 'old-image');
    Storage::disk('public')->put('ingredients/icons/original-icon.webp', 'old-icon');

    $updated = app(UserIngredientAuthoringService::class)->update($ingredient, [
        'name' => $ingredient->display_name,
        'category' => $ingredient->category->value,
        'featured_image_path' => null,
        'featured_image_original_name' => 'Stale ingredient portrait.webp',
        'icon_image_path' => null,
        'icon_image_original_name' => 'Stale ingredient icon.webp',
    ], $user);

    expect(Storage::disk('public')->exists('ingredients/featured-images/original.webp'))->toBeFalse()
        ->and(Storage::disk('public')->exists('ingredients/icons/original-icon.webp'))->toBeFalse()
        ->and($updated->featured_image_path)->toBeNull()
        ->and($updated->featured_image_original_name)->toBeNull()
        ->and($updated->icon_image_path)->toBeNull()
        ->and($updated->icon_image_original_name)->toBeNull();
});

it('omits soapmaking alkalis from the workspace-authorable category options', function () {
    $options = IngredientCategory::workspaceAuthorableOptions();

    expect($options)->not->toHaveKey(IngredientCategory::SoapmakingAlkalis->value)
        ->and($options)->toHaveKey(IngredientCategory::Lipids->value)
        ->and($options)->toHaveKey(IngredientCategory::PhAdjustersBuffers->value)
        ->and(IngredientCategory::options())->toHaveKey(IngredientCategory::SoapmakingAlkalis->value);
});

it('does not render the soapmaking alkalis option in the workspace editor selectors', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    Livewire::test(IngredientEditor::class)
        ->assertDontSee('value="soapmaking_alkalis"', escape: false)
        ->assertSee('value="lipids"', escape: false);
});

it('rejects a crafted create request with the soapmaking alkalis category', function () {
    $user = User::factory()->create();

    expect(fn () => app(UserIngredientAuthoringService::class)->create([
        'name' => 'My Caustic Soda',
        'category' => IngredientCategory::SoapmakingAlkalis->value,
    ], $user))->toThrow(
        ValidationException::class,
        __('ingredients.editor.validation.soapmaking_alkalis_platform_only'),
    );

    expect(Ingredient::query()->where('display_name', 'My Caustic Soda')->exists())->toBeFalse();
});

it('rejects reclassifying a workspace ingredient into soapmaking alkalis', function () {
    $user = User::factory()->create();
    $ingredient = Ingredient::factory()->create([
        'category' => IngredientCategory::MineralsSaltsPowders,
        'owner_type' => OwnerType::User,
        'owner_id' => $user->id,
        'visibility' => Visibility::Private,
    ]);

    expect(fn () => app(UserIngredientAuthoringService::class)->update($ingredient, [
        'name' => $ingredient->display_name,
        'category' => IngredientCategory::SoapmakingAlkalis->value,
    ], $user))->toThrow(
        ValidationException::class,
        __('ingredients.editor.validation.soapmaking_alkalis_platform_only'),
    );

    expect($ingredient->refresh()->category)->toBe(IngredientCategory::MineralsSaltsPowders);
});

it('guards quick blend-component creation against the soapmaking alkalis category', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    Livewire::test(IngredientEditor::class)
        ->set('quickComponentName', 'Quick Potash')
        ->set('quickComponentCategory', IngredientCategory::SoapmakingAlkalis->value)
        ->call('createAndAddComponent')
        ->assertHasErrors(['category']);

    expect(Ingredient::query()->where('display_name', 'Quick Potash')->exists())->toBeFalse();
});

it('keeps blend component names and INCI separate even when INCI contains parentheses', function () {
    $user = User::factory()->create();
    $oil = Ingredient::factory()->create(['display_name' => 'High oleic sunflower oil', 'inci_name' => 'HELIANTHUS ANNUUS (SUNFLOWER) SEED OIL', 'is_active' => true]);
    $this->actingAs($user);

    $editor = Livewire::test(IngredientEditor::class);
    $option = $editor->instance()->componentIngredientOptions()[$oil->id];

    expect($option)->toBe(['name' => 'High oleic sunflower oil', 'inci_name' => 'HELIANTHUS ANNUUS (SUNFLOWER) SEED OIL', 'soap_chemistry' => null]);
});

it('keeps inherited soap sources out of editable duplicate data without erasing provenance', function () {
    $user = User::factory()->create();
    $source = Ingredient::factory()->create(['category' => IngredientCategory::Lipids, 'is_soap_saponification_trusted' => true, 'is_active' => true]);
    IngredientSapProfile::factory()->create(['ingredient_id' => $source->id, 'koh_sap_value' => 0.19, 'source_notes' => 'INTERNAL SAP PROVENANCE']);
    $fattyAcid = FattyAcid::factory()->create();
    IngredientFattyAcid::factory()->create(['ingredient_id' => $source->id, 'fatty_acid_id' => $fattyAcid->id, 'percentage' => 85, 'source_notes' => 'INTERNAL FATTY ACID PROVENANCE']);
    $this->actingAs($user);
    $service = app(UserIngredientAuthoringService::class);
    $copy = $service->duplicate($source, $user);

    $editor = Livewire::test(IngredientEditor::class, ['ingredient' => $copy])
        ->assertDontSee('INTERNAL SAP PROVENANCE')
        ->assertDontSee('INTERNAL FATTY ACID PROVENANCE');
    expect($editor->get('data.sap_profile'))->not->toHaveKey('source_notes')
        ->and(collect($editor->get('data.fatty_acid_entries'))->first())->not->toHaveKey('source_notes');

    $fattyRowKey = array_key_first($editor->get('data.fatty_acid_entries'));
    $editor->set('data.sap_profile.source_notes', 'Client replacement')
        ->set('data.fatty_acid_entries.'.$fattyRowKey.'.source_notes', 'Client replacement')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDontSee('INTERNAL SAP PROVENANCE')
        ->assertDontSee('INTERNAL FATTY ACID PROVENANCE');

    expect($copy->fresh()->sapProfile->source_notes)->toBe('INTERNAL SAP PROVENANCE')
        ->and($copy->fresh()->fattyAcidEntries->first()->source_notes)->toBe('INTERNAL FATTY ACID PROVENANCE');
});
