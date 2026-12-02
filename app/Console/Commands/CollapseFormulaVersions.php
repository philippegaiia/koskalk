<?php

namespace App\Console\Commands;

use App\Models\Recipe;
use App\Services\RecipeFormulaVersionCollapser;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('recipes:collapse-formula-versions {--apply : Write the collapse to the configured database}')]
#[Description('Preview or collapse duplicate formula rows, preserving production and share snapshots')]
class CollapseFormulaVersions extends Command
{
    public function handle(RecipeFormulaVersionCollapser $collapser): int
    {
        $apply = (bool) $this->option('apply');
        $outcomes = [];
        $kept = $removed = $skipped = 0;
        $droppedCostingRecipes = [];
        $repointed = ['production_batches' => 0, 'production_runs' => 0, 'formula_shares' => 0];

        foreach (Recipe::withoutGlobalScopes()->select(['id', 'name'])->lazyById() as $recipe) {
            $outcome = $collapser->collapse($recipe->id, $apply);
            $outcomes[] = [
                $recipe->id,
                $recipe->name,
                $outcome['kept_version_id'] ?? '—',
                implode(', ', $outcome['removed_version_ids']) ?: '—',
                implode(', ', $outcome['dropped_costing_version_ids']) ?: '—',
                $outcome['skipped_reason'] ?? '—',
            ];

            if ($outcome['skipped_reason'] !== null) {
                $skipped++;

                continue;
            }

            $kept++;
            if ($outcome['dropped_costing_version_ids'] !== []) {
                $droppedCostingRecipes[] = "{$recipe->id} ({$recipe->name})";
            }
            $removed += count($outcome['removed_version_ids']);
            foreach ($outcome['repointed'] as $table => $count) {
                $repointed[$table] += $count;
            }
        }

        $this->table(['Recipe ID', 'Recipe', 'Keep', $apply ? 'Removed' : 'Remove', $apply ? 'Old costing dropped' : 'Old costing to drop', 'Skipped reason'], $outcomes);
        $this->info(sprintf('%s: %d kept, %d %s, %d skipped.', $apply ? 'Applied' : 'Preview', $kept, $removed, $apply ? 'removed' : 'removable', $skipped));
        $this->line(sprintf(
            'References: %d batches, %d runs, %d shares %s.',
            $repointed['production_batches'],
            $repointed['production_runs'],
            $repointed['formula_shares'],
            $apply ? 'repointed' : 'to repoint',
        ));
        if ($droppedCostingRecipes !== []) {
            $this->warn(sprintf(
                'Old saved-copy costing %s for %d %s, keeping the working copy costing: %s.',
                $apply ? 'dropped' : 'to drop',
                count($droppedCostingRecipes),
                count($droppedCostingRecipes) === 1 ? 'recipe' : 'recipes',
                implode(', ', $droppedCostingRecipes),
            ));
        }
        if (! $apply) {
            $this->comment('Preview only. Pass --apply to write the collapse.');
        }

        return $skipped === 0 ? self::SUCCESS : self::FAILURE;
    }
}
