<?php

namespace App\Services;

use App\Enums\MassUnit;
use App\Enums\ProductionOutputType;
use App\Models\ProductSize;
use App\Models\RecipeItem;
use App\Models\RecipePhase;
use App\Models\RecipeVersion;
use App\Models\RecipeVersionPackagingItem;
use App\Models\RegulatoryRegime;
use App\SoapSap;
use Illuminate\Database\Eloquent\Collection;

class RecipeWorkbenchVersionPayloadMapper
{
    public function __construct(
        private readonly MassConverter $massConverter,
        private readonly ProductSizeResolver $productSizeResolver,
    ) {}

    /**
     * @param  array<int, array<string, mixed>>  $phaseBlueprints
     * @param  array<string, mixed>  $catalogReview
     * @param  array<int, array<string, mixed>>  $ingredientCatalogById
     * @param  Collection<int, ProductSize>|null  $versionSizes
     * @return array<string, mixed>
     */
    public function toWorkbenchPayload(
        RecipeVersion $version,
        array $phaseBlueprints,
        array $catalogReview,
        array $ingredientCatalogById = [],
        bool $includeProductSizeUsage = true,
        ?Collection $versionSizes = null,
    ): array {
        $productSizes = ($versionSizes ?? $this->productSizeResolver->forVersion($version))->keyBy('id');
        $productSizeUsage = $includeProductSizeUsage
            ? $this->productSizeResolver->usageForVersion($version, $productSizes->values())
            : [];
        $phaseRows = collect($phaseBlueprints)
            ->keyBy('key')
            ->map(fn (array $phase): array => [$phase['key'] => []])
            ->collapse()
            ->all();
        $phases = collect($phaseBlueprints)
            ->map(fn (array $phase): array => [
                'key' => $phase['key'],
                'name' => $phase['name'],
            ])
            ->keyBy('key')
            ->all();

        $version->phases
            ->sortBy('sort_order')
            ->each(function (RecipePhase $phase) use (&$phaseRows, &$phases, $ingredientCatalogById): void {
                $phaseRows[$phase->slug] = $phase->items
                    ->sortBy('position')
                    ->map(fn (RecipeItem $item): array => $this->mapItemToWorkbenchRow(
                        $item,
                        $ingredientCatalogById[$item->ingredient_id] ?? null,
                    ))
                    ->filter(fn (array $row): bool => $row['ingredient_id'] !== null)
                    ->values()
                    ->all();

                $phases[$phase->slug] = [
                    'key' => $phase->slug,
                    'name' => $phase->name,
                ];
            });

        /** @var array<string, mixed> $waterSettings */
        $waterSettings = $version->water_settings ?? [];
        /** @var array<string, mixed> $calculationContext */
        $calculationContext = $version->calculation_context ?? [];
        $lyeType = $calculationContext['lye_type'] ?? 'naoh';
        $waterMode = $waterSettings['mode'] ?? 'percent_of_oils';
        $displayUnit = $this->displayUnit($calculationContext['oil_unit'] ?? $version->batch_unit);
        $displayWeight = $version->batch_mass_grams === null
            ? (float) ($calculationContext['oil_weight'] ?? $version->batch_size)
            : (float) $this->massConverter->fromGrams($version->batch_mass_grams, $displayUnit);

        return [
            'recipe' => [
                'id' => $version->recipe_id,
                'current_version_id' => $version->id,
                'version_number' => $version->version_number,
                'is_current' => $version->is_current,
            ],
            'brandId' => $version->recipe?->brand_id,
            'productCollectionId' => $version->recipe?->product_collection_id,
            'productTypeId' => $version->recipe?->product_type_id,
            'formulaName' => $version->name,
            'oilUnit' => $displayUnit->value,
            'oilWeight' => $displayWeight,
            'manufacturingMode' => in_array($version->manufacturing_mode, ['saponify_in_formula', 'blend_only'], true)
                ? $version->manufacturing_mode
                : 'saponify_in_formula',
            'manufacturingInstructions' => $version->manufacturing_instructions,
            'exposureMode' => in_array($version->exposure_mode, ['rinse_off', 'leave_on'], true)
                ? $version->exposure_mode
                : 'rinse_off',
            'regulatoryRegime' => $this->storedRegulatoryRegimeCode($version),
            'editMode' => ($calculationContext['editing_mode'] ?? null) === 'weight' ? 'weight' : 'percentage',
            'lyeType' => in_array($lyeType, ['naoh', 'koh', 'dual'], true)
                ? $lyeType
                : 'naoh',
            'kohPurity' => (float) ($calculationContext['koh_purity_percentage'] ?? 90),
            'dualKohPercentage' => (float) ($calculationContext['dual_lye_koh_percentage'] ?? 40),
            'waterMode' => in_array($waterMode, ['percent_of_oils', 'lye_ratio', 'lye_concentration'], true)
                ? $waterMode
                : 'percent_of_oils',
            'waterValue' => (float) ($waterSettings['value'] ?? 38),
            'superfat' => (float) ($calculationContext['superfat'] ?? 5),
            'curedWaterPercentage' => SoapSap::curedWaterPercentage($calculationContext['cured_water_percentage'] ?? null),
            ...(is_array($calculationContext['liquid_process'] ?? null) ? [
                'liquidProcess' => [
                    'firstDilutionPercentage' => (float) ($calculationContext['liquid_process']['first_dilution_percentage'] ?? LiquidSoapProcessCalculator::DEFAULT_FIRST_DILUTION_PERCENTAGE),
                    'finalDilutionPercentage' => (float) ($calculationContext['liquid_process']['final_dilution_percentage'] ?? 0),
                    'neutralizerSolutionPercentage' => (float) ($calculationContext['liquid_process']['neutralizer_solution_percentage'] ?? 100),
                ],
            ] : []),
            'ifraCategorySelectionMode' => $version->ifra_category_selection_mode?->value ?? 'automatic',
            'ifraAmendmentId' => $version->ifra_amendment_id,
            'selectedIfraProductCategoryId' => $version->ifra_product_category_id,
            'finalIngredientList' => $version->final_ingredient_list,
            'finalIngredientListBasisHash' => $version->final_ingredient_list_basis_hash,
            'finalPlainIngredientList' => $version->final_plain_ingredient_list,
            'finalPlainIngredientListBasisHash' => $version->final_plain_ingredient_list_basis_hash,
            'phases' => array_values($phases),
            'phaseItems' => $phaseRows,
            'productSizes' => $productSizes
                ->map(fn (ProductSize $size): array => [
                    'key' => $size->public_id,
                    'name' => $size->name,
                    'declared_content_value' => $size->declared_content_value === null ? null : (float) $size->declared_content_value,
                    'declared_content_unit' => $size->declared_content_unit?->value,
                    'usage' => $productSizeUsage[$size->id] ?? null,
                ])
                ->values()
                ->all(),
            'packagingItems' => $version->packagingItems
                ->sortBy('position')
                ->map(fn (RecipeVersionPackagingItem $item): array => [
                    'id' => 'saved-packaging-'.$item->id,
                    'product_size_key' => $productSizes->get($item->product_size_id)?->public_id,
                    'packaging_item_id' => $item->packaging_item_id,
                    'name' => $item->name,
                    'material_code' => $item->packagingItem?->material_code,
                    'components_per_unit' => (float) $item->components_per_unit,
                    'notes' => $item->notes,
                ])
                ->values()
                ->all(),
            'productionOutputType' => ($version->recipe?->production_output_type ?? ProductionOutputType::FinishedProduct)->value,
            'outputIngredientId' => $version->recipe?->output_ingredient_id,
            'readyDelayDays' => $version->recipe?->ready_delay_days,
            'productReference' => $version->recipe?->product_reference,
            'nominalContentValue' => $version->recipe?->nominal_content_value === null
                ? null
                : (float) $version->recipe->nominal_content_value,
            'nominalContentUnit' => $version->recipe?->nominal_content_unit?->value,
            'catalogReview' => $catalogReview,
        ];
    }

    /**
     * The saved market code, kept even when its regime was retired or deleted
     * so the label checks report the market as unavailable instead of
     * silently showing the formula as unchecked.
     */
    private function storedRegulatoryRegimeCode(RecipeVersion $version): string
    {
        $code = strtolower(trim((string) ($version->regulatoryRegime?->code ?? $version->regulatory_regime)));

        return $code !== '' ? $code : RegulatoryRegime::NONE_CODE;
    }

    private function displayUnit(mixed $value): MassUnit
    {
        try {
            return MassUnit::fromInput($value);
        } catch (\InvalidArgumentException) {
            return MassUnit::Gram;
        }
    }

    /**
     * A liquid soap addition also carries its saved share of the finished
     * batch as final_percentage.
     *
     * @return array<string, mixed>
     */
    private function mapItemToWorkbenchRow(RecipeItem $item, ?array $catalogIngredient = null): array
    {
        $ingredient = $catalogIngredient === null ? $item->ingredient : null;
        $sapProfile = $ingredient?->sapProfile;

        return [
            'id' => 'saved-'.$item->id,
            'ingredient_id' => $item->ingredient_id,
            'name' => $catalogIngredient['name'] ?? $ingredient?->display_name,
            'is_user_owned' => $catalogIngredient['is_user_owned'] ?? $ingredient?->owner_type !== null,
            'inci_name' => $catalogIngredient['inci_name'] ?? $ingredient?->inci_name,
            'category' => $catalogIngredient['category'] ?? $ingredient?->category?->value,
            'soap_inci_naoh_name' => $catalogIngredient['soap_inci_naoh_name'] ?? $ingredient?->soap_inci_naoh_name,
            'soap_inci_koh_name' => $catalogIngredient['soap_inci_koh_name'] ?? $ingredient?->soap_inci_koh_name,
            'koh_sap_value' => $catalogIngredient['koh_sap_value']
                ?? ($sapProfile?->koh_sap_value === null ? null : (float) $sapProfile->koh_sap_value),
            'naoh_sap_value' => $catalogIngredient['naoh_sap_value'] ?? $sapProfile?->naoh_sap_value,
            'fatty_acid_profile' => $catalogIngredient['fatty_acid_profile']
                ?? $ingredient?->normalizedFattyAcidProfile()
                ?? [],
            'percentage' => (float) $item->percentage,
            'weight' => (float) $item->weight,
            ...($item->final_percentage === null ? [] : ['final_percentage' => (float) $item->final_percentage]),
            'note' => $item->note,
        ];
    }
}
