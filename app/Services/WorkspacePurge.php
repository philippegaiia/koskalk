<?php

namespace App\Services;

use App\Enums\FormulaShareStatus;
use App\Enums\WorkspaceClosureReviewOutcome;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceClosureReview;
use DomainException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class WorkspacePurge
{
    public function __construct(
        private readonly WorkspaceRetrieval $retrieval,
        private readonly WorkspacePurgeRecords $records,
    ) {}

    public function isEnabled(): bool
    {
        return config('workspace-purge.enabled') && DB::getDriverName() === 'pgsql';
    }

    /** @param array{workspace_id: int, owner_user_id: int, paid_access_ended_at: string} $period */
    public function permanentlyDelete(User $operator, array $period, string $confirmation): void
    {
        Gate::forUser($operator->fresh())->authorize('review', WorkspaceClosureReview::class);

        if (! $this->isEnabled()) {
            throw new DomainException('Permanent workspace deletion is disabled.');
        }

        DB::transaction(function () use ($operator, $period, $confirmation): void {
            $owner = User::query()->lockForUpdate()->findOrFail($period['owner_user_id']);
            $workspace = Workspace::withoutGlobalScopes()->lockForUpdate()->findOrFail($period['workspace_id']);
            $owner->entitlements()->whereIn('source', ['paddle', 'creem'])->lockForUpdate()->get(['id']);

            if ($workspace->owner_user_id !== $owner->id
                || $this->retrieval->paidAccessEndedAt($workspace) !== $period['paid_access_ended_at']
                || $this->retrieval->closureReviewCutoff()->lt($period['paid_access_ended_at'])) {
                throw new DomainException('The workspace is outside the approved retrieval period.');
            }

            if ($workspace->public_id !== $confirmation) {
                throw new DomainException('Confirm deletion with the workspace ID.');
            }

            if (DB::table('workspace_retention_holds')->where('workspace_id', $workspace->id)->exists()) {
                throw new DomainException('The workspace has an active retention hold.');
            }

            $approval = WorkspaceClosureReview::query()->where('workspace_id', $workspace->id)
                ->where('paid_access_ended_at', $period['paid_access_ended_at'])
                ->where('outcome', WorkspaceClosureReviewOutcome::RecommendClosure)
                ->whereNotNull('deletion_approved_at')->first();

            if ($approval === null) {
                throw new DomainException('Support approval is required for this period.');
            }

            if (DB::table('formula_shares')->where('status', FormulaShareStatus::Pending)->where('expires_at', '>', now())
                ->where(fn (Builder $query) => $query->where('source_workspace_id', $workspace->id)
                    ->orWhere('recipient_workspace_id', $workspace->id))->exists()) {
                throw new DomainException('The workspace has pending formula shares.');
            }

            $this->records->delete($workspace);

            $purgedAt = now();
            $filesQueued = DB::table('workspace_file_deletions')->where('workspace_id', $workspace->id)->count();
            DB::table('workspace_purges')->insert([
                'workspace_id' => $workspace->id,
                'workspace_public_id' => $workspace->public_id,
                'paid_access_ended_at' => $approval->paid_access_ended_at,
                'approved_by_user_id' => $approval->deletion_approved_by_user_id,
                'approved_at' => $approval->deletion_approved_at,
                'purged_by_user_id' => $operator->id,
                'purged_at' => $purgedAt,
                'files_queued' => $filesQueued,
                'file_cleanup_completed_at' => $filesQueued === 0 ? $purgedAt : null,
            ]);
        }, attempts: 5);
    }
}
