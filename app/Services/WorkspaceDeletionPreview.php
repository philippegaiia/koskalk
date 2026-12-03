<?php

namespace App\Services;

use App\Enums\FormulaShareStatus;
use App\Enums\MediaAssetStatus;
use App\Enums\OwnerType;
use App\Enums\WorkspaceClosureReviewOutcome;
use App\Models\User;
use App\Models\WorkspaceClosureReview;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;

final class WorkspaceDeletionPreview
{
    private const array RECORD_TABLES = [
        'recipes', 'ingredients', 'packaging_items', 'product_collections',
        'production_runs', 'production_batches', 'production_documents',
        'stock_lots', 'stock_movements', 'suppliers', 'purchase_orders', 'goods_receipts',
        'media_assets', 'file_exports',
        'workspace_members', 'workspace_invitations',
    ];

    private const array DOSSIER_TABLES = ['dossier_evidence_items', 'dossier_evidence_files'];

    public function __construct(
        private readonly WorkspaceClosureReviewQueue $queue,
        private readonly WorkspaceRetrieval $retrieval,
    ) {}

    /**
     * @return array{
     *     workspace_name: string, retrieval_deadline: Carbon, review: ?WorkspaceClosureReviewOutcome,
     *     records: array<string, int>, open_exports: int, open_uploads: int, open_shares: int,
     *     legacy_recipes: int, legacy_ingredients: int, accepted_outgoing_copies: int
     * }
     */
    public function for(User $reviewer, int $workspaceId): array
    {
        Gate::forUser($reviewer)->authorize('review', WorkspaceClosureReview::class);
        $workspace = $this->queue->workspaces()->findOrFail($workspaceId);
        $deadline = $this->retrieval->deadline($workspace);
        abort_if($deadline === null, 404);

        $now = now();
        $workspaceRecords = fn (string $table): Builder => DB::table($table)->where('workspace_id', $workspace->id);
        $legacyRecords = fn (string $table): Builder => DB::table($table)
            ->whereNull('workspace_id')
            ->where('owner_type', OwnerType::Workspace)
            ->where('owner_id', $workspace->id);

        $tables = [...self::RECORD_TABLES, ...array_intersect(self::DOSSIER_TABLES, Schema::getTableListing(schemaQualified: false))];
        $counts = DB::query();
        foreach ($tables as $table) {
            $counts->selectSub($workspaceRecords($table)->selectRaw('count(*)'), $table);
        }

        $counts = (array) $counts
            ->selectSub($workspaceRecords('file_exports')->whereIn('status', ['pending', 'processing'])
                ->selectRaw('count(*)'), 'open_exports')
            ->selectSub($workspaceRecords('media_assets')->where('status', MediaAssetStatus::Processing)
                ->selectRaw('count(*)'), 'open_uploads')
            ->selectSub(DB::table('formula_shares')->where('status', FormulaShareStatus::Pending)->where('expires_at', '>', $now)
                ->where(fn (Builder $shares): Builder => $shares->where('source_workspace_id', $workspace->id)
                    ->orWhere('recipient_workspace_id', $workspace->id))
                ->selectRaw('count(*)'), 'open_shares')
            ->selectSub($legacyRecords('recipes')->selectRaw('count(*)'), 'legacy_recipes')
            ->selectSub($legacyRecords('ingredients')->selectRaw('count(*)'), 'legacy_ingredients')
            ->selectSub(DB::table('formula_shares')->where('source_workspace_id', $workspace->id)
                ->where('recipient_workspace_id', '!=', $workspace->id)
                ->where('status', FormulaShareStatus::Accepted)->whereNotNull('accepted_recipe_id')
                ->selectRaw('count(distinct accepted_recipe_id)'), 'accepted_outgoing_copies')
            ->first();

        return [
            'workspace_name' => $workspace->name,
            'retrieval_deadline' => $deadline,
            'review' => WorkspaceClosureReviewOutcome::tryFrom($workspace->review_outcome ?? ''),
            'records' => array_map('intval', array_intersect_key($counts, array_flip($tables))),
            'open_exports' => (int) $counts['open_exports'],
            'open_uploads' => (int) $counts['open_uploads'],
            'open_shares' => (int) $counts['open_shares'],
            'legacy_recipes' => (int) $counts['legacy_recipes'],
            'legacy_ingredients' => (int) $counts['legacy_ingredients'],
            'accepted_outgoing_copies' => (int) $counts['accepted_outgoing_copies'],
        ];
    }
}
