<?php

use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use Filament\Actions\Testing\TestAction;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

it('rejects direct deletion of a user who owns a workspace', function (): void {
    $owner = User::factory()->create();
    $workspace = Workspace::factory()->for($owner, 'owner')->create();

    expect(fn () => DB::transaction(fn () => User::query()->whereKey($owner->id)->delete()))
        ->toThrow(QueryException::class);

    $this->assertModelExists($owner);
    $this->assertModelExists($workspace);
});

it('explains why an admin cannot delete a user who owns a workspace', function (bool $fromTable): void {
    $admin = User::factory()->admin()->create();
    $owner = User::factory()->create();
    $workspace = Workspace::factory()->for($owner, 'owner')->create();
    $this->actingAs($admin);

    $page = $fromTable
        ? Livewire::test(ListUsers::class)
        : Livewire::test(EditUser::class, ['record' => $owner->id]);
    $delete = $fromTable ? TestAction::make('delete')->table($owner) : 'delete';

    $page->callAction($delete)
        ->assertNotified('User still owns a workspace');

    $this->assertModelExists($owner);
    $this->assertModelExists($workspace);
})->with([
    'edit page' => [false],
    'users table' => [true],
]);

it('allows deleting a user who belongs to another workspace without deleting that workspace', function (): void {
    $admin = User::factory()->admin()->create();
    $member = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $membership = WorkspaceMember::factory()->for($workspace)->for($member, 'user')->create();
    $this->actingAs($admin);

    Livewire::test(ListUsers::class)
        ->callAction(TestAction::make('delete')->table($member));

    $this->assertModelMissing($member);
    $this->assertModelMissing($membership);
    $this->assertModelExists($workspace);
});
