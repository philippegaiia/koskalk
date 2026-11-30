<?php

namespace App\Policies\Concerns;

use App\Enums\WorkspaceMemberRole;
use App\Models\User;
use App\Models\Workspace;
use App\Services\WorkspaceAuthorization;

trait HandlesWorkspaceAuthorization
{
    protected function canAccessWorkspace(User $user, Workspace $workspace): bool
    {
        return app(WorkspaceAuthorization::class)->canView($user, $workspace->id);
    }

    protected function canManageWorkspace(User $user, Workspace $workspace): bool
    {
        return $this->canManageAnyWorkspace($user, [$workspace->id]);
    }

    /** @param list<int|null> $workspaceIds */
    protected function canManageAnyWorkspace(User $user, array $workspaceIds): bool
    {
        return app(WorkspaceAuthorization::class)->canManageAny($user, $workspaceIds);
    }

    protected function canEditWorkspaceRecords(User $user, int $workspaceId): bool
    {
        return $this->workspaceHasRole($user, $workspaceId, [
            WorkspaceMemberRole::Owner,
            WorkspaceMemberRole::Admin,
            WorkspaceMemberRole::Editor,
        ]);
    }

    protected function canDeleteWorkspaceRecords(User $user, int $workspaceId): bool
    {
        return $this->workspaceHasRole($user, $workspaceId, [
            WorkspaceMemberRole::Owner,
            WorkspaceMemberRole::Admin,
        ]);
    }

    protected function workspaceHasRole(User $user, int $workspaceId, array $allowedRoles): bool
    {
        return in_array(app(WorkspaceAuthorization::class)->role($user, $workspaceId), $allowedRoles, true);
    }
}
