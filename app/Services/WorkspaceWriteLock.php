<?php

namespace App\Services;

use App\Models\Workspace;
use Closure;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Facades\DB;

#[Scoped]
class WorkspaceWriteLock
{
    /** @var array<int, Workspace> */
    private array $held = [];

    public function held(int $workspaceId): ?Workspace
    {
        return $this->held[$workspaceId] ?? null;
    }

    public function within(int $workspaceId, Closure $callback): mixed
    {
        if ($this->held($workspaceId) !== null) {
            return $callback();
        }

        $this->held[$workspaceId] = $this->acquire($workspaceId);

        try {
            return $callback();
        } finally {
            unset($this->held[$workspaceId]);
        }
    }

    /** Advance the MVCC row version so a stale PostgreSQL repeatable-read writer retries. */
    public function acquire(int $workspaceId): Workspace
    {
        $workspace = Workspace::withoutGlobalScopes()->lockForUpdate()->findOrFail($workspaceId);
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::table('workspaces')->where('id', $workspaceId)->update(['updated_at' => DB::raw('updated_at')]);
        }

        return $workspace;
    }
}
