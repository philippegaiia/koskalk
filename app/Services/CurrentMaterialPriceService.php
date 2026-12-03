<?php

namespace App\Services;

use App\Enums\MaterialPriceSource;
use App\Models\CurrentMaterialPrice;
use App\Models\Ingredient;
use App\Models\PackagingItem;
use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CurrentMaterialPriceService
{
    public function __construct(
        private readonly MassConverter $massConverter,
        private readonly LiveCostingPricePropagationService $liveCostingPricePropagationService,
        private readonly WorkspaceWriteLock $workspaceLock,
    ) {}

    public function rememberIngredient(
        Workspace $workspace,
        Ingredient $ingredient,
        string $pricePerMassUnit,
        string $massUnit,
        string $currency,
        MaterialPriceSource $source,
        ?int $sourceId,
        User $actor,
        ?CarbonInterface $recordedAt = null,
        ?int $exceptCostingId = null,
    ): CurrentMaterialPrice {
        return DB::transaction(function () use ($workspace, $ingredient, $pricePerMassUnit, $massUnit, $currency, $source, $sourceId, $actor, $recordedAt, $exceptCostingId): CurrentMaterialPrice {
            $this->workspaceLock->held($workspace->id) ?? Workspace::withoutGlobalScopes()->lockForUpdate()->findOrFail($workspace->id);
            $this->assertWritable($actor, $workspace);
            $price = $this->validatedPrice($pricePerMassUnit);
            $gramsPerUnit = $this->massConverter->toGrams('1', $massUnit);
            $canonicalPrice = bcdiv($price, $gramsPerUnit, 12);

            $currentPrice = $this->remember(
                workspace: $workspace,
                ingredientId: $ingredient->id,
                packagingItemId: null,
                canonicalPrice: $canonicalPrice,
                currency: $currency,
                source: $source,
                sourceId: $sourceId,
                actor: $actor,
                recordedAt: $recordedAt,
            );

            $this->liveCostingPricePropagationService->ingredientPriceChanged(
                $workspace,
                $ingredient->id,
                bcmul($currentPrice->price_per_canonical_unit, '1000', 12),
                $exceptCostingId,
            );

            return $currentPrice;
        }, attempts: 5);
    }

    public function rememberPackaging(
        Workspace $workspace,
        PackagingItem $packagingItem,
        string $pricePerItem,
        string $currency,
        MaterialPriceSource $source,
        ?int $sourceId,
        User $actor,
        ?CarbonInterface $recordedAt = null,
        ?int $exceptCostingId = null,
    ): CurrentMaterialPrice {
        return DB::transaction(function () use ($workspace, $packagingItem, $pricePerItem, $currency, $source, $sourceId, $actor, $recordedAt, $exceptCostingId): CurrentMaterialPrice {
            $this->workspaceLock->held($workspace->id) ?? Workspace::withoutGlobalScopes()->lockForUpdate()->findOrFail($workspace->id);
            $this->assertWritable($actor, $workspace);
            if ($packagingItem->workspace_id !== $workspace->id) {
                throw ValidationException::withMessages([
                    'packaging_item' => 'The packaging item must belong to the active workspace.',
                ]);
            }

            $currentPrice = $this->remember(
                workspace: $workspace,
                ingredientId: null,
                packagingItemId: $packagingItem->id,
                canonicalPrice: $this->validatedPrice($pricePerItem),
                currency: $currency,
                source: $source,
                sourceId: $sourceId,
                actor: $actor,
                recordedAt: $recordedAt,
            );

            $this->liveCostingPricePropagationService->packagingPriceChanged(
                $workspace,
                $packagingItem->id,
                $currentPrice->price_per_canonical_unit,
                $exceptCostingId,
            );

            return $currentPrice;
        }, attempts: 5);
    }

    public function forgetIngredient(Workspace $workspace, Ingredient $ingredient, User $actor): void
    {
        DB::transaction(function () use ($workspace, $ingredient, $actor): void {
            Workspace::withoutGlobalScopes()->whereKey($workspace->id)->lockForUpdate()->firstOrFail();
            $this->assertWritable($actor, $workspace);

            $forgotPrice = DB::transaction(function () use ($workspace, $ingredient): bool {
                $currentPrice = CurrentMaterialPrice::query()
                    ->where('workspace_id', $workspace->id)
                    ->where('ingredient_id', $ingredient->id)
                    ->lockForUpdate()
                    ->first();

                return $currentPrice?->delete() ?? false;
            });

            if (! $forgotPrice) {
                return;
            }

            $this->liveCostingPricePropagationService->ingredientPriceChanged(
                $workspace,
                $ingredient->id,
                null,
            );
        }, attempts: 5);
    }

    public function restoreIngredientProjection(
        Workspace $workspace,
        Ingredient $ingredient,
        ?string $canonicalPrice,
        ?string $currency,
        ?MaterialPriceSource $source,
        ?int $sourceId,
        ?CarbonInterface $recordedAt,
        User $actor,
        ?int $createdByUserId = null,
    ): ?CurrentMaterialPrice {
        return DB::transaction(function () use ($workspace, $ingredient, $canonicalPrice, $currency, $source, $sourceId, $recordedAt, $actor, $createdByUserId): ?CurrentMaterialPrice {
            Workspace::withoutGlobalScopes()->whereKey($workspace->id)->lockForUpdate()->firstOrFail();
            $this->assertWritable($actor, $workspace);
            $currentPrice = $this->replaceProjection(
                workspace: $workspace,
                ingredientId: $ingredient->id,
                packagingItemId: null,
                canonicalPrice: $canonicalPrice,
                currency: $currency,
                source: $source,
                sourceId: $sourceId,
                recordedAt: $recordedAt,
                actor: $actor,
                createdByUserId: $createdByUserId,
            );

            $this->liveCostingPricePropagationService->ingredientPriceChanged(
                $workspace,
                $ingredient->id,
                $currentPrice === null
                    ? null
                    : bcmul($currentPrice->price_per_canonical_unit, '1000', 12),
            );

            return $currentPrice;
        }, attempts: 5);
    }

    public function restorePackagingProjection(
        Workspace $workspace,
        PackagingItem $packagingItem,
        ?string $canonicalPrice,
        ?string $currency,
        ?MaterialPriceSource $source,
        ?int $sourceId,
        ?CarbonInterface $recordedAt,
        User $actor,
        ?int $createdByUserId = null,
    ): ?CurrentMaterialPrice {
        return DB::transaction(function () use ($workspace, $packagingItem, $canonicalPrice, $currency, $source, $sourceId, $recordedAt, $actor, $createdByUserId): ?CurrentMaterialPrice {
            Workspace::withoutGlobalScopes()->whereKey($workspace->id)->lockForUpdate()->firstOrFail();
            $this->assertWritable($actor, $workspace);
            $currentPrice = $this->replaceProjection(
                workspace: $workspace,
                ingredientId: null,
                packagingItemId: $packagingItem->id,
                canonicalPrice: $canonicalPrice,
                currency: $currency,
                source: $source,
                sourceId: $sourceId,
                recordedAt: $recordedAt,
                actor: $actor,
                createdByUserId: $createdByUserId,
            );

            $this->liveCostingPricePropagationService->packagingPriceChanged(
                $workspace,
                $packagingItem->id,
                $currentPrice?->price_per_canonical_unit ?? '0',
            );

            return $currentPrice;
        }, attempts: 5);
    }

    private function remember(
        Workspace $workspace,
        ?int $ingredientId,
        ?int $packagingItemId,
        string $canonicalPrice,
        string $currency,
        MaterialPriceSource $source,
        ?int $sourceId,
        User $actor,
        ?CarbonInterface $recordedAt,
    ): CurrentMaterialPrice {
        $currency = strtoupper(trim($currency));

        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw ValidationException::withMessages([
                'currency' => 'The currency must be a three-letter code.',
            ]);
        }

        return DB::transaction(function () use (
            $workspace,
            $ingredientId,
            $packagingItemId,
            $canonicalPrice,
            $currency,
            $source,
            $sourceId,
            $actor,
            $recordedAt,
        ): CurrentMaterialPrice {
            $subject = $ingredientId === null
                ? ['packaging_item_id' => $packagingItemId]
                : ['ingredient_id' => $ingredientId];
            $recordedAt ??= now();

            $existing = CurrentMaterialPrice::query()
                ->where('workspace_id', $workspace->id)
                ->where($subject)
                ->lockForUpdate()
                ->first();

            if ($existing !== null && $existing->recorded_at->greaterThan($recordedAt)) {
                return $existing;
            }

            $attributes = [
                'ingredient_id' => $ingredientId,
                'packaging_item_id' => $packagingItemId,
                'price_per_canonical_unit' => $canonicalPrice,
                'currency' => $currency,
                'recorded_at' => $recordedAt,
                'source_type' => $source,
                'source_id' => $sourceId,
                'created_by_user_id' => $actor->id,
            ];
            if ($existing instanceof CurrentMaterialPrice) {
                $existing->fill($attributes)->save();

                return $existing;
            }

            return CurrentMaterialPrice::query()->updateOrCreate(['workspace_id' => $workspace->id, ...$subject], $attributes);
        });
    }

    private function replaceProjection(
        Workspace $workspace,
        ?int $ingredientId,
        ?int $packagingItemId,
        ?string $canonicalPrice,
        ?string $currency,
        ?MaterialPriceSource $source,
        ?int $sourceId,
        ?CarbonInterface $recordedAt,
        User $actor,
        ?int $createdByUserId,
    ): ?CurrentMaterialPrice {
        return DB::transaction(function () use (
            $workspace,
            $ingredientId,
            $packagingItemId,
            $canonicalPrice,
            $currency,
            $source,
            $sourceId,
            $recordedAt,
            $actor,
            $createdByUserId,
        ): ?CurrentMaterialPrice {
            $subject = $ingredientId === null
                ? ['packaging_item_id' => $packagingItemId]
                : ['ingredient_id' => $ingredientId];
            $existing = CurrentMaterialPrice::query()
                ->where('workspace_id', $workspace->id)
                ->where($subject)
                ->lockForUpdate()
                ->first();

            if ($canonicalPrice === null) {
                $existing?->delete();

                return null;
            }

            if ($currency === null || $source === null || $recordedAt === null) {
                throw ValidationException::withMessages([
                    'price' => 'A restored price requires currency, source, and recorded date.',
                ]);
            }

            $currency = strtoupper(trim($currency));

            if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
                throw ValidationException::withMessages([
                    'currency' => 'The currency must be a three-letter code.',
                ]);
            }

            return CurrentMaterialPrice::query()->updateOrCreate(
                ['workspace_id' => $workspace->id, ...$subject],
                [
                    'ingredient_id' => $ingredientId,
                    'packaging_item_id' => $packagingItemId,
                    'price_per_canonical_unit' => $this->validatedPrice($canonicalPrice),
                    'currency' => $currency,
                    'recorded_at' => $recordedAt,
                    'source_type' => $source,
                    'source_id' => $sourceId,
                    'created_by_user_id' => $createdByUserId ?? $actor->id,
                ],
            );
        });
    }

    private function assertWritable(User $actor, Workspace $workspace): void
    {
        if (! app(WorkspaceAuthorization::class)->canEdit($actor, $workspace->id)) {
            throw new AuthorizationException;
        }
    }

    private function validatedPrice(string $price): string
    {
        $price = trim($price);

        if (preg_match('/^\d+(?:\.\d+)?$/', $price) !== 1 || bccomp($price, '0', 12) < 0) {
            throw ValidationException::withMessages([
                'price' => 'The price must be a non-negative decimal value.',
            ]);
        }

        return bcadd($price, '0', 12);
    }
}
