<?php

namespace App\Services;

use App\Enums\ProductionBenchEntitlementStatus;
use App\Enums\WorkspaceMemberRole;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceProductionEntitlement;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductionBenchAccess
{
    public function __construct(
        private readonly WorkspaceAuthorization $authorization,
        private readonly WorkspaceRetrieval $retrieval,
    ) {}

    public function activate(User $actor, Workspace $workspace): WorkspaceProductionEntitlement
    {
        return $this->writeStatus($actor, $workspace, ProductionBenchEntitlementStatus::Active);
    }

    public function cancel(User $actor, Workspace $workspace): WorkspaceProductionEntitlement
    {
        return $this->writeStatus($actor, $workspace, ProductionBenchEntitlementStatus::Cancelled);
    }

    public function resume(User $actor, Workspace $workspace): WorkspaceProductionEntitlement
    {
        return $this->writeStatus($actor, $workspace, ProductionBenchEntitlementStatus::Active);
    }

    public function canManageEntitlement(User $actor, Workspace $workspace): bool
    {
        return $this->authorization->role($actor, $workspace->id) === WorkspaceMemberRole::Owner;
    }

    public function isActive(Workspace $workspace): bool
    {
        return $this->retrieval->deadline($workspace) === null && WorkspaceProductionEntitlement::query()
            ->whereBelongsTo($workspace)
            ->where('status', ProductionBenchEntitlementStatus::Active)
            ->exists();
    }

    public function isReadOnly(Workspace $workspace): bool
    {
        $deadline = $this->retrieval->deadline($workspace);
        $status = WorkspaceProductionEntitlement::query()->whereBelongsTo($workspace)->value('status');

        return $deadline === null
            ? $status === ProductionBenchEntitlementStatus::Cancelled
            : $deadline->isFuture() && $status !== null;
    }

    public function canWrite(User $actor, Workspace $workspace): bool
    {
        return $this->hasManageRole($actor, $workspace) && $this->isActive($workspace);
    }

    public function canConfigure(User $actor, Workspace $workspace): bool
    {
        return $this->authorization->canManage($actor, $workspace->id) && $this->isActive($workspace);
    }

    /** @return array{isActive: bool, isReadOnly: bool, canWrite: bool} */
    public function viewState(User $actor, Workspace $workspace): array
    {
        $status = WorkspaceProductionEntitlement::query()->whereBelongsTo($workspace)->value('status');
        $deadline = $this->retrieval->deadline($workspace);
        $isActive = $status === ProductionBenchEntitlementStatus::Active && $deadline === null;

        return [
            'isActive' => $isActive,
            'isReadOnly' => $deadline === null
                ? $status === ProductionBenchEntitlementStatus::Cancelled
                : $deadline->isFuture() && $status !== null,
            'canWrite' => $isActive && $this->hasManageRole($actor, $workspace),
        ];
    }

    public function assertWritable(User $actor, Workspace $workspace): void
    {
        $this->assertCanManage($actor, $workspace);

        if ($this->isActive($workspace)) {
            return;
        }

        $message = $this->isReadOnly($workspace)
            ? __('production_bench.access.read_only')
            : __('production_bench.access.inactive');

        throw ValidationException::withMessages([
            'production_bench' => $message,
        ]);
    }

    public function assertReadable(User $actor, Workspace $workspace): void
    {
        if (! $this->authorization->canView($actor, $workspace->id)) {
            throw new AuthorizationException;
        }
    }

    public function assertCanConfigure(User $actor, Workspace $workspace): void
    {
        $this->assertWritable($actor, $workspace);

        if (! $this->authorization->canManage($actor, $workspace->id)) {
            throw new AuthorizationException;
        }
    }

    private function writeStatus(
        User $actor,
        Workspace $workspace,
        ProductionBenchEntitlementStatus $status,
    ): WorkspaceProductionEntitlement {
        if (! $this->canManageEntitlement($actor, $workspace)) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($actor, $status, $workspace): WorkspaceProductionEntitlement {
            $lockedWorkspace = Workspace::withoutGlobalScopes()
                ->lockForUpdate()
                ->findOrFail($workspace->id);

            if (! $this->canManageEntitlement($actor, $lockedWorkspace)) {
                throw new AuthorizationException;
            }

            $entitlement = WorkspaceProductionEntitlement::query()
                ->whereBelongsTo($lockedWorkspace)
                ->lockForUpdate()
                ->first();

            $values = $status === ProductionBenchEntitlementStatus::Active
                ? [
                    'status' => $status,
                    'activated_at' => now(),
                    'cancelled_at' => null,
                    'archive_eligible_at' => null,
                ]
                : [
                    'status' => $status,
                    'cancelled_at' => now(),
                    'archive_eligible_at' => now()->addMonthsNoOverflow(48),
                ];

            if (! $entitlement instanceof WorkspaceProductionEntitlement) {
                return WorkspaceProductionEntitlement::query()->create([
                    'workspace_id' => $lockedWorkspace->id,
                    ...$values,
                ]);
            }

            $entitlement->update($values);

            return $entitlement->refresh();
        }, attempts: 5);
    }

    private function assertCanManage(User $actor, Workspace $workspace): void
    {
        if (! $this->hasManageRole($actor, $workspace)) {
            throw new AuthorizationException;
        }
    }

    private function hasManageRole(User $actor, Workspace $workspace): bool
    {
        return $this->authorization->canEdit($actor, $workspace->id);
    }
}
