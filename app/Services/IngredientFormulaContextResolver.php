<?php

namespace App\Services;

use App\Models\Ingredient;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;

class IngredientFormulaContextResolver
{
    /**
     * @param  array<string, mixed>  $payload
     * @param  array<int, string>  $relations
     * @param  SupportCollection<int, Ingredient>|null  $ingredients
     * @return array<int, array{
     *     phase_key: string,
     *     weight: float,
     *     ingredient: Ingredient|null,
     *     ingredient_name: string,
     *     is_user_owned: bool,
     *     prepared_material_name?: string
     * }>
     */
    public function resolve(array $payload, array $relations = [], ?SupportCollection $ingredients = null): array
    {
        $ingredients ??= $this->loadIngredients($payload, $relations);

        $phaseItems = is_array($payload['phase_items'] ?? null) ? $payload['phase_items'] : [];
        $contexts = [];

        foreach ($this->phaseItemRows($phaseItems) as $phaseKey => $rows) {
            foreach ($rows as $row) {
                if (! is_array($row)) {
                    continue;
                }

                $ingredientId = filled($row['ingredient_id'] ?? null)
                    ? (int) $row['ingredient_id']
                    : null;

                $ingredient = $ingredientId === null
                    ? null
                    : $ingredients->get($ingredientId);

                $expanded = $this->expandedContexts(
                    $phaseKey,
                    $this->rowWeight($row, $payload),
                    $ingredient,
                    $ingredient?->display_name ?? trim((string) ($row['name'] ?? '')),
                    $ingredients,
                );

                if ($expanded !== [] && $ingredient instanceof Ingredient && $ingredient->components->isNotEmpty()) {
                    $expanded = array_map(fn (array $context): array => [
                        ...$context,
                        'prepared_material_name' => $ingredient->display_name,
                    ], $expanded);
                }

                $contexts = [...$contexts, ...$expanded];
            }
        }

        return array_values(array_filter(
            $contexts,
            fn (array $context): bool => $context['weight'] > 0,
        ));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<int, array{
     *     phase_key: string,
     *     weight: float,
     *     ingredient: Ingredient|null,
     *     ingredient_name: string,
     *     is_user_owned: bool
     * }>
     */
    public function raw(array $payload): array
    {
        $phaseItems = is_array($payload['phase_items'] ?? null) ? $payload['phase_items'] : [];
        $contexts = [];

        foreach ($this->phaseItemRows($phaseItems) as $phaseKey => $rows) {
            foreach ($rows as $row) {
                if (! is_array($row)) {
                    continue;
                }

                $contexts[] = [
                    'phase_key' => $phaseKey,
                    'weight' => $this->rowWeight($row, $payload),
                    'ingredient' => null,
                    'ingredient_name' => trim((string) ($row['name'] ?? '')),
                    'is_user_owned' => false,
                ];
            }
        }

        return array_values(array_filter(
            $contexts,
            fn (array $context): bool => $context['weight'] > 0,
        ));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<int, string>  $relations
     * @param  SupportCollection<int, Ingredient>|null  $loadedIngredients
     * @return Collection<int, Ingredient>
     */
    public function loadIngredients(array $payload, array $relations, ?SupportCollection $loadedIngredients = null): Collection
    {
        $phaseItems = is_array($payload['phase_items'] ?? null) ? $payload['phase_items'] : [];
        $ingredientIds = [];

        foreach ($this->phaseItemRows($phaseItems) as $rows) {
            foreach ($rows as $row) {
                if (! is_array($row) || ! filled($row['ingredient_id'] ?? null)) {
                    continue;
                }

                $ingredientIds[] = (int) $row['ingredient_id'];
            }
        }

        $ingredients = new Collection;
        $visited = [];
        $pendingIds = array_values(array_unique(array_filter($ingredientIds, fn (int $id): bool => $id > 0)));

        while ($pendingIds !== []) {
            $idsToLoad = array_diff($pendingIds, array_keys($visited));

            if ($idsToLoad === []) {
                break;
            }

            $existing = $loadedIngredients?->only($idsToLoad)->all() ?? [];
            $missing = array_diff($idsToLoad, array_keys($existing));
            $level = new Collection($existing);
            if ($missing !== []) {
                $level = $level->merge(Ingredient::query()->whereKey(array_values($missing))->get());
            }

            $level->loadMissing('components');
            foreach ($level as $ingredient) {
                $ingredients->put($ingredient->id, $ingredient);
            }
            foreach ($idsToLoad as $id) {
                $visited[$id] = true;
            }

            $pendingIds = $level->flatMap(fn (Ingredient $ingredient) => $ingredient->components->pluck('component_ingredient_id'))
                ->filter(fn (mixed $id): bool => is_int($id) && $id > 0)
                ->unique()
                ->all();
        }

        return $ingredients->loadMissing($relations);
    }

    /**
     * @param  array<string, mixed>  $phaseItems
     * @return array<string, array<int, mixed>>
     */
    private function phaseItemRows(array $phaseItems): array
    {
        return collect($phaseItems)
            ->filter(fn (mixed $rows, mixed $phaseKey): bool => is_string($phaseKey) && is_array($rows))
            ->map(fn (array $rows): array => $rows)
            ->all();
    }

    /**
     * @param  SupportCollection<int, Ingredient>  $ingredients
     * @param  array<int, int>  $ancestry
     * @return array<int, array{
     *     phase_key: string,
     *     weight: float,
     *     ingredient: Ingredient|null,
     *     ingredient_name: string,
     *     is_user_owned: bool
     * }>
     */
    private function expandedContexts(
        string $phaseKey,
        float $weight,
        ?Ingredient $ingredient,
        string $fallbackName,
        SupportCollection $ingredients,
        array $ancestry = [],
    ): array {
        if ($weight <= 0) {
            return [];
        }

        if (! $ingredient instanceof Ingredient) {
            return [[
                'phase_key' => $phaseKey,
                'weight' => $weight,
                'ingredient' => null,
                'ingredient_name' => $fallbackName,
                'is_user_owned' => false,
            ]];
        }

        if (in_array($ingredient->id, $ancestry, true)) {
            return [[
                'phase_key' => $phaseKey,
                'weight' => $weight,
                'ingredient' => $ingredient,
                'ingredient_name' => $ingredient->display_name,
                'is_user_owned' => $ingredient->owner_type !== null,
            ]];
        }

        $validComponents = $ingredient->components
            ->filter(fn ($component): bool => $component->component_ingredient_id !== null && (float) $component->percentage_in_parent > 0)
            ->values();

        if ($validComponents->isEmpty()) {
            return [[
                'phase_key' => $phaseKey,
                'weight' => $weight,
                'ingredient' => $ingredient,
                'ingredient_name' => $ingredient->display_name,
                'is_user_owned' => $ingredient->owner_type !== null,
            ]];
        }

        $expandedContexts = [];
        $nextAncestry = [...$ancestry, $ingredient->id];

        foreach ($validComponents as $component) {
            $componentIngredient = $ingredients->get((int) $component->component_ingredient_id);
            $componentWeight = $weight * (((float) $component->percentage_in_parent) / 100);

            $expandedContexts = [
                ...$expandedContexts,
                ...$this->expandedContexts(
                    $phaseKey,
                    $componentWeight,
                    $componentIngredient,
                    $componentIngredient?->display_name ?? $ingredient->display_name,
                    $ingredients,
                    $nextAncestry,
                ),
            ];
        }

        return $expandedContexts;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $payload
     */
    private function rowWeight(array $row, array $payload): float
    {
        $explicitWeight = (float) ($row['weight'] ?? 0);

        if ($explicitWeight > 0) {
            return $explicitWeight;
        }

        $oilWeight = (float) ($payload['oil_weight'] ?? 0);
        $percentage = (float) ($row['percentage'] ?? 0);

        if ($oilWeight <= 0 || $percentage <= 0) {
            return 0;
        }

        return $oilWeight * ($percentage / 100);
    }
}
