<?php

namespace App\Services;

use App\Models\UserEntitlement;
use App\Models\Workspace;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;

final class WorkspaceRetrieval
{
    private const int DAYS = 60;

    public const string PAID_ACCESS_ENDED_AT = 'paid_access_ended_at';

    public const string CHECKED_WORKSPACE = 'workspace-retrieval.checked-workspace';

    public const string MIDDLEWARE_WORKSPACE = 'workspace-retrieval.middleware-workspace';

    public function deadline(Workspace $workspace): ?Carbon
    {
        $paidAccessEndedAt = $this->paidAccessEndedAt($workspace);

        return $paidAccessEndedAt === null ? null : Carbon::parse($paidAccessEndedAt)->addDays(self::DAYS);
    }

    public function paidAccessEndedAt(Workspace $workspace, bool $fresh = false): ?string
    {
        $attributes = $workspace->getAttributes();

        return ! $fresh && array_key_exists(self::PAID_ACCESS_ENDED_AT, $attributes)
            ? $attributes[self::PAID_ACCESS_ENDED_AT]
            : Workspace::withoutGlobalScopes()->whereKey($workspace->id)
                ->selectSub($this->endDateSubquery(), self::PAID_ACCESS_ENDED_AT)
                ->value(self::PAID_ACCESS_ENDED_AT);
    }

    public function endDateSubquery(): Builder
    {
        $paidEntitlements = UserEntitlement::query()
            ->whereColumn('user_id', 'workspaces.owner_user_id')
            ->whereIn('source', ['paddle', 'creem']);

        $activePaidEntitlements = (clone $paidEntitlements)->active()->selectRaw('1');

        return $paidEntitlements
            ->selectRaw('MAX(ends_at)')
            ->where('ends_at', '<=', now())
            ->whereNotExists($activePaidEntitlements->toBase())
            ->toBase();
    }

    public function closureReviewCutoff(): Carbon
    {
        return now()->subDays(self::DAYS);
    }
}
