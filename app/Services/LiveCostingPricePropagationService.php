<?php

namespace App\Services;

use App\Models\RecipeVersionCosting;
use App\Models\RecipeVersionCostingItem;
use App\Models\RecipeVersionCostingPackagingItem;
use App\Models\Workspace;
use Closure;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

#[Scoped]
class LiveCostingPricePropagationService
{
    /** @var array<int, true>|null */
    private ?array $batchedCostings = null;

    public function __construct(private readonly WorkspaceWriteLock $workspaceLock) {}

    public function withBatchedRevisions(Closure $callback): void
    {
        if ($this->batchedCostings !== null) {
            $callback();

            return;
        }

        $this->batchedCostings = [];
        try {
            $callback();
            if ($this->batchedCostings !== []) {
                RecipeVersionCosting::query()->whereKey(array_keys($this->batchedCostings))->increment('edit_revision');
            }
        } finally {
            $this->batchedCostings = null;
        }
    }

    public function ingredientPriceChanged(Workspace $workspace, int $ingredientId, ?string $pricePerKg, ?int $exceptCostingId = null): void
    {
        $query = RecipeVersionCostingItem::query()
            ->where('ingredient_id', $ingredientId)
            ->whereHas('costing.recipeVersion', fn ($query) => $query->where('workspace_id', $workspace->id));

        if ($exceptCostingId !== null) {
            $query->where('recipe_version_costing_id', '!=', $exceptCostingId);
        }

        $this->propagate($workspace, $query, [
            'price_per_kg' => $pricePerKg === null ? null : round((float) $pricePerKg, 4),
            'updated_at' => now(),
        ]);
    }

    public function packagingPriceChanged(Workspace $workspace, int $packagingItemId, string $unitCost, ?int $exceptCostingId = null): void
    {
        $query = RecipeVersionCostingPackagingItem::query()
            ->where('packaging_item_id', $packagingItemId)
            ->whereHas('costing.recipeVersion', fn ($query) => $query->where('workspace_id', $workspace->id));

        if ($exceptCostingId !== null) {
            $query->where('recipe_version_costing_id', '!=', $exceptCostingId);
        }

        $this->propagate($workspace, $query, [
            'unit_cost' => round((float) $unitCost, 4),
            'updated_at' => now(),
        ]);
    }

    /** @param array<string, mixed> $attributes */
    private function propagate(Workspace $workspace, Builder $query, array $attributes): void
    {
        DB::transaction(function () use ($workspace, $query, $attributes): void {
            $this->workspaceLock->held($workspace->id) ?? Workspace::withoutGlobalScopes()->lockForUpdate()->findOrFail($workspace->id);
            $column = array_key_exists('price_per_kg', $attributes) ? 'price_per_kg' : 'unit_cost';
            $price = $attributes[$column];
            if ($price === null) {
                $query->whereNotNull($column);
            } else {
                $query->where(fn (Builder $prices) => $prices->where($column, '!=', $price)->orWhereNull($column));
            }
            $costingIds = (clone $query)->distinct()->pluck('recipe_version_costing_id');
            if ($costingIds->isNotEmpty()) {
                $query->update($attributes);
                if ($this->batchedCostings === null) {
                    RecipeVersionCosting::query()->whereKey($costingIds)->increment('edit_revision');
                } else {
                    foreach ($costingIds as $costingId) {
                        $this->batchedCostings[$costingId] = true;
                    }
                }
            }
        }, attempts: 5);
    }
}
