<?php

namespace App\Services;

use App\Enums\ProductionBenchEntitlementStatus;
use App\Enums\WorkspaceMemberRole;
use App\Enums\WorkspaceModule;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceProductionEntitlement;
use Closure;

class WorkspaceAuthorization
{
    public function __construct(
        private readonly WorkspaceCapabilities $capabilities,
        private readonly WorkspaceRetrieval $retrieval,
    ) {}

    public function role(User $user, int $workspaceId): ?WorkspaceMemberRole
    {
        $workspace = $this->selectedCompany($user);

        return $workspace?->id === $workspaceId ? $this->workspaceRole($user, $workspace) : null;
    }

    public function selectedWorkspace(User $user): ?Workspace
    {
        return $this->selectedWorkspaceWithRole($user)['workspace'] ?? null;
    }

    /** @return array{workspace: Workspace, role: WorkspaceMemberRole}|null */
    public function selectedWorkspaceWithRole(User $user): ?array
    {
        $workspace = $this->selectedCompany($user);
        if ($workspace === null) {
            return null;
        }

        $role = $this->workspaceRole($user, $workspace);

        return $role === null ? null : ['workspace' => $workspace, 'role' => $role];
    }

    public function selectedCompany(User $user): ?Workspace
    {
        [$checkedUser, $checkedWorkspace] = request()->attributes->get(WorkspaceRetrieval::CHECKED_WORKSPACE, [null, null]);

        return $checkedUser === $user->id ? $checkedWorkspace : $user->company(fresh: true);
    }

    public function withSelection(User $user, Closure $callback, bool $fresh = false, bool $useMiddlewareRead = false): mixed
    {
        $attributes = request()->attributes;
        $previous = $attributes->get(WorkspaceRetrieval::CHECKED_WORKSPACE);
        [$checkedUser, $checkedWorkspace] = $useMiddlewareRead
            ? $attributes->get(WorkspaceRetrieval::MIDDLEWARE_WORKSPACE, [null, null])
            : ($previous ?? [null, null]);
        $workspace = ! $fresh && $checkedUser === $user->id ? $checkedWorkspace : $user->company(fresh: true);
        $attributes->set(WorkspaceRetrieval::CHECKED_WORKSPACE, [$user->id, $workspace]);

        try {
            return $callback($workspace);
        } finally {
            if ($previous === null) {
                $attributes->remove(WorkspaceRetrieval::CHECKED_WORKSPACE);
            } else {
                $attributes->set(WorkspaceRetrieval::CHECKED_WORKSPACE, $previous);
            }
        }
    }

    public function refreshPaidAccess(User $user): void
    {
        [$checkedUser, $workspace] = request()->attributes->get(WorkspaceRetrieval::CHECKED_WORKSPACE, [null, null]);
        if ($checkedUser === $user->id && $workspace instanceof Workspace) {
            $workspace->setAttribute(WorkspaceRetrieval::PAID_ACCESS_ENDED_AT, $this->retrieval->paidAccessEndedAt($workspace, fresh: true));
        }
    }

    public function canAccessWorkspace(User $user, Workspace $workspace): bool
    {
        return $this->workspaceRole($user, $workspace) !== null;
    }

    private function workspaceRole(User $user, Workspace $workspace): ?WorkspaceMemberRole
    {
        $deadline = $this->retrieval->deadline($workspace);
        if ($deadline !== null) {
            if (now()->gte($deadline)) {
                return null;
            }

            if ($workspace->owner_user_id === $user->id
                || ($user->workspaceRoleFor($workspace->id) !== null && $this->capabilities->allowsCollaboration($workspace))) {
                return WorkspaceMemberRole::Viewer;
            }

            return null;
        }

        if ($workspace->owner_user_id === $user->id) {
            return WorkspaceMemberRole::Owner;
        }

        $role = $user->workspaceRoleFor($workspace->id);

        return $role !== null && $this->capabilities->allowsCollaboration($workspace) ? $role : null;
    }

    public function canView(User $user, int $workspaceId): bool
    {
        return $this->role($user, $workspaceId) !== null;
    }

    public function canEdit(User $user, int $workspaceId): bool
    {
        return in_array($this->role($user, $workspaceId), [
            WorkspaceMemberRole::Owner,
            WorkspaceMemberRole::Admin,
            WorkspaceMemberRole::Editor,
        ], true);
    }

    public function canManage(User $user, int $workspaceId): bool
    {
        return $this->canManageAny($user, [$workspaceId]);
    }

    /** @param list<int|null> $workspaceIds */
    public function canManageAny(User $user, array $workspaceIds): bool
    {
        $workspace = $user->company(fresh: true);

        return $workspace !== null && in_array($workspace->id, $workspaceIds, true) && in_array($this->workspaceRole($user, $workspace), [
            WorkspaceMemberRole::Owner,
            WorkspaceMemberRole::Admin,
        ], true);
    }

    public function canViewModule(User $user, int $workspaceId, WorkspaceModule $module): bool
    {
        return $this->canView($user, $workspaceId) && match ($module) {
            WorkspaceModule::Formulation => true,
            WorkspaceModule::ProductionBench => WorkspaceProductionEntitlement::query()
                ->where('workspace_id', $workspaceId)
                ->whereIn('status', [ProductionBenchEntitlementStatus::Active, ProductionBenchEntitlementStatus::Cancelled])
                ->exists(),
        };
    }

    public function canEditModule(User $user, int $workspaceId, WorkspaceModule $module): bool
    {
        return $this->canEdit($user, $workspaceId) && match ($module) {
            WorkspaceModule::Formulation => true,
            WorkspaceModule::ProductionBench => WorkspaceProductionEntitlement::query()
                ->where('workspace_id', $workspaceId)
                ->where('status', ProductionBenchEntitlementStatus::Active)
                ->exists(),
        };
    }
}
