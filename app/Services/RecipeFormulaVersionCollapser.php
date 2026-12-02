<?php

namespace App\Services;

use App\Models\Recipe;
use App\Models\RecipeItem;
use App\Models\RecipePhase;
use App\Models\RecipeVersion;
use App\Models\Workspace;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class RecipeFormulaVersionCollapser
{
    private const REFERENCES = [
        'production_batches' => 'recipe_version_id',
        'production_runs' => 'recipe_version_id',
        'formula_shares' => 'source_version_id',
    ];

    /** @return array{recipe_id: int, kept_version_id: ?int, removed_version_ids: list<int>, dropped_costing_version_ids: list<int>, repointed: array<string, int>, skipped_reason: ?string} */
    public function collapse(int $recipeId, bool $apply): array
    {
        return DB::transaction(function () use ($recipeId, $apply): array {
            $workspaceId = Recipe::withoutGlobalScopes()->whereKey($recipeId)->value('workspace_id');
            if ($workspaceId !== null) {
                Workspace::withoutGlobalScopes()->lockForUpdate()->findOrFail($workspaceId);
            }

            $recipe = Recipe::withoutGlobalScopes()->lockForUpdate()->findOrFail($recipeId);
            if ($recipe->workspace_id !== $workspaceId) {
                throw new RuntimeException("Recipe {$recipeId} changed workspace during collapse.");
            }

            $versions = $recipe->versions()->withoutGlobalScopes()->orderByDesc('version_number')->lockForUpdate()->get();
            $current = $versions->where('is_current', true);
            $lastSaved = $versions->first(fn (RecipeVersion $version): bool => $version->saved_at !== null);
            $kept = $current->first() ?? $lastSaved ?? ($versions->count() === 1 ? $versions->first() : null);
            $result = [
                'recipe_id' => $recipeId,
                'kept_version_id' => $kept?->id,
                'removed_version_ids' => [],
                'dropped_costing_version_ids' => [],
                'repointed' => array_fill_keys(array_keys(self::REFERENCES), 0),
                'skipped_reason' => null,
            ];

            if ($current->count() > 1 || $kept === null) {
                return [...$result, 'skipped_reason' => $kept === null ? 'No current or saved formula' : 'Multiple current formulas'];
            }

            $costings = DB::table('recipe_version_costings')->whereIn('recipe_version_id', $versions->modelKeys())
                ->orderBy('id')->lockForUpdate()->get()->groupBy('recipe_version_id');
            if ($costings->contains(fn ($rows): bool => $rows->count() > 1)) {
                return [...$result, 'skipped_reason' => 'Multiple costing rows on one formula copy'];
            }

            $removed = $versions->except([$kept->id]);
            if ($removed->isNotEmpty()) {
                $versions->load([
                    'phases' => fn (Builder $query): Builder => $query->withoutGlobalScopes(),
                    'items' => fn (Builder $query): Builder => $query->withoutGlobalScopes(),
                ]);
                $fingerprint = $this->fingerprint($kept);
                if ($removed->contains(fn (RecipeVersion $version): bool => $this->fingerprint($version) != $fingerprint)) {
                    return [...$result, 'skipped_reason' => 'Formula fingerprints differ'];
                }
            }

            $removedIds = $removed->modelKeys();
            $moveCosting = ! $costings->has($kept->id) && $costings->isNotEmpty();
            if ($moveCosting && $costings->count() > 1) {
                return [...$result, 'skipped_reason' => 'Multiple costing candidates for a formula without costing'];
            }

            if ($removedIds !== [] && DB::table('production_runs')->whereIn('recipe_version_id', $removedIds)
                ->where(function (QueryBuilder $runs): void {
                    $runs->whereNull('formula_snapshot_completed_at')
                        ->orWhereNotExists(fn (QueryBuilder $lines): QueryBuilder => $lines->selectRaw('1')->from('production_formula_lines')
                            ->whereColumn('production_formula_lines.production_run_id', 'production_runs.id'));
                })->exists()) {
                return [...$result, 'skipped_reason' => 'A production run still needs its formula snapshot'];
            }

            $result['removed_version_ids'] = $removedIds;
            $result['dropped_costing_version_ids'] = $moveCosting
                ? []
                : array_values(array_intersect($removedIds, $costings->keys()->all()));
            if ($removedIds !== []) {
                foreach (self::REFERENCES as $table => $column) {
                    $references = DB::table($table)->whereIn($column, $removedIds);
                    $result['repointed'][$table] = $apply ? $references->update([$column => $kept->id]) : $references->count();
                }
            }

            if (! $apply) {
                return $result;
            }

            $savedAt = $lastSaved?->getRawOriginal('saved_at');
            if (! $kept->is_current || $kept->getRawOriginal('saved_at') !== $savedAt) {
                DB::table('recipe_versions')->where('id', $kept->id)->update([
                    'is_current' => true,
                    'saved_at' => $savedAt,
                ]);
            }

            if ($moveCosting) {
                DB::table('recipe_version_costings')->where('id', $costings->first()->sole()->id)
                    ->update(['recipe_version_id' => $kept->id]);
            }

            if ($removedIds !== []) {
                DB::table('media_asset_usages')->where('usable_type', $kept->getMorphClass())
                    ->whereIn('usable_id', $removedIds)->delete();
                DB::table('recipe_versions')->whereIn('id', $removedIds)->delete();
            }

            return $result;
        }, attempts: 5);
    }

    /** @return array<string, mixed> */
    private function fingerprint(RecipeVersion $version): array
    {
        $phases = $version->phases->sortBy([['sort_order', 'asc'], ['slug', 'asc']]);
        $phaseSlugs = $phases->pluck('slug', 'id');
        $items = $version->items->map(fn (RecipeItem $item): array => [
            'phase' => $phaseSlugs->get($item->recipe_phase_id),
            ...$item->only(['position', 'ingredient_id', 'percentage', 'weight', 'final_percentage', 'note']),
        ]);

        return [
            ...$version->only(['batch_size', 'batch_unit', 'batch_mass_grams', 'manufacturing_mode', 'water_settings', 'calculation_context']),
            'phases' => $phases->map(fn (RecipePhase $phase): array => $phase->only([
                'slug', 'name', 'phase_type', 'sort_order', 'is_system',
            ]))->values()->all(),
            'items' => $items->sortBy([['phase', 'asc'], ['position', 'asc'], ['ingredient_id', 'asc']])->values()->all(),
        ];
    }
}
