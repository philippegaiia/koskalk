<?php

namespace App\Console\Commands;

use App\Services\WorkspaceFileDeletionQueue;
use Illuminate\Console\Command;

class ProcessWorkspaceFileDeletions extends Command
{
    protected $signature = 'workspaces:process-file-deletions';

    protected $description = 'Process pending files from committed workspace purges';

    public function handle(WorkspaceFileDeletionQueue $queue): int
    {
        ['deleted' => $deleted, 'retried' => $retried] = $queue->process();

        $this->info("Removed {$deleted} workspace file(s). Scheduled {$retried} for retry.");

        return $retried > 0 ? self::FAILURE : self::SUCCESS;
    }
}
