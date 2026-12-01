<?php

namespace App\Services;

use App\Enums\MassUnit;
use App\Models\ProductSize;
use App\Models\Recipe;
use App\Models\RecipeVersion;
use App\Models\RecipeVersionCosting;
use App\Models\RecipeVersionPackagingItem;
use App\Models\RegulatoryRegime;
use App\Models\User;
use App\SoapSap;
use App\Support\NumberLocale;
use Filament\Forms\Components\RichEditor\RichContentAttribute;
use Filament\Forms\Components\RichEditor\RichContentRenderer;

class RecipeVersionViewDataBuilder
{
    private const string MaximumScaleGrams = '1000000';

    public function __construct(
        private readonly RecipeWorkbenchService $recipeWorkbenchService,
        private readonly RecipeVersionCostPreviewBuilder $costPreviewBuilder,
        private readonly RecipeCostingExportDataBuilder $costingExportDataBuilder,
        private readonly FormulaDocumentBuilder $formulaDocumentBuilder,
        private readonly RecipeCompositionExportDataBuilder $compositionExportDataBuilder,
        private readonly RecipeRichContentAttachmentProvider $recipeRichContentAttachmentProvider,
        private readonly ProductSizeResolver $productSizeResolver,
        private readonly RecipeVersionCostingSynchronizer $costingSynchronizer,
        private readonly RecipeWorkbenchVersionDataService $versionData,
    ) {}

    /**
     * @return array{
     *     recipe: Recipe,
     *     version: RecipeVersion,
     *     snapshot: array<string, mixed>,
     *     formulaDocument: array<string, mixed>,
     *     phaseSections: array<int, array<string, mixed>>,
     *     summaryCards: array<int, array<string, scalar|null>>,
     *     contextRows: array<int, array<string, scalar|null>>,
     *     lyeRows: array<int, array<string, scalar|null>>,
     *     recoverySnapshots: array<int, array<string, mixed>>,
     *     selectedOilWeight: float,
     *     maximumScaleQuantity: string
     * }
     */
    public function build(
        Recipe $recipe,
        RecipeVersion $version,
        mixed $requestedOilWeight = null,
        array $batchContext = [],
        bool $forSheetPage = false,
    ): array {
        abort_unless((int) $version->recipe_id === (int) $recipe->id, 404);
        $version->setRelation('recipe', $recipe);
        $version->loadMissing('packagingItems.packagingItem');
        $sizes = $this->productSizeResolver->forVersionAndCosting($version);
        $savedSnapshot = $this->versionData->snapshotFromVersion($version, includeProductSizeUsage: ! $forSheetPage, versionSizes: $sizes['draft']);
        $version->packagingItems->loadMissing('packagingItem.currentPrice');
        $snapshot = $savedSnapshot;

        $displayUnit = MassUnit::fromInput($snapshot['draft']['oilUnit'] ?? 'g');
        $scaleLimit = bcdiv(self::MaximumScaleGrams, $displayUnit->gramsPerUnit(), 9);
        $maximumScaleQuantity = rtrim(rtrim(bcadd($scaleLimit, '0', 2), '0'), '.');
        $selectedOilWeight = $this->requestedOilWeight(
            $requestedOilWeight,
            $snapshot['draft']['oilWeight'] ?? $version->batch_size,
            $displayUnit,
            (float) $scaleLimit,
            $maximumScaleQuantity,
        );

        if (abs($selectedOilWeight - (float) ($snapshot['draft']['oilWeight'] ?? 0)) > 0.0001) {
            $snapshot = $this->recipeWorkbenchService->snapshotFromPersistedWorkbenchDraft(
                $this->rescaledDraft($snapshot['draft'], $selectedOilWeight),
            );
        }

        $isCosmetic = $recipe->productFamily?->calculation_basis === 'total_formula';
        $normalizedBatchContext = $this->batchContext($batchContext, $selectedOilWeight);
        $costingSizes = $sizes['costing'];
        $defaultCostingSize = $costingSizes->first();
        $requestedSize = $batchContext['product_size'] ?? null;
        $costingSize = (is_string($requestedSize) ? $costingSizes->firstWhere('public_id', $requestedSize) : null)
            ?? $defaultCostingSize;

        $phaseSections = $this->phaseSections($snapshot['draft'], $isCosmetic);
        $costingData = $this->costingData($recipe, $version, $selectedOilWeight, $normalizedBatchContext, $costingSize, $defaultCostingSize, $savedSnapshot);
        $formulaDocument = $this->formulaDocumentBuilder->build($snapshot, [
            'name' => $recipe->name,
            'product_family' => $recipe->productFamily?->name,
            'product_type' => $recipe->productType?->localizedName(),
            'calculation_basis' => $recipe->productFamily?->calculation_basis,
            'state' => $version->saved_at === null ? 'current' : 'saved',
            'saved_at' => $version->saved_at?->format('Y-m-d H:i'),
            'description' => $recipe->description,
            'manufacturing_procedure' => $this->renderManufacturingInstructions($recipe, $version),
        ]);
        $formulaDocument['metadata'] = [
            'version_number' => (int) $version->version_number,
            'generated_at' => now()->format('Y-m-d H:i'),
        ];
        $compositionExportData = $forSheetPage ? null : $this->compositionExportDataBuilder->build($snapshot, $formulaDocument);
        $costingExportData = ! $forSheetPage && is_array($costingData['projection'])
            ? $this->costingExportDataBuilder->build($formulaDocument, $costingData['projection'])
            : null;

        return [
            'recipe' => $recipe,
            'version' => $version,
            'snapshot' => $snapshot,
            ...($forSheetPage ? ['savedSnapshot' => $savedSnapshot] : []),
            'formulaDocument' => $formulaDocument,
            'compositionExportData' => $compositionExportData,
            'phaseSections' => $phaseSections,
            'summaryCards' => $this->summaryCards($snapshot['draft'], $snapshot['calculation'], $isCosmetic),
            'contextRows' => $this->contextRows($snapshot['draft'], $snapshot['calculation'], $version, $isCosmetic),
            'lyeRows' => $isCosmetic ? [] : $this->lyeRows($snapshot['draft'], $snapshot['calculation']),
            'recoverySnapshots' => $this->recoverySnapshots($recipe, $version),
            'packagingPlanRows' => $this->packagingPlanRows($version),
            'costingSummary' => $costingData['summary'],
            'costingIngredientRows' => $costingData['ingredientRows'],
            'costingPackagingRows' => $costingData['packagingRows'],
            'costingCurrency' => $costingData['currency'],
            'hasCostingData' => $costingData['hasCostingData'],
            'hasUnpricedRows' => $costingData['hasUnpricedRows'],
            'costingProjection' => $costingData['projection'],
            'costingExportData' => $costingExportData,
            'costingSizes' => $costingSizes,
            'costingSize' => $costingSize,
            'productionUnits' => $costingData['productionUnits'] ?? null,
            'batchContext' => $normalizedBatchContext,
            'selectedOilWeight' => $selectedOilWeight,
            'maximumScaleQuantity' => $maximumScaleQuantity,
        ];
    }

    private function renderManufacturingInstructions(Recipe $recipe, RecipeVersion $version): string
    {
        if (blank($version->manufacturing_instructions)) {
            return '';
        }

        return RichContentRenderer::make($version->manufacturing_instructions)
            ->fileAttachmentProvider(
                $this->recipeRichContentAttachmentProvider->attribute(
                    RichContentAttribute::make($recipe, 'manufacturing_instructions'),
                )->content($version->manufacturing_instructions),
            )
            ->toHtml();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function packagingPlanRows(RecipeVersion $version): array
    {
        return $version->packagingItems
            ->map(fn (RecipeVersionPackagingItem $item): array => [
                'name' => $item->name,
                'components_per_unit' => (float) $item->components_per_unit,
                'notes' => $item->notes,
                'catalog_price' => $item->packagingItem?->unit_cost === null ? null : (float) $item->packagingItem->unit_cost,
                'currency' => $item->packagingItem?->currency,
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array{batch_number: string, manufacture_date: string, batch_basis: string, units_produced: string}
     */
    private function batchContext(array $context, float $selectedOilWeight): array
    {
        $batchBasis = $this->stringValue($context['batch_basis'] ?? $context['oil_weight'] ?? '');

        return [
            'batch_number' => $this->stringValue($context['batch_number'] ?? ''),
            'manufacture_date' => filled($this->stringValue($context['manufacture_date'] ?? ''))
                ? $this->stringValue($context['manufacture_date'])
                : now()->toDateString(),
            'batch_basis' => filled($batchBasis)
                ? $batchBasis
                : rtrim(rtrim(number_format($selectedOilWeight, 2, '.', ''), '0'), '.'),
            'units_produced' => $this->stringValue($context['units_produced'] ?? ''),
        ];
    }

    private function stringValue(mixed $value): string
    {
        return trim((string) $value);
    }

    /**
     * The saved draft at another oil quantity. The calculation prefers a
     * row's saved weight over its percentage, so every saved weight scales
     * with the oil quantity; otherwise lye, water and the liquid soap
     * neutralizer would stay at the saved batch size.
     *
     * @param  array<string, mixed>  $draft
     * @return array<string, mixed>
     */
    private function rescaledDraft(array $draft, float $selectedOilWeight): array
    {
        $savedOilWeight = $this->decimal($draft['oilWeight'] ?? 0);
        $selectedWeight = $this->decimal($selectedOilWeight);
        $draft['oilWeight'] = $selectedOilWeight;

        $draft['phaseItems'] = collect(is_array($draft['phaseItems'] ?? null) ? $draft['phaseItems'] : [])
            ->map(fn (mixed $rows): mixed => is_array($rows)
                ? collect($rows)
                    ->map(function (mixed $row) use ($savedOilWeight, $selectedWeight): mixed {
                        if (! is_array($row) || ! is_numeric($row['weight'] ?? null) || (float) $row['weight'] <= 0) {
                            return $row;
                        }

                        // Without a saved basis to scale from, the
                        // calculation falls back to the row percentage.
                        $row['weight'] = bccomp($savedOilWeight, '0', 18) > 0
                            ? bcdiv(bcmul($this->decimal($row['weight']), $selectedWeight, 18), $savedOilWeight, 18)
                            : 0;

                        return $row;
                    })
                    ->all()
                : $rows)
            ->all();

        return $draft;
    }

    private function decimal(mixed $value): string
    {
        $number = (float) $value;

        if (! is_finite($number)) {
            return '0';
        }

        return rtrim(rtrim(sprintf('%.18F', $number), '0'), '.') ?: '0';
    }

    private function requestedOilWeight(
        mixed $candidate,
        mixed $defaultWeight,
        MassUnit $displayUnit,
        float $scaleLimit,
        string $maximumScaleQuantity,
    ): float {
        if (! is_numeric($candidate)) {
            return round((float) $defaultWeight, 4);
        }

        $quantity = (float) $candidate;
        abort_if(
            $quantity > $scaleLimit,
            422,
            __('validation.max.numeric', [
                'attribute' => __('formula_documents.scale.title'),
                'max' => $maximumScaleQuantity.' '.$displayUnit->value,
            ]),
        );

        $normalized = round($quantity, 4);

        return $normalized > 0 ? $normalized : round((float) $defaultWeight, 4);
    }

    /**
     * @param  array<string, mixed>  $draft
     * @return array<int, array<string, mixed>>
     */
    private function phaseSections(array $draft, bool $isCosmetic): array
    {
        if ($isCosmetic) {
            return $this->cosmeticPhaseSections($draft);
        }

        return $this->soapPhaseSections($draft);
    }

    /**
     * @param  array<string, mixed>  $draft
     * @return array<int, array<string, mixed>>
     */
    private function soapPhaseSections(array $draft): array
    {
        $sectionLabels = [
            'saponified_oils' => 'Saponified oils',
            'additives' => 'Additives',
            'fragrance' => 'Fragrance and aromatics',
        ];

        return collect($sectionLabels)
            ->map(function (string $label, string $key) use ($draft): ?array {
                $rows = collect($draft['phaseItems'][$key] ?? [])
                    ->filter(fn (mixed $row): bool => is_array($row) && ((float) ($row['percentage'] ?? 0) > 0))
                    ->map(function (array $row) use ($draft): array {
                        $percentage = (float) ($row['percentage'] ?? 0);
                        $weight = round(((float) ($draft['oilWeight'] ?? 0)) * ($percentage / 100), 4);

                        return [
                            'name' => $row['name'] ?? 'Unnamed ingredient',
                            'is_user_owned' => (bool) ($row['is_user_owned'] ?? false),
                            'inci_name' => $row['inci_name'] ?? null,
                            'percentage' => $percentage,
                            'weight' => $weight,
                            'note' => $row['note'] ?? null,
                        ];
                    })
                    ->values();

                if ($rows->isEmpty()) {
                    return null;
                }

                return [
                    'key' => $key,
                    'label' => $label,
                    'rows' => $rows->all(),
                    'total_percentage' => round((float) $rows->sum('percentage'), 4),
                    'total_weight' => round((float) $rows->sum('weight'), 4),
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $draft
     * @return array<int, array<string, mixed>>
     */
    private function cosmeticPhaseSections(array $draft): array
    {
        $phaseDefinitions = collect(is_array($draft['phases'] ?? null) ? $draft['phases'] : [])
            ->filter(fn (mixed $phase): bool => is_array($phase))
            ->mapWithKeys(fn (array $phase): array => [
                (string) ($phase['key'] ?? '') => (string) ($phase['name'] ?? ''),
            ])
            ->filter(fn (string $name, string $key): bool => $key !== '');

        return collect($draft['phaseItems'] ?? [])
            ->filter(fn (mixed $rows, mixed $key): bool => is_string($key) && is_array($rows))
            ->map(function (array $rows, string $key) use ($draft, $phaseDefinitions): ?array {
                $phaseRows = collect($rows)
                    ->filter(fn (mixed $row): bool => is_array($row) && ((float) ($row['percentage'] ?? 0) > 0))
                    ->map(function (array $row) use ($draft): array {
                        $percentage = (float) ($row['percentage'] ?? 0);
                        $weight = round(((float) ($draft['oilWeight'] ?? 0)) * ($percentage / 100), 4);

                        return [
                            'name' => $row['name'] ?? 'Unnamed ingredient',
                            'is_user_owned' => (bool) ($row['is_user_owned'] ?? false),
                            'inci_name' => $row['inci_name'] ?? null,
                            'percentage' => $percentage,
                            'weight' => $weight,
                            'note' => $row['note'] ?? null,
                        ];
                    })
                    ->values();

                if ($phaseRows->isEmpty()) {
                    return null;
                }

                return [
                    'key' => $key,
                    'label' => $phaseDefinitions->get($key) ?: str($key)->replace('_', ' ')->title()->toString(),
                    'basis_label' => 'formula',
                    'rows' => $phaseRows->all(),
                    'total_percentage' => round((float) $phaseRows->sum('percentage'), 4),
                    'total_weight' => round((float) $phaseRows->sum('weight'), 4),
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $draft
     * @param  array<string, mixed>|null  $calculation
     * @return array<int, array<string, scalar|null>>
     */
    private function summaryCards(array $draft, ?array $calculation, bool $isCosmetic): array
    {
        if ($isCosmetic) {
            $oilWeight = round((float) ($draft['oilWeight'] ?? 0), 4);
            $formulaTotal = round((float) ($draft['formulaTotalPercentage'] ?? collect($draft['phaseItems'] ?? [])
                ->flatMap(fn (mixed $rows): array => is_array($rows) ? $rows : [])
                ->sum(fn (mixed $row): float => is_array($row) ? (float) ($row['percentage'] ?? 0) : 0)), 4);

            return [
                [
                    'label' => 'Total batch quantity',
                    'value' => round($oilWeight, 2),
                    'unit' => $draft['oilUnit'] ?? 'g',
                ],
                [
                    'label' => 'Formula total',
                    'value' => round($formulaTotal, 2),
                    'unit' => '%',
                ],
                [
                    'label' => 'Ingredients',
                    'value' => collect($draft['phaseItems'] ?? [])
                        ->flatMap(fn (mixed $rows): array => is_array($rows) ? $rows : [])
                        ->filter(fn (mixed $row): bool => is_array($row) && filled($row['ingredient_id'] ?? null))
                        ->count(),
                    'unit' => null,
                ],
                [
                    'label' => 'Phases',
                    'value' => collect($draft['phaseItems'] ?? [])->filter(fn (mixed $rows): bool => is_array($rows) && $rows !== [])->count(),
                    'unit' => null,
                ],
            ];
        }

        $oilWeight = round((float) ($draft['oilWeight'] ?? 0), 4);
        $additionWeight = collect([
            ...($draft['phaseItems']['additives'] ?? []),
            ...($draft['phaseItems']['fragrance'] ?? []),
        ])->sum(fn (mixed $row): float => round($oilWeight * (((float) ($row['percentage'] ?? 0)) / 100), 4));

        $selectedLye = $calculation['lye']['selected'] ?? [];
        $waterWeight = (float) ($calculation['lye']['water']['weight'] ?? 0);
        $lyeToWeigh = match ($draft['lyeType'] ?? 'naoh') {
            'koh' => (float) ($selectedLye['koh_to_weigh'] ?? 0),
            'dual' => (float) ($selectedLye['naoh_weight'] ?? 0) + (float) ($selectedLye['koh_to_weigh'] ?? 0),
            default => (float) ($selectedLye['naoh_weight'] ?? 0),
        };
        $wetWeight = $oilWeight + $additionWeight + $waterWeight + $lyeToWeigh;
        $nonWaterWeight = max(0, $wetWeight - $waterWeight);
        $curedWeight = $wetWeight > 0
            ? SoapSap::curedWeight($nonWaterWeight, SoapSap::curedWaterPercentage($draft['curedWaterPercentage'] ?? null))
            : 0.0;

        return [
            [
                'label' => 'Oil quantity',
                'value' => round($oilWeight, 2),
                'unit' => $draft['oilUnit'] ?? 'g',
            ],
            [
                'label' => 'Wet batch weight',
                'value' => round($wetWeight, 2),
                'unit' => $draft['oilUnit'] ?? 'g',
            ],
            [
                'label' => 'Weight after cure',
                'value' => round($curedWeight, 2),
                'unit' => $draft['oilUnit'] ?? 'g',
            ],
            [
                'label' => 'Produced glycerine',
                'value' => round((float) ($selectedLye['glycerine_weight'] ?? 0), 2),
                'unit' => $draft['oilUnit'] ?? 'g',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $draft
     * @param  array<string, mixed>|null  $calculation
     * @return array<int, array<string, scalar|null>>
     */
    private function contextRows(array $draft, ?array $calculation, RecipeVersion $version, bool $isCosmetic): array
    {
        $rows = [
            [
                'label' => 'Saved formula',
                'value' => $version->saved_at !== null ? 'Current formula' : 'Not saved yet',
            ],
            [
                'label' => 'Saved at',
                'value' => $version->saved_at?->format('Y-m-d H:i') ?? 'Not saved yet',
            ],
            [
                'label' => 'Exposure mode',
                'value' => $draft['exposureMode'] === 'leave_on' ? 'Leave-on' : 'Rinse-off',
            ],
            [
                'label' => 'Regime',
                'value' => ($draft['regulatoryRegime'] ?? RegulatoryRegime::NONE_CODE) === RegulatoryRegime::NONE_CODE
                    ? __('workbench.output.market_check.none_label')
                    : strtoupper((string) ($draft['regulatoryRegime'] ?? RegulatoryRegime::NONE_CODE)),
            ],
            [
                'label' => 'Manufacturing mode',
                'value' => ($draft['manufacturingMode'] ?? 'saponify_in_formula') === 'blend_only'
                    ? 'Blend only'
                    : 'Saponify in formula',
            ],
        ];

        if ($isCosmetic) {
            return [
                ...$rows,
                [
                    'label' => 'Entry mode',
                    'value' => ($draft['editMode'] ?? 'percentage') === 'weight' ? 'Weight' : 'Percentage',
                ],
            ];
        }

        return [
            ...$rows,
            [
                'label' => 'Superfat',
                'value' => round((float) ($calculation['lye']['superfat_percentage'] ?? $draft['superfat'] ?? 0), 2).'%',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $draft
     * @param  array<string, mixed>|null  $calculation
     * @return array<int, array<string, scalar|null>>
     */
    private function lyeRows(array $draft, ?array $calculation): array
    {
        if ($calculation === null) {
            return [];
        }

        $selectedLye = $calculation['lye']['selected'] ?? [];

        return [
            [
                'label' => 'Lye system',
                'value' => strtoupper((string) ($draft['lyeType'] ?? 'naoh')),
                'unit' => null,
            ],
            [
                'label' => 'NaOH to weigh',
                'value' => round((float) ($selectedLye['naoh_weight'] ?? 0), 2),
                'unit' => $draft['oilUnit'] ?? 'g',
            ],
            [
                'label' => 'KOH to weigh',
                'value' => round((float) ($selectedLye['koh_to_weigh'] ?? 0), 2),
                'unit' => $draft['oilUnit'] ?? 'g',
            ],
            [
                'label' => 'Water',
                'value' => round((float) ($calculation['lye']['water']['weight'] ?? 0), 2),
                'unit' => $draft['oilUnit'] ?? 'g',
            ],
            [
                'label' => 'Water setting',
                'value' => match ($draft['waterMode'] ?? 'percent_of_oils') {
                    'lye_ratio' => 'Lye ratio: '.round((float) ($draft['waterValue'] ?? 0), 2),
                    'lye_concentration' => 'Lye concentration: '.round((float) ($draft['waterValue'] ?? 0), 2).'%',
                    default => '% of oils: '.round((float) ($draft['waterValue'] ?? 0), 2).'%',
                },
                'unit' => null,
            ],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function recoverySnapshots(Recipe $recipe, RecipeVersion $currentVersion): array
    {
        return collect($this->recipeWorkbenchService->publishedVersionHistory($recipe))
            ->map(function (array $option) use ($currentVersion): array {
                return [
                    ...$option,
                    'is_current' => (int) $option['id'] === $currentVersion->id,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @param  array{draft: array<string, mixed>, calculation: array<string, mixed>|null, labeling: array<string, mixed>, restrictions: array<string, mixed>}  $savedSnapshot
     * @return array{
     *     summary: array<int, array{label: string, value: string}>,
     *     ingredientRows: array<int, array<string, mixed>>,
     *     packagingRows: array<int, array<string, mixed>>,
     *     currency: string,
     *     hasCostingData: bool,
     *     hasUnpricedRows: bool
     * }
     */
    private function costingData(
        Recipe $recipe,
        RecipeVersion $version,
        float $selectedOilWeight,
        array $batchContext,
        ?ProductSize $size,
        ?ProductSize $defaultSize,
        array $savedSnapshot,
    ): array {
        $user = $recipe->ownerUser();

        if (! $user instanceof User) {
            return [
                'summary' => [],
                'ingredientRows' => [],
                'packagingRows' => [],
                'currency' => 'EUR',
                'hasCostingData' => false,
                'hasUnpricedRows' => false,
                'projection' => null,
            ];
        }

        $existingCosting = RecipeVersionCosting::query()
            ->where('recipe_version_id', $version->id)
            ->first();

        if (! $existingCosting instanceof RecipeVersionCosting) {
            return [
                'summary' => [],
                'ingredientRows' => [],
                'packagingRows' => [],
                'currency' => $user->defaultCurrency(),
                'hasCostingData' => false,
                'hasUnpricedRows' => false,
                'projection' => null,
            ];
        }

        $yields = $this->costingSynchronizer->sizeYieldValues($existingCosting, $defaultSize);
        $defaultUnits = $defaultSize === null ? $existingCosting->units_produced : ($yields[$defaultSize->public_id] ?? null);
        $unitsProduced = $this->positiveInt($batchContext['units_produced'] ?? null)
            ?? ($size === null ? $defaultUnits : ($yields[$size->public_id] ?? null));
        $preview = $this->costPreviewBuilder->buildFromCosting(
            recipe: $recipe,
            version: $version,
            costing: $existingCosting,
            batchBasisValue: $this->positiveFloat($batchContext['batch_basis'] ?? null) ?? $selectedOilWeight,
            unitsProduced: $unitsProduced,
            includeDerivedRows: true,
            requireCompletePackagingTotal: true,
            batchBasisUnit: $version->batch_unit ?: 'g',
            productSizeId: $size?->id,
            includeUnsizedPackaging: $size?->id === $defaultSize?->id,
            savedSnapshot: $savedSnapshot,
        );
        $preview['product_size_label'] = $size?->label(auth()->user()?->number_locale);

        $ingredientRows = collect($preview['ingredient_rows'])
            ->map(fn (array $row): array => [
                ...$row,
                'phase' => $row['phase_name'],
                'name' => $row['ingredient_name'],
                'weight' => $row['quantity'],
                'line_cost' => $row['is_unpriced'] ? null : $row['line_cost'],
            ])
            ->values()
            ->all();

        $packagingRows = collect($preview['packaging_rows'])
            ->map(fn (array $row): array => [
                ...$row,
                'quantity' => $row['components_per_unit'],
                'line_cost' => $unitsProduced !== null && $unitsProduced > 0 ? $row['line_cost'] : null,
            ])
            ->values()
            ->all();

        $packagingTotal = $preview['packaging_total'];
        $summaryCost = $preview['total_cost'];

        return [
            'summary' => [
                ['label' => __('formula_documents.exports.ingredient_total'), 'value' => $this->money($preview['ingredient_total'], $preview['currency'])],
                ['label' => __('formula_documents.exports.packaging_total'), 'value' => $packagingTotal !== null ? $this->money($packagingTotal, $preview['currency']) : __('formula_documents.exports.units_required')],
                ['label' => __('formula_documents.exports.total_cost'), 'value' => $summaryCost !== null ? $this->money($summaryCost, $preview['currency']) : __('formula_documents.exports.packaging_total_incomplete')],
                ['label' => __('formula_documents.exports.cost_per_unit'), 'value' => $preview['cost_per_unit'] !== null ? $this->money($preview['cost_per_unit'], $preview['currency']) : __('formula_documents.exports.units_required')],
            ],
            'ingredientRows' => $ingredientRows,
            'packagingRows' => $packagingRows,
            'currency' => $preview['currency'],
            'hasCostingData' => $ingredientRows !== [] || $packagingRows !== [],
            'hasUnpricedRows' => $preview['has_unpriced_rows'],
            'projection' => $preview,
            'productionUnits' => $defaultUnits,
        ];
    }

    private function money(float $value, string $currency): string
    {
        return NumberLocale::formatAdaptiveDecimal($value, 0, 2, auth()->user()?->number_locale).' '.$currency;
    }

    private function positiveFloat(mixed $value): ?float
    {
        if (! is_numeric($value)) {
            return null;
        }

        $normalized = (float) $value;

        return $normalized > 0 ? $normalized : null;
    }

    private function positiveInt(mixed $value): ?int
    {
        if (! is_numeric($value)) {
            return null;
        }

        $normalized = (int) $value;

        return $normalized > 0 ? $normalized : null;
    }
}
