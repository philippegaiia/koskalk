<?php

namespace App\Services;

use App\Models\Workspace;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Throwable;

final class WorkspaceFileDeletionQueue
{
    private const string TABLE = 'workspace_file_deletions';

    /**
     * Record exact objects already checked for ownership and other references by the purge.
     *
     * @param  list<array{disk: string, path: string}>  $files
     */
    public function record(Workspace $workspace, array $files): void
    {
        if (DB::transactionLevel() === 0 || ! $workspace->exists) {
            throw new LogicException('Record workspace file deletions inside the workspace purge transaction.');
        }

        $disks = [
            'local', 'public', 'r2_private', 'r2_public',
            config('media.asset_disk'), config('media.recipe_disk'), config('media.user_disk'),
            config('media.asset_pending_disk'), config('media-library.conversions_disk_name'), config('exports.disk'),
        ];

        foreach ($files as ['disk' => $disk, 'path' => $path]) {
            if ($disk === 'r2_backups' || ! in_array($disk, $disks, true)
                || strlen($disk) > 64 || ! array_key_exists($disk, config('filesystems.disks'))) {
                throw new InvalidArgumentException('Use a configured workspace file disk.');
            }

            if (str_contains($path, '\\') || preg_match('/[[:cntrl:]]/', $path)
                || array_intersect(['', '.', '..'], explode('/', $path)) !== []) {
                throw new InvalidArgumentException('Use an exact relative workspace file path.');
            }
        }

        $now = now();
        foreach (array_chunk($files, 200) as $chunk) {
            $rows = array_map(fn (array $file): array => [
                'workspace_id' => $workspace->id,
                'disk' => $file['disk'],
                'path' => $file['path'],
                'file_fingerprint' => hash('sha256', $file['disk']."\0".$file['path']),
                'available_at' => $now,
            ], $chunk);

            DB::table(self::TABLE)->insertOrIgnore($rows);
        }
    }

    /** @return array{deleted: int, retried: int} */
    public function process(): array
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Process workspace file deletions after the database transaction commits.');
        }

        $deleted = 0;
        $retried = 0;

        foreach ($this->due()->orderBy('available_at')->orderBy('id')->limit(25)->get() as $file) {
            $token = (string) Str::uuid();
            $claimed = $this->due()
                ->where('id', $file->id)
                ->where('available_at', $file->available_at)
                ->where('attempts', $file->attempts)
                ->update([
                    'lease_token' => $token,
                    'available_at' => now()->addMinutes(10),
                ]);

            if ($claimed === 0) {
                continue;
            }

            $lease = DB::table(self::TABLE)->where('id', $file->id)->where('lease_token', $token);
            $failure = null;

            try {
                $removed = Storage::disk($file->disk)->delete($file->path);
            } catch (Throwable $exception) {
                $removed = false;
                $failure = $exception::class;
            }

            if ($removed) {
                $deleted += $this->completeFileDeletion($lease, $file->workspace_id);

                continue;
            }

            $retried += $lease->update([
                'attempts' => $file->attempts + 1,
                'lease_token' => null,
                'available_at' => now()->addMinutes(min(60, 5 * (2 ** min($file->attempts, 4)))),
            ]);

            logger()->warning('Workspace file deletion will be retried.', [
                'file_deletion_id' => $file->id,
                'workspace_id' => $file->workspace_id,
                'attempt' => $file->attempts + 1,
                'failure' => $failure,
            ]);
        }

        return ['deleted' => $deleted, 'retried' => $retried];
    }

    private function completeFileDeletion(Builder $lease, int $workspaceId): int
    {
        return DB::transaction(function () use ($lease, $workspaceId): int {
            $audit = DB::table('workspace_purges')->where('workspace_id', $workspaceId);
            $purge = (clone $audit)->lockForUpdate()->first(['id']);
            $deleted = $lease->delete();

            if ($deleted && $purge !== null && ! DB::table(self::TABLE)->where('workspace_id', $workspaceId)->exists()) {
                $audit->whereNull('file_cleanup_completed_at')->update(['file_cleanup_completed_at' => now()]);
            }

            return $deleted;
        }, attempts: 5);
    }

    private function due(): Builder
    {
        return DB::table(self::TABLE)
            ->where('available_at', '<=', now())
            ->whereNotExists(fn (Builder $query): Builder => $query->from('workspaces')
                ->whereColumn('workspaces.id', 'workspace_file_deletions.workspace_id'));
    }
}
