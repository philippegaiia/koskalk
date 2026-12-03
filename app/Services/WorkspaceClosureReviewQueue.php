<?php

namespace App\Services;

use App\Enums\WorkspaceClosureReviewOutcome;
use App\Models\FileExport;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceClosureReview;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class WorkspaceClosureReviewQueue
{
    public function __construct(private readonly WorkspaceRetrieval $retrieval) {}

    /** @return Builder<Workspace> */
    public function workspaces(): Builder
    {
        $paidAccessEnd = $this->retrieval->endDateSubquery();

        return Workspace::withoutGlobalScopes()
            ->select([
                'workspaces.*',
                'closure_review.outcome as review_outcome',
                'closure_review.last_contacted_on',
                'closure_review.follow_up_on',
                'closure_review.notes as review_notes',
                'closure_review.deletion_approved_at',
                'retention_hold.reason as retention_hold_reason',
            ])
            ->selectSub($paidAccessEnd, WorkspaceRetrieval::PAID_ACCESS_ENDED_AT)
            ->leftJoin('workspace_closure_reviews as closure_review', function (JoinClause $join) use ($paidAccessEnd): void {
                $join->on('closure_review.workspace_id', '=', 'workspaces.id')
                    ->where('closure_review.paid_access_ended_at', '=', $paidAccessEnd);
            })
            ->leftJoin('workspace_retention_holds as retention_hold', 'retention_hold.workspace_id', '=', 'workspaces.id')
            ->where($paidAccessEnd, '<=', now())
            ->with('owner:id,email');
    }

    /**
     * @param  array{workspace_id: int, owner_user_id: int, paid_access_ended_at: string}  $period
     * @param  array{outcome: WorkspaceClosureReviewOutcome, last_contacted_on?: ?string, follow_up_on?: ?string, notes?: ?string}  $review
     */
    public function record(User $reviewer, array $period, array $review): void
    {
        Gate::forUser($reviewer)->authorize('review', WorkspaceClosureReview::class);
        $outcome = $review['outcome'];

        DB::transaction(function () use ($reviewer, $period, $review, $outcome): void {
            $workspace = $this->lockCurrentLapse($period, 'outcome');
            $paidAccessEndedAt = $period['paid_access_ended_at'];

            if ($outcome === WorkspaceClosureReviewOutcome::RecommendClosure && $this->retrieval->closureReviewCutoff()->lt($paidAccessEndedAt)) {
                throw ValidationException::withMessages(['outcome' => 'Wait until the 60-day retrieval period ends before recommending closure.']);
            }

            WorkspaceClosureReview::query()->updateOrCreate([
                'workspace_id' => $workspace->id,
                'paid_access_ended_at' => $paidAccessEndedAt,
            ], [
                'reviewed_by_user_id' => $reviewer->id,
                'outcome' => $outcome,
                'last_contacted_on' => $review['last_contacted_on'] ?? null,
                'follow_up_on' => $outcome === WorkspaceClosureReviewOutcome::FollowUp ? ($review['follow_up_on'] ?? null) : null,
                'notes' => $review['notes'] ?? null,
                'deletion_approved_at' => null,
                'deletion_approved_by_user_id' => null,
            ]);
        }, attempts: 5);
    }

    /** @param  array{workspace_id: int, owner_user_id: int, paid_access_ended_at: string}  $period */
    public function approveDeletion(User $reviewer, array $period, string $confirmation, bool $exportsResolved): void
    {
        Gate::forUser($reviewer)->authorize('review', WorkspaceClosureReview::class);

        DB::transaction(function () use ($reviewer, $period, $confirmation, $exportsResolved): void {
            $workspace = $this->lockCurrentLapse($period, 'confirmation');

            if ($workspace->name !== $confirmation) {
                throw ValidationException::withMessages(['confirmation' => 'Enter the workspace name exactly as shown.']);
            }

            $review = WorkspaceClosureReview::query()
                ->where('workspace_id', $workspace->id)
                ->where('paid_access_ended_at', $period['paid_access_ended_at'])
                ->first();

            if ($this->retrieval->closureReviewCutoff()->lt($period['paid_access_ended_at'])
                || $review?->outcome !== WorkspaceClosureReviewOutcome::RecommendClosure) {
                throw ValidationException::withMessages(['confirmation' => 'The 60-day retrieval period must end and support must recommend closure before approval.']);
            }

            if (DB::table('workspace_retention_holds')->where('workspace_id', $workspace->id)->exists()) {
                throw ValidationException::withMessages(['confirmation' => 'This workspace has an active retention hold.']);
            }

            if (! $exportsResolved) {
                throw ValidationException::withMessages(['exports_resolved' => 'Confirm that export requests handled by support are resolved.']);
            }

            if (FileExport::query()
                ->where('workspace_id', $workspace->id)
                ->whereIn('status', ['pending', 'processing'])
                ->exists()) {
                throw ValidationException::withMessages(['exports_resolved' => 'This workspace has open export jobs. Wait for them to finish or be cleared before approving deletion.']);
            }

            if ($review->deletion_approved_at === null) {
                $review->update([
                    'deletion_approved_at' => now(),
                    'deletion_approved_by_user_id' => $reviewer->id,
                ]);
            }
        }, attempts: 5);
    }

    public function editRetentionHold(User $reviewer, int $workspaceId, ?string $reason): void
    {
        Gate::forUser($reviewer)->authorize('review', WorkspaceClosureReview::class);
        if ($reason !== null && trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'Enter a reason for placing the retention hold.']);
        }

        DB::transaction(function () use ($reviewer, $workspaceId, $reason): void {
            Workspace::withoutGlobalScopes()->lockForUpdate()->findOrFail($workspaceId);

            if ($reason === null) {
                DB::table('workspace_retention_holds')->where('workspace_id', $workspaceId)->delete();

                return;
            }

            DB::table('workspace_retention_holds')->updateOrInsert(['workspace_id' => $workspaceId], [
                'held_by_user_id' => $reviewer->id,
                'reason' => trim($reason),
                'held_at' => now(),
            ]);

            WorkspaceClosureReview::query()
                ->where('workspace_id', $workspaceId)
                ->whereNotNull('deletion_approved_at')
                ->update(['deletion_approved_at' => null, 'deletion_approved_by_user_id' => null]);
        }, attempts: 5);
    }

    /** @param  array{workspace_id: int, owner_user_id: int, paid_access_ended_at: string}  $period */
    private function lockCurrentLapse(array $period, string $errorField): Workspace
    {
        User::query()->lockForUpdate()->findOrFail($period['owner_user_id']);
        $workspace = Workspace::withoutGlobalScopes()->lockForUpdate()->findOrFail($period['workspace_id']);

        if ($workspace->owner_user_id !== $period['owner_user_id']
            || $this->retrieval->paidAccessEndedAt($workspace) !== $period['paid_access_ended_at']) {
            throw ValidationException::withMessages([$errorField => 'This workspace’s paid access or ownership changed. Reopen the review and try again.']);
        }

        return $workspace;
    }
}
