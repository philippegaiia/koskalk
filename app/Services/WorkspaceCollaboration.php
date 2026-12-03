<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Whether anyone besides the owner can open the workspace's recipes and
 * production runs. Solo workspaces (most accounts) need no periodic edit-lease
 * checks: only the owner's own second window can compete, a check runs when a
 * window regains focus, and every save still verifies its revision.
 */
class WorkspaceCollaboration
{
    public const int RecipeCheckSeconds = 60;

    public const int ProductionCheckSeconds = 30;

    /** @var array<int, bool> */
    private array $memo = [];

    public function hasCollaborators(?int $workspaceId): bool
    {
        if ($workspaceId === null) {
            return false;
        }

        return $this->memo[$workspaceId] ??= DB::table('workspace_members')
            ->join('workspaces', 'workspaces.id', '=', 'workspace_members.workspace_id')
            ->where('workspace_members.workspace_id', $workspaceId)
            ->whereColumn('workspace_members.user_id', '!=', 'workspaces.owner_user_id')
            ->exists();
    }

    /** Seconds between background lease checks, or null for no timer. */
    public function checkSeconds(?int $workspaceId, int $teamSeconds): ?int
    {
        return $this->hasCollaborators($workspaceId) ? $teamSeconds : null;
    }
}
