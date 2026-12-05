<?php

use App\Enums\IngredientCategory;
use App\Enums\IngredientSubcategory;
use App\Livewire\Dashboard\RecipeWorkbench;
use App\Models\Allergen;
use App\Models\FattyAcid;
use App\Models\Ingredient;
use App\Models\IngredientAllergenEntry;
use App\Models\IngredientComponent;
use App\Models\IngredientFattyAcid;
use App\Models\IngredientMarketLabel;
use App\Models\IngredientSapProfile;
use App\Models\ProductFamily;
use App\Models\RegulatoryRegime;
use App\Models\RegulatoryRegimeAllergen;
use App\Services\RecipeWorkbenchService;
use App\Services\SoapCuredOutputBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

uses(RefreshDatabase::class);

it('formats stored uppercase botanical names throughout soap labeling previews', function (): void {
    ProductFamily::factory()->create(['slug' => 'soap', 'name' => 'Soap']);
    $stored = 'HELIANTHUS ANNUUS (SUNFLOWER) SEED OIL';
    $display = 'Helianthus annuus (Sunflower) seed oil';
    $oil = makeSoapOilIngredient([
        'display_name' => 'Sunflower Oil',
        'inci_name' => $stored,
        'soap_inci_naoh_name' => null,
        'soap_inci_koh_name' => null,
    ]);
    $payload = soapDraftPayloadWithFragrance($oil, $oil);
    $payload['phase_items']['fragrance'] = [];
    $component = app(RecipeWorkbench::class);
    $component->mount();
    $result = $component->previewCalculation($payload, app(RecipeWorkbenchService::class));

    expect($result['ok'])->toBeTrue();
    foreach ($result['labeling']['list_variants'] as $variant) {
        $row = collect($variant['ingredient_rows'])->firstWhere('label', $stored);
        expect($row['display_label'])->toBe($display)
            ->and($variant['display_final_label_text'])->toContain($display)
            ->not->toContain('(SUNFLOWER)');
    }
    expect($oil->fresh()->inci_name)->toBe($stored);
});

it('keeps the soap preview available when an ingredient has no inci name', function () {
    ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);

    $oliveOil = makeSoapOilIngredient();
    $oleicAcid = FattyAcid::factory()->create([
        'key' => 'oleic',
        'name' => 'Oleic',
        'saturation_class' => 'monounsaturated',
        'default_group_key' => 'mu',
    ]);
    IngredientFattyAcid::factory()->create([
        'ingredient_id' => $oliveOil->id,
        'fatty_acid_id' => $oleicAcid->id,
        'percentage' => 71,
    ]);
    $bacuriButter = Ingredient::factory()->create([
        'category' => IngredientCategory::Lipids,
        'display_name' => 'Bacuri Butter',
        'inci_name' => null,
        'is_active' => true,
    ]);
    $unusedFragrance = Ingredient::factory()->create([
        'category' => IngredientCategory::AromaticMaterials,
        'display_name' => 'Unscented Base',
        'inci_name' => 'PARFUM',
        'is_active' => true,
    ]);

    $payload = soapDraftPayloadWithFragrance($oliveOil, $unusedFragrance);
    $payload['phase_items']['fragrance'] = [];
    $payload['phase_items']['additives'] = [[
        'ingredient_id' => $bacuriButter->id,
        'percentage' => 2,
        'weight' => 20,
        'note' => null,
    ]];

    $component = app(RecipeWorkbench::class);
    $component->mount();

    $result = $component->previewCalculation(
        $payload,
        app(RecipeWorkbenchService::class),
    );

    expect($result['ok'])->toBeTrue()
        ->and($result['calculation'])->not->toBeNull()
        ->and($result['calculation']['properties']['fatty_acid_groups']['mu'])->toBe(71.0)
        ->and($result['labeling']['final_labels'])->toContain('BACURI BUTTER')
        ->and(collect($result['labeling']['warnings'])->contains(
            fn (string $warning): bool => str_contains($warning, 'Bacuri Butter'),
        ))->toBeFalse();
});

it('returns a generated ingredient list and declaration details in the live preview', function () {
    ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);

    $oliveOil = makeSoapOilIngredient();
    $lavenderOil = Ingredient::factory()->create([
        'category' => IngredientCategory::AromaticMaterials,
        'display_name' => 'Lavender Essential Oil',
        'inci_name' => 'LAVANDULA ANGUSTIFOLIA OIL',
        'is_active' => true,
    ]);

    $linalool = Allergen::factory()->create([
        'inci_name' => 'LINALOOL',
    ]);
    $limonene = Allergen::factory()->create([
        'inci_name' => 'LIMONENE',
    ]);

    IngredientAllergenEntry::factory()->create([
        'ingredient_id' => $lavenderOil->id,
        'allergen_id' => $linalool->id,
        'concentration_percent' => 50,
        'source_notes' => null,
    ]);
    IngredientAllergenEntry::factory()->create([
        'ingredient_id' => $lavenderOil->id,
        'allergen_id' => $limonene->id,
        'concentration_percent' => 0.5,
        'source_notes' => null,
    ]);

    seedEuRegimeCoveringAllergens();
    $component = app(RecipeWorkbench::class);
    $component->mount();

    $result = $component->previewCalculation(
        soapDraftPayloadWithFragrance($oliveOil, $lavenderOil),
        app(RecipeWorkbenchService::class),
    );

    $declarationRows = collect($result['labeling']['declaration_rows'])->keyBy('label');
    $listVariants = collect($result['labeling']['list_variants'])->keyBy('key');
    $incorporatedVariant = $listVariants['incorporated_ingredients'];
    $incorporatedRows = collect($incorporatedVariant['ingredient_rows'])->keyBy('label');
    $curedRows = collect($listVariants['saponified_with_superfat']['ingredient_rows'])->keyBy('label');

    expect($incorporatedVariant['display_final_label_text'])->toContain('Sodium hydroxide', 'Linalool');
    expect($declarationRows['LINALOOL']['display_label'])->toBe('Linalool');
    expect($incorporatedRows['SODIUM HYDROXIDE']['display_label'])->toBe('Sodium hydroxide');
    expect($incorporatedRows['OLEA EUROPAEA FRUIT OIL']['display_label'])->toBe('Olea europaea fruit oil');
    expect($curedRows['SODIUM OLIVATE']['display_label'])->toBe('Sodium olivate');

    expect($result['ok'])->toBeTrue()
        ->and($result['labeling']['default_variant_key'])->toBe('saponified_with_superfat')
        ->and($result['labeling']['final_labels'])->toContain(
            'SODIUM OLIVATE',
            'OLEA EUROPAEA FRUIT OIL',
            'AQUA',
            'GLYCERIN',
            'LAVANDULA ANGUSTIFOLIA OIL',
            'LINALOOL',
        )
        ->and($result['labeling']['final_labels'])->not->toContain('LIMONENE')
        ->and($declarationRows['LINALOOL']['included_in_inci'])->toBeTrue()
        ->and($declarationRows['LINALOOL']['status_label'])->toBe('Added to INCI')
        ->and($declarationRows['LIMONENE']['included_in_inci'])->toBeFalse()
        ->and($declarationRows['LIMONENE']['status_label'])->toBe('Below threshold')
        ->and($incorporatedVariant['final_labels'])->toContain(
            'OLEA EUROPAEA FRUIT OIL',
            'AQUA',
            'SODIUM HYDROXIDE',
            'LAVANDULA ANGUSTIFOLIA OIL',
            'LINALOOL',
        )
        ->and($incorporatedVariant['final_labels'])->not->toContain('SODIUM OLIVATE', 'GLYCERIN')
        ->and($result['labeling']['plain_language_list']['final_label_text'])->toStartWith('Saponified Oils of')
        ->and($listVariants['saponified_with_superfat']['plain_label_text'])
        ->toBe($result['labeling']['plain_language_list']['final_label_text'])
        ->and($incorporatedVariant['plain_label_text'])
        ->toContain('Sodium Hydroxide')
        ->not->toContain('Saponified Oils of');
});

it('calculates declaration percentages on the cured soap basis', function () {
    ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);

    $oliveOil = makeSoapOilIngredient([
        'display_name' => 'Olive Oil',
        'inci_name' => 'OLEA EUROPAEA FRUIT OIL',
    ]);
    $lavenderOil = Ingredient::factory()->create([
        'category' => IngredientCategory::AromaticMaterials,
        'display_name' => 'Lavender Super Oil',
        'inci_name' => 'LAVANDULA HYBRIDA OIL',
        'is_active' => true,
    ]);
    $linalool = Allergen::factory()->create([
        'inci_name' => 'LINALOOL',
    ]);

    IngredientAllergenEntry::factory()->create([
        'ingredient_id' => $lavenderOil->id,
        'allergen_id' => $linalool->id,
        'concentration_percent' => 10,
        'source_notes' => null,
    ]);

    $payload = soapDraftPayloadWithFragrance($oliveOil, $lavenderOil);
    $payload['oil_weight'] = 770;
    $payload['phase_items']['saponified_oils'][0]['weight'] = 770;
    $payload['phase_items']['saponified_oils'][0]['percentage'] = 100;
    $payload['phase_items']['fragrance'][0]['weight'] = 15.4;
    $payload['phase_items']['fragrance'][0]['percentage'] = 2;

    $component = app(RecipeWorkbench::class);
    $component->mount();

    $result = $component->previewCalculation(
        $payload,
        app(RecipeWorkbenchService::class),
    );

    $declaration = collect($result['labeling']['declaration_rows'])
        ->firstWhere('label', 'LINALOOL');
    $expectedCuredPercentage = (15.4 * 0.1 / $result['labeling']['basis']['cured_weight']) * 100;

    expect($result['ok'])->toBeTrue()
        ->and($result['labeling']['basis']['cured_weight'])->toBeGreaterThan(900)
        ->and($declaration['percent_of_cured_basis'])
        ->toBeGreaterThan($expectedCuredPercentage - 0.00001)
        ->toBeLessThan($expectedCuredPercentage + 0.00001);
});

it('uses each oil SAP value when assigning theoretical soap salt mass', function () {
    ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);

    $almondOil = makeSoapOilIngredient([
        'display_name' => 'Almond Oil',
        'inci_name' => 'PRUNUS AMYGDALUS DULCIS (SWEET ALMOND) OIL',
        'soap_inci_naoh_name' => 'SODIUM ALMONDATE',
        'soap_inci_koh_name' => 'POTASSIUM ALMONDATE',
    ]);
    $coconutOil = makeSoapOilIngredient([
        'display_name' => 'Coconut Oil',
        'inci_name' => 'COCOS NUCIFERA (COCONUT) OIL',
        'soap_inci_naoh_name' => 'SODIUM COCOATE',
        'soap_inci_koh_name' => 'POTASSIUM COCOATE',
    ], 0.257);
    $fragrance = Ingredient::factory()->create([
        'category' => IngredientCategory::AromaticMaterials,
        'display_name' => 'Unscented Base',
        'inci_name' => 'PARFUM',
        'is_active' => true,
    ]);

    $payload = soapDraftPayloadWithFragrance($almondOil, $fragrance);
    $payload['oil_weight'] = 770;
    $payload['superfat'] = 7;
    $payload['phase_items']['saponified_oils'] = [
        [
            'ingredient_id' => $almondOil->id,
            'percentage' => 75,
            'weight' => 577.5,
            'note' => null,
        ],
        [
            'ingredient_id' => $coconutOil->id,
            'percentage' => 25,
            'weight' => 192.5,
            'note' => null,
        ],
    ];
    $payload['phase_items']['fragrance'] = [];

    $component = app(RecipeWorkbench::class);
    $component->mount();

    $result = $component->previewCalculation(
        $payload,
        app(RecipeWorkbenchService::class),
    );

    $ingredientRows = collect($result['labeling']['ingredient_rows'])->keyBy('label');

    expect($result['ok'])->toBeTrue()
        ->and($ingredientRows['SODIUM ALMONDATE']['weight'])->toBe(553.8132)
        ->and($ingredientRows['SODIUM COCOATE']['weight'])->toBe(186.6521)
        ->and($ingredientRows['GLYCERIN']['weight'])->toBe(80.4311);
});

it('keeps cured composition balanced across mass units for shea soap with an oil additive', function (string $unit, float $oilWeight, float $lyeReduction, float $estimatedFreeFatPercentage): void {
    ProductFamily::factory()->create(['slug' => 'soap', 'name' => 'Soap']);
    $shea = makeSoapOilIngredient([
        'display_name' => 'Shea Butter',
        'inci_name' => 'BUTYROSPERMUM PARKII BUTTER',
    ], 0.179);
    $coconut = makeSoapOilIngredient([
        'display_name' => 'Coconut Oil',
        'inci_name' => 'COCOS NUCIFERA OIL',
        'soap_inci_naoh_name' => 'SODIUM COCOATE',
    ], 0.257);
    $sunflower = makeSoapOilIngredient([
        'display_name' => 'Sunflower Oil',
        'inci_name' => 'HELIANTHUS ANNUUS SEED OIL',
    ], 0.189);
    $payload = soapDraftPayloadWithFragrance($shea, $sunflower);
    $payload['oil_unit'] = $unit;
    $payload['oil_weight'] = $oilWeight;
    $payload['superfat'] = $lyeReduction;
    $payload['water_mode'] = 'lye_concentration';
    $payload['water_value'] = 34;
    $payload['phase_items']['saponified_oils'] = [
        ['ingredient_id' => $shea->id, 'percentage' => 77, 'weight' => $oilWeight * 0.77],
        ['ingredient_id' => $coconut->id, 'percentage' => 23, 'weight' => $oilWeight * 0.23],
    ];
    $payload['phase_items']['additives'] = [
        ['ingredient_id' => $sunflower->id, 'percentage' => 6, 'weight' => $oilWeight * 0.06],
    ];
    $payload['phase_items']['fragrance'] = [];
    $component = app(RecipeWorkbench::class);
    $component->mount();

    $result = $component->previewCalculation($payload, app(RecipeWorkbenchService::class));

    expect($result['ok'])->toBeTrue();
    $variant = collect($result['labeling']['list_variants'])->firstWhere('key', 'saponified_with_superfat');
    $retainedWeight = collect($variant['ingredient_rows'])->reject(fn (array $row): bool => $row['label'] === 'AQUA')->sum('weight');
    $curedWeight = $result['labeling']['basis']['cured_weight'];
    $residualWaterWeight = $result['labeling']['basis']['residual_water_weight'];

    expect(($retainedWeight + $residualWaterWeight) / $curedWeight * 100)->toEqualWithDelta(100, 0.0005);
    expect($result['labeling']['free_fat']['nominal_percentage'])->toEqualWithDelta($lyeReduction + 6, 0.00001)
        ->and($result['labeling']['free_fat']['percentage'])->toEqualWithDelta($estimatedFreeFatPercentage, 0.0001)
        ->and($result['labeling']['free_fat']['basis'])->toBe('cured_soap');
})->with([
    'grams' => ['g', 1000.0, 0.0, 4.44845],
    'kilograms' => ['kg', 1.0, 0.0, 4.44845],
    'ounces' => ['oz', 35.27396195, 0.0, 4.44845],
    'pounds' => ['lb', 2.204622622, 0.0, 4.44845],
    'two percent reduction and six percent addition' => ['kg', 1.0, 2.0, 5.94516],
    'positive lye reduction' => ['kg', 1.0, 5.0, 8.2035],
    'additives consume excess alkali' => ['kg', 1.0, -3.0, 2.1233325],
]);

it('shows reacted apricot oil as soap and the rest as free oil in cured composition', function (float $superfat, float $addedWeight, float $expectedFreeOil): void {
    ProductFamily::factory()->create(['slug' => 'soap', 'name' => 'Soap']);
    $olive = makeSoapOilIngredient([], 0.190);
    $coconut = makeSoapOilIngredient([
        'display_name' => 'Coconut Oil',
        'inci_name' => 'COCOS NUCIFERA OIL',
        'soap_inci_naoh_name' => 'SODIUM COCOATE',
    ], 0.257);
    $apricot = makeSoapOilIngredient([
        'display_name' => 'Apricot Oil',
        'inci_name' => 'PRUNUS ARMENIACA KERNEL OIL',
        'soap_inci_naoh_name' => 'SODIUM APRICOT KERNELATE',
    ], 0.195);
    $payload = soapDraftPayloadWithFragrance($olive, $apricot);
    $payload['superfat'] = $superfat;
    $payload['phase_items']['fragrance'] = [];
    $payload['phase_items']['saponified_oils'] = [
        ['ingredient_id' => $olive->id, 'percentage' => 70, 'weight' => 700],
        ['ingredient_id' => $coconut->id, 'percentage' => 30, 'weight' => 300],
    ];
    $payload['phase_items']['additives'] = [['ingredient_id' => $apricot->id, 'percentage' => $addedWeight / 10, 'weight' => $addedWeight]];
    $component = app(RecipeWorkbench::class);
    $component->mount();
    $service = app(RecipeWorkbenchService::class);

    $result = $component->previewCalculation($payload, $service);
    $withoutAdditives = $component->previewCalculation([
        ...$payload,
        'phase_items' => [...$payload['phase_items'], 'additives' => []],
    ], $service);
    $variants = collect($result['labeling']['list_variants'])->keyBy('key');
    $cured = collect($variants['saponified_with_superfat']['ingredient_rows'])->keyBy('label');
    $asAdded = collect($variants['incorporated_ingredients']['ingredient_rows'])->keyBy('label');
    $apricotOil = 'PRUNUS ARMENIACA KERNEL OIL';
    $apricotSoap = 'SODIUM APRICOT KERNELATE';

    expect($result['ok'])->toBeTrue()
        ->and($result['calculation']['lye']['selected']['naoh_weight'])->toBe($withoutAdditives['calculation']['lye']['selected']['naoh_weight'])
        ->and($cured[$apricotOil]['weight'])->toEqualWithDelta($expectedFreeOil, 0.0001)
        ->and($asAdded[$apricotOil]['weight'])->toEqualWithDelta($addedWeight, 0.0001)
        ->and($asAdded)->not->toHaveKey($apricotSoap);

    $workbench = curedSoapCompositionInWorkbench($result['labeling']);
    expect($workbench['total_percent'])->toEqualWithDelta(100, 0.0005);

    if ($superfat < 0) {
        expect($cured[$apricotSoap]['kind'])->toBe('saponified_oil')
            ->and($cured[$apricotOil]['kind'])->toBe('theoretical_superfat')
            ->and($cured)->not->toHaveKey('OLEA EUROPAEA FRUIT OIL')
            ->and($cured)->not->toHaveKey('COCOS NUCIFERA OIL')
            ->and(mb_strtoupper($workbench['list_text']))->toContain($apricotSoap);
    } else {
        expect($cured)->not->toHaveKey($apricotSoap)
            ->and($cured[$apricotOil]['kind'])->toBe('ingredient');
    }
})->with([
    'positive superfat with 2 percent apricot oil' => [5.0, 20.0, 20.0],
    'negative superfat with 10 percent apricot oil' => [-5.0, 100.0, 46.128205],
]);

it('estimates finished superfat from enabled soap chemistry rather than ingredient category', function (IngredientCategory $category, ?IngredientSubcategory $subcategory, bool $trusted): void {
    ProductFamily::factory()->create(['slug' => 'soap', 'name' => 'Soap']);
    $oil = makeSoapOilIngredient();
    $addition = makeSoapOilIngredient([
        'category' => $category,
        'subcategory' => $subcategory,
        'display_name' => 'Fatty addition',
        'inci_name' => 'FATTY ADDITION',
        'is_soap_saponification_trusted' => $trusted,
    ]);
    $payload = soapDraftPayloadWithFragrance($oil, $addition);
    $payload['superfat'] = 2;
    $payload['phase_items']['fragrance'] = [];
    $payload['phase_items']['additives'] = [['ingredient_id' => $addition->id, 'percentage' => 6, 'weight' => 60]];
    $component = app(RecipeWorkbench::class);
    $component->mount();

    $result = $component->previewCalculation($payload, app(RecipeWorkbenchService::class));

    expect($result['ok'])->toBeTrue();
    expect($result['labeling']['free_fat']['weight'])->toEqualWithDelta($trusted ? 80 : 20, 0.0001)
        ->and($result['labeling']['free_fat']['nominal_percentage'])->toEqualWithDelta($trusted ? 8 : 2, 0.0001)
        ->and($result['labeling']['free_fat']['percentage'])->toEqualWithDelta(
            ($trusted ? 80 : 20) / $result['labeling']['basis']['cured_weight'] * 100,
            0.0001,
        );
    expect($result['calculation']['lye']['uncounted_post_reaction_oils'])->toBe($trusted ? [] : ['Fatty addition']);
})->with([
    'oil' => [IngredientCategory::Lipids, null, true],
    'wax' => [IngredientCategory::Waxes, null, true],
    'fatty acid' => [IngredientCategory::PhAdjustersBuffers, IngredientSubcategory::FattyAcids, true],
    'unverified wax' => [IngredientCategory::Waxes, null, false],
]);

it('counts the fatty constituent of a compound once even when its free-fat label merges with a base oil', function (): void {
    ProductFamily::factory()->create(['slug' => 'soap', 'name' => 'Soap']);
    $oil = makeSoapOilIngredient();
    $fragrance = Ingredient::factory()->create(['category' => IngredientCategory::AromaticMaterials, 'inci_name' => 'PARFUM']);
    $blend = Ingredient::factory()->create(['category' => IngredientCategory::AromaticMaterials, 'inci_name' => 'PARFUM, OLEA EUROPAEA FRUIT OIL']);
    IngredientComponent::factory()->create(['ingredient_id' => $blend->id, 'component_ingredient_id' => $oil->id, 'percentage_in_parent' => 30, 'sort_order' => 1]);
    IngredientComponent::factory()->create(['ingredient_id' => $blend->id, 'component_ingredient_id' => $fragrance->id, 'percentage_in_parent' => 70, 'sort_order' => 2]);
    $payload = soapDraftPayloadWithFragrance($oil, $blend);
    $payload['superfat'] = 2;
    $payload['phase_items']['fragrance'] = [];
    $payload['phase_items']['additives'] = [['ingredient_id' => $blend->id, 'percentage' => 10, 'weight' => 100]];
    $component = app(RecipeWorkbench::class);
    $component->mount();

    $result = $component->previewCalculation($payload, app(RecipeWorkbenchService::class));

    expect($result['ok'])->toBeTrue();
    expect($result['labeling']['free_fat']['weight'])->toEqualWithDelta(50, 0.0001)
        ->and($result['labeling']['free_fat']['nominal_percentage'])->toEqualWithDelta(5, 0.0001);
    $row = collect($result['labeling']['ingredient_rows'])->firstWhere('label', 'OLEA EUROPAEA FRUIT OIL');
    expect($row['weight'])->toEqualWithDelta(50, 0.0001);
});

it('uses the same chemistry for fatty fragrance carriers in either addition phase', function (string $phase, float $lyeReduction, float $freeFatWeight): void {
    ProductFamily::factory()->create(['slug' => 'soap', 'name' => 'Soap']);
    $oil = makeSoapOilIngredient();
    $carrier = makeSoapOilIngredient([
        'display_name' => 'Almond Oil',
        'inci_name' => 'PRUNUS AMYGDALUS DULCIS OIL',
        'soap_inci_naoh_name' => 'SODIUM ALMONDATE',
    ]);
    $fragrance = Ingredient::factory()->create(['category' => IngredientCategory::AromaticMaterials, 'inci_name' => 'PARFUM']);
    $blend = Ingredient::factory()->create(['category' => IngredientCategory::AromaticMaterials, 'inci_name' => 'PARFUM, PRUNUS AMYGDALUS DULCIS OIL']);
    IngredientComponent::factory()->create(['ingredient_id' => $blend->id, 'component_ingredient_id' => $carrier->id, 'percentage_in_parent' => 60, 'sort_order' => 1]);
    IngredientComponent::factory()->create(['ingredient_id' => $blend->id, 'component_ingredient_id' => $fragrance->id, 'percentage_in_parent' => 40, 'sort_order' => 2]);
    $payload = soapDraftPayloadWithFragrance($oil, $blend);
    $payload['superfat'] = $lyeReduction;
    $payload['phase_items']['fragrance'] = [];
    $payload['phase_items'][$phase] = [['ingredient_id' => $blend->id, 'percentage' => 10, 'weight' => 100]];
    $component = app(RecipeWorkbench::class);
    $component->mount();

    $result = $component->previewCalculation($payload, app(RecipeWorkbenchService::class));

    expect($result['ok'])->toBeTrue()
        ->and($result['calculation']['lye']['post_reaction_oils_weight'])->toBe(60.0)
        ->and($result['labeling']['free_fat']['nominal_percentage'])->toBe($lyeReduction + 6)
        ->and($result['labeling']['free_fat']['weight'])->toEqualWithDelta($freeFatWeight, 0.0001)
        ->and($result['labeling']['free_fat']['percentage'])->toEqualWithDelta(
            $freeFatWeight / $result['labeling']['basis']['cured_weight'] * 100,
            0.0001,
        );
    $rows = collect(collect($result['labeling']['list_variants'])->firstWhere('key', 'saponified_with_superfat')['ingredient_rows']);

    expect($rows->firstWhere('label', 'PARFUM')['weight'])->toEqualWithDelta(40, 0.0001)
        ->and($rows->reject(fn (array $row): bool => $row['label'] === 'AQUA')->sum('weight') + $result['labeling']['basis']['residual_water_weight'])
        ->toEqualWithDelta($result['labeling']['basis']['cured_weight'], 0.001);
})->with(['additives', 'fragrance'])->with([
    'negative lye reduction' => [-3.0, 30.0],
    'zero lye reduction' => [0.0, 60.0],
    'positive lye reduction' => [5.0, 110.0],
    'alkali exceeds all fatty material' => [-10.0, 0.0],
]);

it('names unverified fatty fragrance carriers omitted from the chemistry estimates', function (string $phase): void {
    ProductFamily::factory()->create(['slug' => 'soap', 'name' => 'Soap']);
    $oil = makeSoapOilIngredient();
    $carrier = makeSoapOilIngredient(['display_name' => 'Unverified Carrier', 'is_soap_saponification_trusted' => false]);
    $fragrance = Ingredient::factory()->create(['category' => IngredientCategory::AromaticMaterials, 'inci_name' => 'PARFUM']);
    $blend = Ingredient::factory()->create(['category' => IngredientCategory::AromaticMaterials, 'inci_name' => 'PARFUM']);
    IngredientComponent::factory()->create(['ingredient_id' => $blend->id, 'component_ingredient_id' => $carrier->id, 'percentage_in_parent' => 60, 'sort_order' => 1]);
    IngredientComponent::factory()->create(['ingredient_id' => $blend->id, 'component_ingredient_id' => $fragrance->id, 'percentage_in_parent' => 40, 'sort_order' => 2]);
    $payload = soapDraftPayloadWithFragrance($oil, $blend);
    $payload['superfat'] = -3;
    $payload['phase_items']['fragrance'] = [];
    $payload['phase_items'][$phase] = [['ingredient_id' => $blend->id, 'percentage' => 10, 'weight' => 100]];
    $component = app(RecipeWorkbench::class);
    $component->mount();

    $result = $component->previewCalculation($payload, app(RecipeWorkbenchService::class));

    expect($result['ok'])->toBeTrue()
        ->and($result['calculation']['lye']['post_reaction_oils_weight'])->toBe(0.0)
        ->and($result['calculation']['lye']['uncounted_post_reaction_oils'])->toBe(['Unverified Carrier'])
        ->and($result['labeling']['free_fat']['nominal_percentage'])->toBe(-3.0)
        ->and($result['labeling']['free_fat']['weight'])->toBe(0.0);
})->with(['additives', 'fragrance']);

it('reports estimated free fat without fatty additives', function (float $lyeReduction, float $water): void {
    ProductFamily::factory()->create(['slug' => 'soap', 'name' => 'Soap']);
    $oil = makeSoapOilIngredient();
    $payload = soapDraftPayloadWithFragrance($oil, $oil);
    $payload['superfat'] = $lyeReduction;
    $payload['cured_water_percentage'] = $water;
    $payload['phase_items']['fragrance'] = [];
    $component = app(RecipeWorkbench::class);
    $component->mount();

    $result = $component->previewCalculation($payload, app(RecipeWorkbenchService::class));

    expect($result['ok'])->toBeTrue();
    expect($result['labeling']['free_fat']['nominal_percentage'])->toBe($lyeReduction)
        ->and($result['labeling']['free_fat']['weight'])->toEqualWithDelta(max(0, $lyeReduction * 10), 0.0001)
        ->and($result['labeling']['free_fat']['percentage'])->toEqualWithDelta(
            max(0, $lyeReduction * 10) / $result['labeling']['basis']['cured_weight'] * 100,
            0.0001,
        )->and($result['labeling']['free_fat']['residual_water_percentage'])->toBe($water);
})->with([
    'zero fat' => [0.0, 11.0],
    'positive lye reduction' => [5.0, 11.0],
    'different water assumption' => [5.0, 20.0],
    'alkali excess has no negative free fat' => [-3.0, 11.0],
]);

it('generates a plain-language soap ingredient list starting with saponified oils', function () {
    ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);

    $coconutOil = makeSoapOilIngredient([
        'display_name' => 'Coconut Oil',
        'inci_name' => 'COCOS NUCIFERA OIL',
        'soap_inci_naoh_name' => 'SODIUM COCOATE',
        'soap_inci_koh_name' => 'POTASSIUM COCOATE',
    ]);
    $sheaButter = makeSoapOilIngredient([
        'display_name' => 'Shea Butter',
        'inci_name' => 'BUTYROSPERMUM PARKII BUTTER',
        'soap_inci_naoh_name' => 'SODIUM SHEA BUTTERATE',
        'soap_inci_koh_name' => 'POTASSIUM SHEA BUTTERATE',
    ]);
    $greenClay = Ingredient::factory()->create([
        'category' => IngredientCategory::Other,
        'display_name' => 'Green Clay',
        'inci_name' => 'ILLITE',
        'is_active' => true,
    ]);
    $lavenderOil = Ingredient::factory()->create([
        'category' => IngredientCategory::AromaticMaterials,
        'display_name' => 'Lavender Essential Oil',
        'inci_name' => 'LAVANDULA ANGUSTIFOLIA OIL',
        'is_active' => true,
    ]);

    $payload = soapDraftPayloadWithFragrance($coconutOil, $lavenderOil);
    $payload['phase_items']['saponified_oils'] = [
        [
            'ingredient_id' => $coconutOil->id,
            'percentage' => 70,
            'weight' => 700,
            'note' => null,
        ],
        [
            'ingredient_id' => $sheaButter->id,
            'percentage' => 30,
            'weight' => 300,
            'note' => null,
        ],
    ];
    $payload['phase_items']['additives'][] = [
        'ingredient_id' => $greenClay->id,
        'percentage' => 1,
        'weight' => 10,
        'note' => null,
    ];

    $component = app(RecipeWorkbench::class);
    $component->mount();

    $result = $component->previewCalculation(
        $payload,
        app(RecipeWorkbenchService::class),
    );

    expect($result['labeling']['plain_language_list']['final_label_text'])
        ->toBe('Saponified Oils of (Coconut, Shea), Water, Glycerin, Lavender Essential Oil, Green Clay');
});

it('suppresses duplicate declaration rows when the ingredient list already names the same label', function () {
    ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);

    $oliveOil = makeSoapOilIngredient();
    $lavenderOil = Ingredient::factory()->create([
        'category' => IngredientCategory::AromaticMaterials,
        'display_name' => 'Lavender Essential Oil',
        'inci_name' => 'LAVANDULA ANGUSTIFOLIA OIL',
        'is_active' => true,
    ]);
    $lavenderDeclaration = Allergen::factory()->create([
        'inci_name' => 'LAVANDULA ANGUSTIFOLIA OIL',
    ]);

    IngredientAllergenEntry::factory()->create([
        'ingredient_id' => $lavenderOil->id,
        'allergen_id' => $lavenderDeclaration->id,
        'concentration_percent' => 100,
        'source_notes' => null,
    ]);

    seedEuRegimeCoveringAllergens();
    $component = app(RecipeWorkbench::class);
    $component->mount();

    $result = $component->previewCalculation(
        soapDraftPayloadWithFragrance($oliveOil, $lavenderOil),
        app(RecipeWorkbenchService::class),
    );

    $duplicateLabels = array_values(array_filter(
        $result['labeling']['final_labels'],
        fn (string $label): bool => $label === 'LAVANDULA ANGUSTIFOLIA OIL',
    ));
    $lavenderRow = collect($result['labeling']['declaration_rows'])
        ->firstWhere('label', 'LAVANDULA ANGUSTIFOLIA OIL');

    expect($duplicateLabels)->toHaveCount(1)
        ->and($lavenderRow['included_in_inci'])->toBeFalse()
        ->and($lavenderRow['suppressed_by_existing_label'])->toBeTrue()
        ->and($lavenderRow['status_label'])->toBe('Already named');
});

it('replaces an explicit ingredient label with the grouped eu declaration label when mapped at 100%', function () {
    ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);

    $oliveOil = makeSoapOilIngredient();
    $lavenderOil = Ingredient::factory()->create([
        'category' => IngredientCategory::AromaticMaterials,
        'display_name' => 'Lavender Essential Oil',
        'inci_name' => 'LAVANDULA ANGUSTIFOLIA OIL',
        'is_active' => true,
    ]);
    $lavenderGroupedDeclaration = Allergen::factory()->create([
        'inci_name' => 'LAVANDULA OIL/EXTRACT',
    ]);

    IngredientAllergenEntry::factory()->create([
        'ingredient_id' => $lavenderOil->id,
        'allergen_id' => $lavenderGroupedDeclaration->id,
        'concentration_percent' => 100,
        'source_notes' => null,
    ]);

    seedEuRegimeCoveringAllergens();
    $component = app(RecipeWorkbench::class);
    $component->mount();

    $result = $component->previewCalculation(
        soapDraftPayloadWithFragrance($oliveOil, $lavenderOil),
        app(RecipeWorkbenchService::class),
    );

    $lavenderRow = collect($result['labeling']['declaration_rows'])
        ->firstWhere('label', 'LAVANDULA OIL/EXTRACT');

    expect($result['labeling']['final_labels'])->toContain('LAVANDULA OIL/EXTRACT')
        ->and($result['labeling']['final_labels'])->not->toContain('LAVANDULA ANGUSTIFOLIA OIL')
        ->and($lavenderRow['included_in_inci'])->toBeFalse()
        ->and($lavenderRow['suppressed_by_existing_label'])->toBeTrue()
        ->and($lavenderRow['status_label'])->toBe('Already named');
});

it('expands composite aromatics into child inci rows and child-derived declarations', function () {
    ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);

    $oliveOil = makeSoapOilIngredient();
    $lavenderOil = Ingredient::factory()->create([
        'category' => IngredientCategory::AromaticMaterials,
        'display_name' => 'Lavender Essential Oil',
        'inci_name' => 'LAVANDULA ANGUSTIFOLIA OIL',
        'is_active' => true,
    ]);
    $orangeOil = Ingredient::factory()->create([
        'category' => IngredientCategory::AromaticMaterials,
        'display_name' => 'Orange Essential Oil',
        'inci_name' => 'CITRUS AURANTIUM DULCIS PEEL OIL',
        'is_active' => true,
    ]);
    $fragranceBlend = Ingredient::factory()->create([
        'category' => IngredientCategory::AromaticMaterials,
        'display_name' => 'Lavender Orange Blend',
        'inci_name' => 'LAVANDER ORANGE BLEND',
        'is_active' => true,
    ]);

    IngredientComponent::factory()->create([
        'ingredient_id' => $fragranceBlend->id,
        'component_ingredient_id' => $lavenderOil->id,
        'percentage_in_parent' => 60,
        'sort_order' => 1,
        'source_notes' => null,
    ]);
    IngredientComponent::factory()->create([
        'ingredient_id' => $fragranceBlend->id,
        'component_ingredient_id' => $orangeOil->id,
        'percentage_in_parent' => 40,
        'sort_order' => 2,
        'source_notes' => null,
    ]);

    $linalool = Allergen::factory()->create(['inci_name' => 'LINALOOL']);
    $limonene = Allergen::factory()->create(['inci_name' => 'LIMONENE']);

    IngredientAllergenEntry::factory()->create([
        'ingredient_id' => $lavenderOil->id,
        'allergen_id' => $linalool->id,
        'concentration_percent' => 50,
        'source_notes' => null,
    ]);
    IngredientAllergenEntry::factory()->create([
        'ingredient_id' => $orangeOil->id,
        'allergen_id' => $limonene->id,
        'concentration_percent' => 95,
        'source_notes' => null,
    ]);

    seedEuRegimeCoveringAllergens();
    $component = app(RecipeWorkbench::class);
    $component->mount();

    $result = $component->previewCalculation(
        soapDraftPayloadWithFragrance($oliveOil, $fragranceBlend),
        app(RecipeWorkbenchService::class),
    );

    $declarationRows = collect($result['labeling']['declaration_rows'])->keyBy('label');

    expect($result['labeling']['final_labels'])->toContain(
        'LAVANDULA ANGUSTIFOLIA OIL',
        'CITRUS AURANTIUM DULCIS PEEL OIL',
        'LINALOOL',
        'LIMONENE',
    )
        ->and($result['labeling']['final_labels'])->not->toContain('LAVENDER ORANGE BLEND')
        ->and($declarationRows['LINALOOL']['source_ingredients'])->toBe(['Lavender Essential Oil'])
        ->and($declarationRows['LIMONENE']['source_ingredients'])->toBe(['Orange Essential Oil'])
        ->and($declarationRows['LINALOOL']['included_in_inci'])->toBeTrue()
        ->and($declarationRows['LIMONENE']['included_in_inci'])->toBeTrue();
});

it('screens allergen declarations through the selected regulatory regime mapping', function () {
    ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);

    $oliveOil = makeSoapOilIngredient();
    $lavenderOil = Ingredient::factory()->create([
        'category' => IngredientCategory::AromaticMaterials,
        'display_name' => 'Lavender Essential Oil',
        'inci_name' => 'LAVANDULA ANGUSTIFOLIA OIL',
        'is_active' => true,
    ]);

    $linalool = Allergen::factory()->create([
        'inci_name' => 'LINALOOL',
    ]);
    $geraniol = Allergen::factory()->create([
        'inci_name' => 'GERANIOL',
    ]);

    IngredientAllergenEntry::factory()->create([
        'ingredient_id' => $lavenderOil->id,
        'allergen_id' => $linalool->id,
        'concentration_percent' => 90,
        'source_notes' => null,
    ]);
    IngredientAllergenEntry::factory()->create([
        'ingredient_id' => $lavenderOil->id,
        'allergen_id' => $geraniol->id,
        'concentration_percent' => 2,
        'source_notes' => null,
    ]);

    $regime = RegulatoryRegime::factory()->create([
        'code' => 'custom_market',
        'market_code' => 'eu',
        'name' => 'Custom Market',
        'status' => 'active',
    ]);

    RegulatoryRegimeAllergen::factory()->create([
        'regulatory_regime_id' => $regime->id,
        'allergen_id' => $geraniol->id,
        'rinse_off_threshold_percent' => 0.01,
        'leave_on_threshold_percent' => 0.001,
        'is_active' => true,
    ]);

    $payload = soapDraftPayloadWithFragrance($oliveOil, $lavenderOil);
    $payload['regulatory_regime'] = 'custom_market';

    $component = app(RecipeWorkbench::class);
    $component->mount();

    $result = $component->previewCalculation(
        $payload,
        app(RecipeWorkbenchService::class),
    );

    $declarationRows = collect($result['labeling']['declaration_rows'])->keyBy('label');

    expect($result['ok'])->toBeTrue()
        ->and($declarationRows->keys()->all())->toBe(['GERANIOL'])
        ->and($declarationRows['GERANIOL']['included_in_inci'])->toBeTrue()
        ->and($result['labeling']['final_labels'])->toContain('GERANIOL')
        ->and($result['labeling']['final_labels'])->not->toContain('LINALOOL');
});

it('does not fall back to every recorded allergen when the selected regime has no active mappings', function () {
    ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);

    $oliveOil = makeSoapOilIngredient();
    $lavenderOil = Ingredient::factory()->create([
        'category' => IngredientCategory::AromaticMaterials,
        'display_name' => 'Lavender Essential Oil',
        'inci_name' => 'LAVANDULA ANGUSTIFOLIA OIL',
        'is_active' => true,
    ]);
    $linalool = Allergen::factory()->create([
        'inci_name' => 'LINALOOL',
    ]);

    IngredientAllergenEntry::factory()->create([
        'ingredient_id' => $lavenderOil->id,
        'allergen_id' => $linalool->id,
        'concentration_percent' => 90,
        'source_notes' => null,
    ]);

    RegulatoryRegime::factory()->create([
        'code' => 'empty_market',
        'market_code' => 'eu',
        'name' => 'Empty Market',
        'status' => 'active',
    ]);

    $payload = soapDraftPayloadWithFragrance($oliveOil, $lavenderOil);
    $payload['regulatory_regime'] = 'empty_market';

    $component = app(RecipeWorkbench::class);
    $component->mount();

    $result = $component->previewCalculation(
        $payload,
        app(RecipeWorkbenchService::class),
    );

    expect($result['ok'])->toBeTrue()
        ->and($result['labeling']['declaration_rows'])->toBe([])
        ->and($result['labeling']['final_labels'])->not->toContain('LINALOOL');
});

it('batches ingredient graph loading for composite aromatics', function () {
    ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);

    $oliveOil = makeSoapOilIngredient();
    $lavenderOil = Ingredient::factory()->create([
        'category' => IngredientCategory::AromaticMaterials,
        'display_name' => 'Lavender Essential Oil',
        'inci_name' => 'LAVANDULA ANGUSTIFOLIA OIL',
        'is_active' => true,
    ]);
    $orangeOil = Ingredient::factory()->create([
        'category' => IngredientCategory::AromaticMaterials,
        'display_name' => 'Orange Essential Oil',
        'inci_name' => 'CITRUS AURANTIUM DULCIS PEEL OIL',
        'is_active' => true,
    ]);
    $fragranceBlend = Ingredient::factory()->create([
        'category' => IngredientCategory::AromaticMaterials,
        'display_name' => 'Lavender Orange Blend',
        'inci_name' => 'LAVENDER ORANGE BLEND',
        'is_active' => true,
    ]);

    IngredientComponent::factory()->create([
        'ingredient_id' => $fragranceBlend->id,
        'component_ingredient_id' => $lavenderOil->id,
        'percentage_in_parent' => 60,
        'sort_order' => 1,
        'source_notes' => null,
    ]);
    IngredientComponent::factory()->create([
        'ingredient_id' => $fragranceBlend->id,
        'component_ingredient_id' => $orangeOil->id,
        'percentage_in_parent' => 40,
        'sort_order' => 2,
        'source_notes' => null,
    ]);

    $ingredientQueries = [];

    DB::listen(function ($query) use (&$ingredientQueries): void {
        if (str_contains($query->sql, '"ingredients"')) {
            $ingredientQueries[] = $query->sql;
        }
    });

    $component = app(RecipeWorkbench::class);
    $component->mount();
    $component->previewCalculation(
        soapDraftPayloadWithFragrance($oliveOil, $fragranceBlend),
        app(RecipeWorkbenchService::class),
    );

    expect($ingredientQueries)->toHaveCount(2);
});

it('splits each saponified oil into soap and theoretical superfat rows', function () {
    ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);

    $oliveOil = makeSoapOilIngredient();
    $coconutOil = makeSoapOilIngredient([
        'display_name' => 'Coconut Oil',
        'inci_name' => 'COCOS NUCIFERA OIL',
        'soap_inci_naoh_name' => 'SODIUM COCOATE',
        'soap_inci_koh_name' => 'POTASSIUM COCOATE',
    ], 0.257);

    $component = app(RecipeWorkbench::class);
    $component->mount();

    $payload = soapDraftPayloadWithFragrance($oliveOil, Ingredient::factory()->create([
        'category' => IngredientCategory::AromaticMaterials,
        'display_name' => 'Unscented Base',
        'inci_name' => 'PARFUM',
        'is_active' => true,
    ]));
    $payload['superfat'] = 10;
    $payload['phase_items']['fragrance'] = [];
    $payload['phase_items']['saponified_oils'] = [
        [
            'ingredient_id' => $oliveOil->id,
            'percentage' => 80,
            'weight' => 800,
            'note' => null,
        ],
        [
            'ingredient_id' => $coconutOil->id,
            'percentage' => 20,
            'weight' => 200,
            'note' => null,
        ],
    ];

    $result = $component->previewCalculation(
        $payload,
        app(RecipeWorkbenchService::class),
    );

    $ingredientRows = collect($result['labeling']['ingredient_rows'])->keyBy('label');

    expect($ingredientRows['SODIUM OLIVATE']['weight'])->toBe(742.4391)
        ->and($ingredientRows['OLEA EUROPAEA FRUIT OIL']['weight'])->toBe(80.0)
        ->and($ingredientRows['SODIUM COCOATE']['weight'])->toBe(187.6687)
        ->and($ingredientRows['COCOS NUCIFERA OIL']['weight'])->toBe(20.0);
});

it('splits dual lye saponified oils into separate sodium and potassium rows', function () {
    ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);

    $oliveOil = makeSoapOilIngredient();
    $coconutOil = makeSoapOilIngredient([
        'display_name' => 'Coconut Oil',
        'inci_name' => 'COCOS NUCIFERA OIL',
        'soap_inci_naoh_name' => 'SODIUM COCOATE',
        'soap_inci_koh_name' => 'POTASSIUM COCOATE',
    ], 0.257);

    $component = app(RecipeWorkbench::class);
    $component->mount();

    $payload = soapDraftPayloadWithFragrance($oliveOil, Ingredient::factory()->create([
        'category' => IngredientCategory::AromaticMaterials,
        'display_name' => 'Unscented Base',
        'inci_name' => 'PARFUM',
        'is_active' => true,
    ]));
    $payload['lye_type'] = 'dual';
    $payload['dual_lye_koh_percentage'] = 40;
    $payload['superfat'] = 10;
    $payload['phase_items']['fragrance'] = [];
    $payload['phase_items']['saponified_oils'] = [
        [
            'ingredient_id' => $oliveOil->id,
            'percentage' => 80,
            'weight' => 800,
            'note' => null,
        ],
        [
            'ingredient_id' => $coconutOil->id,
            'percentage' => 20,
            'weight' => 200,
            'note' => null,
        ],
    ];

    $result = $component->previewCalculation(
        $payload,
        app(RecipeWorkbenchService::class),
    );

    $ingredientRows = collect($result['labeling']['ingredient_rows'])->keyBy('label');

    expect($result['labeling']['final_labels'])->toContain(
        'SODIUM OLIVATE',
        'POTASSIUM OLIVATE',
        'SODIUM COCOATE',
        'POTASSIUM COCOATE',
    )
        ->and($ingredientRows)->not->toHaveKey('SODIUM OLIVATE, POTASSIUM OLIVATE')
        ->and($ingredientRows)->not->toHaveKey('SODIUM COCOATE, POTASSIUM COCOATE')
        ->and($ingredientRows['SODIUM OLIVATE']['weight'])->toBe(445.4635)
        ->and($ingredientRows['POTASSIUM OLIVATE']['weight'])->toBe(312.5193)
        ->and($ingredientRows['SODIUM COCOATE']['weight'])->toBe(112.6012)
        ->and($ingredientRows['POTASSIUM COCOATE']['weight'])->toBe(80.3796)
        ->and($ingredientRows['OLEA EUROPAEA FRUIT OIL']['weight'])->toBe(80.0)
        ->and($ingredientRows['COCOS NUCIFERA OIL']['weight'])->toBe(20.0);
});

it('marks merged rows as mixed when soap and superfat labels collapse to the same inci', function () {
    ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);

    $oliveOil = makeSoapOilIngredient([
        'soap_inci_naoh_name' => null,
        'soap_inci_koh_name' => null,
    ]);

    $component = app(RecipeWorkbench::class);
    $component->mount();

    $payload = soapDraftPayloadWithFragrance($oliveOil, Ingredient::factory()->create([
        'category' => IngredientCategory::AromaticMaterials,
        'display_name' => 'Unscented Base',
        'inci_name' => 'PARFUM',
        'is_active' => true,
    ]));
    $payload['phase_items']['fragrance'] = [];

    $result = $component->previewCalculation(
        $payload,
        app(RecipeWorkbenchService::class),
    );

    $ingredientRow = collect($result['labeling']['ingredient_rows'])
        ->firstWhere('label', 'OLEA EUROPAEA FRUIT OIL');

    expect($ingredientRow)->not->toBeNull()
        ->and($ingredientRow['weight'])->toBe(1029.6072)
        ->and($ingredientRow['kind'])->toBe('mixed_saponified_superfat');
});

it('preserves lye liquid provenance when matching inci labels merge across phases', function () {
    ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);

    $oliveOil = makeSoapOilIngredient();
    $unusedFragrance = Ingredient::factory()->create([
        'category' => IngredientCategory::AromaticMaterials,
        'display_name' => 'Unscented Base',
        'inci_name' => 'PARFUM',
        'is_active' => true,
    ]);
    $hydrosol = Ingredient::factory()->create([
        'category' => IngredientCategory::WaterSolventsCarriers,
        'display_name' => 'Rose hydrosol',
        'inci_name' => 'ROSA DAMASCENA FLOWER WATER',
        'is_active' => true,
    ]);
    $addedWater = Ingredient::factory()->create([
        'category' => IngredientCategory::WaterSolventsCarriers,
        'display_name' => 'Added water',
        'inci_name' => 'AQUA',
        'is_active' => true,
    ]);
    $payload = soapDraftPayloadWithFragrance($oliveOil, $unusedFragrance);
    $payload['phase_items']['fragrance'] = [];
    $payload['phase_items']['lye_water'] = [[
        'ingredient_id' => $hydrosol->id,
        'percentage' => 50,
        'weight' => 0,
        'note' => null,
    ]];
    $payload['phase_items']['additives'] = [
        [
            'ingredient_id' => $hydrosol->id,
            'percentage' => 2,
            'weight' => 20,
            'note' => null,
        ],
        [
            'ingredient_id' => $addedWater->id,
            'percentage' => 1,
            'weight' => 10,
            'note' => null,
        ],
    ];

    $component = app(RecipeWorkbench::class);
    $component->mount();
    $result = $component->previewCalculation($payload, app(RecipeWorkbenchService::class));
    $ingredientRows = collect($result['labeling']['ingredient_rows'])->keyBy('label');

    expect($ingredientRows['ROSA DAMASCENA FLOWER WATER']['weight'])->toBe(210.0)
        ->and($ingredientRows['ROSA DAMASCENA FLOWER WATER']['lye_liquid_weight'])->toBe(190.0)
        ->and($ingredientRows['AQUA']['weight'])->toBe(200.0)
        ->and($ingredientRows['AQUA']['lye_liquid_weight'])->toBe(190.0);
});

it('keeps a zero lye liquid placeholder from stealing the following replacement allocation', function (): void {
    ProductFamily::factory()->create([
        'slug' => 'soap',
        'name' => 'Soap',
    ]);

    $oliveOil = makeSoapOilIngredient();
    $unusedFragrance = Ingredient::factory()->create([
        'category' => IngredientCategory::AromaticMaterials,
        'display_name' => 'Unscented Base',
        'inci_name' => 'PARFUM',
        'is_active' => true,
    ]);
    $zeroHydrosol = Ingredient::factory()->create([
        'category' => IngredientCategory::WaterSolventsCarriers,
        'display_name' => 'Zero hydrosol',
        'inci_name' => 'ROSA DAMASCENA FLOWER WATER',
        'is_active' => true,
    ]);
    $selectedMilk = Ingredient::factory()->create([
        'category' => IngredientCategory::WaterSolventsCarriers,
        'display_name' => 'Selected milk',
        'inci_name' => 'CAPRAE LAC',
        'is_active' => true,
    ]);
    $payload = soapDraftPayloadWithFragrance($oliveOil, $unusedFragrance);
    $payload['phase_items']['fragrance'] = [];
    $payload['phase_items']['lye_water'] = [
        [
            'ingredient_id' => $zeroHydrosol->id,
            'percentage' => 0,
            'weight' => 0,
            'note' => null,
        ],
        [
            'ingredient_id' => $selectedMilk->id,
            'percentage' => 50,
            'weight' => 0,
            'note' => null,
        ],
    ];

    $component = app(RecipeWorkbench::class);
    $component->mount();
    $result = $component->previewCalculation($payload, app(RecipeWorkbenchService::class));
    $ingredientRows = collect($result['labeling']['ingredient_rows'])->keyBy('label');

    expect($ingredientRows)->not->toHaveKey('ROSA DAMASCENA FLOWER WATER')
        ->and($ingredientRows['CAPRAE LAC']['weight'])->toBe(190.0)
        ->and($ingredientRows['CAPRAE LAC']['lye_liquid_weight'])->toBe(190.0)
        ->and($ingredientRows['AQUA']['lye_liquid_weight'])->toBe(190.0)
        ->and($ingredientRows->sum('lye_liquid_weight'))->toBe(380.0)
        ->and($result['labeling']['final_label_text'])->toContain('CAPRAE LAC')
        ->not->toContain('ROSA DAMASCENA FLOWER WATER');

    $curedWeight = (float) $result['labeling']['basis']['cured_weight'];
    $curedOutput = app(SoapCuredOutputBuilder::class)->build($result['labeling'], $curedWeight);
    $curedRows = collect($curedOutput['rows'])->keyBy('name');
    $expectedResidualShare = round($curedWeight * 0.11 * 0.5, 4);

    expect($curedRows)->not->toHaveKey('ROSA DAMASCENA FLOWER WATER')
        ->and($curedRows['CAPRAE LAC']['weight'])->toBe($expectedResidualShare)
        ->and($curedRows['AQUA']['weight'])->toBe($expectedResidualShare)
        ->and(round((float) collect($curedOutput['rows'])->sum('weight'), 4))->toBe(round($curedWeight, 4))
        ->and($curedOutput['inci'])->toContain('CAPRAE LAC')
        ->not->toContain('ROSA DAMASCENA FLOWER WATER');
});

it('shows excess lye in the cured composition and names it in the generated lists', function (bool $carrierIsVerified, bool $leavesExcessLye): void {
    $payload = soapDraftWithAddedMacerateAtNegativeSuperfat($carrierIsVerified);
    $component = app(RecipeWorkbench::class);
    $component->mount();

    $result = $component->previewCalculation($payload, app(RecipeWorkbenchService::class));

    expect($result['ok'])->toBeTrue();
    $excessNaoh = (float) $result['calculation']['lye']['excess']['naoh_weight'];
    $serverRows = collect(collect($result['labeling']['list_variants'])->firstWhere('key', 'saponified_with_superfat')['ingredient_rows']);
    $lyeRow = $serverRows->firstWhere('kind', 'lye');

    if ($leavesExcessLye) {
        expect($excessNaoh)->toBeGreaterThan(0)
            ->and($result['calculation']['lye']['uncounted_post_reaction_oils'])->toBe(['Sunflower Oil High Oleic'])
            ->and($lyeRow['label'])->toBe('SODIUM HYDROXIDE')
            ->and($lyeRow['weight'])->toEqualWithDelta($excessNaoh, 0.0001)
            ->and($lyeRow['source_ingredients'])->toBe(['Excess lye']);
    } else {
        expect($excessNaoh)->toBe(0.0)
            ->and($result['calculation']['lye']['uncounted_post_reaction_oils'])->toBe([])
            ->and($lyeRow)->toBeNull()
            ->and($serverRows->firstWhere('label', 'SODIUM SUNFLOWERSEEDATE')['kind'] ?? null)->toBe('saponified_oil')
            ->and($serverRows->firstWhere('label', 'HELIANTHUS ANNUUS SEED OIL')['weight'])->toEqualWithDelta(40.78534, 0.0001)
            ->and($serverRows->firstWhere('label', 'HELIANTHUS ANNUUS SEED OIL')['kind'])->toBe('theoretical_superfat')
            ->and($serverRows->firstWhere('label', 'CURCUMA LONGA ROOT POWDER')['kind'])->toBe('ingredient');
    }

    $workbench = curedSoapCompositionInWorkbench($result['labeling']);
    $curedWeight = (float) $result['labeling']['basis']['cured_weight'];

    $serverListText = mb_strtoupper(collect($result['labeling']['list_variants'])->firstWhere('key', 'saponified_with_superfat')['final_label_text']);

    expect($workbench['total_percent'])->toEqualWithDelta(100, 0.0005)
        ->and(mb_strtoupper($workbench['list_text']))->toContain('SODIUM OLIVATE')
        ->and(str_contains(mb_strtoupper($workbench['list_text']), 'SODIUM HYDROXIDE'))->toBe($leavesExcessLye)
        ->and(str_contains($serverListText, 'SODIUM HYDROXIDE'))->toBe($leavesExcessLye);

    if ($leavesExcessLye) {
        expect($workbench['excess_lye_rows'])->toBe([['label' => 'SODIUM HYDROXIDE', 'in_weight_order' => true]])
            ->and($workbench['excess_lye_percent'])->toEqualWithDelta($excessNaoh / $curedWeight * 100, 0.0001);
    } else {
        expect($workbench['excess_lye_rows'])->toBe([])
            ->and($workbench['excess_lye_percent'])->toBe(0);
    }
})->with([
    'unverified oil in an added blend leaves free lye' => [false, true],
    'verified oil in an added blend takes up the excess' => [true, false],
]);

it('generates a US declaration for a prepared macerate with reviewed component names', function (): void {
    $payload = soapDraftWithAddedMacerateAtNegativeSuperfat(carrierIsVerified: true);
    $macerateId = $payload['phase_items']['additives'][0]['ingredient_id'];
    $components = IngredientComponent::query()->where('ingredient_id', $macerateId)->pluck('component_ingredient_id');
    $ingredients = Ingredient::query()->whereKey($components)->get()->keyBy('display_name');
    RegulatoryRegime::factory()->create(['code' => 'us_mocra_preview', 'market_code' => 'us', 'status' => 'preview']);
    foreach ([
        'Sunflower Oil High Oleic' => 'Helianthus annuus (Sunflower) Seed Oil',
        'Turmeric Powder' => 'Turmeric (Curcuma longa) Root Powder',
    ] as $ingredient => $declaration) {
        IngredientMarketLabel::factory()->create([
            'ingredient_id' => $ingredients[$ingredient]->id,
            'market_code' => 'us',
            'declaration_name' => $declaration,
        ]);
    }

    $secondSunflowerOil = Ingredient::factory()->create([
        'category' => IngredientCategory::Lipids,
        'display_name' => 'Second sunflower oil',
        'inci_name' => 'HELIANTHUS ANNUUS SEED OIL',
    ]);
    $colour = Ingredient::factory()->create(['display_name' => 'Yellow 5', 'inci_name' => 'CI 19140']);
    foreach ([
        [$secondSunflowerOil, 'Sunflower (Helianthus annuus) Seed Oil', 10],
        [$colour, 'FD&C Yellow No. 5', 1],
    ] as [$ingredient, $declaration, $weight]) {
        IngredientMarketLabel::factory()->create([
            'ingredient_id' => $ingredient->id,
            'market_code' => 'us',
            'declaration_name' => $declaration,
        ]);
        $payload['phase_items']['additives'][] = ['ingredient_id' => $ingredient->id, 'percentage' => $weight / 10, 'weight' => $weight];
    }

    $component = app(RecipeWorkbench::class);
    $component->mount();
    $service = app(RecipeWorkbenchService::class);
    $labeling = $component->previewCalculation([...$payload, 'regulatory_regime' => 'us_mocra_preview'], $service)['labeling'];
    $variants = collect($labeling['list_variants'])->keyBy('key');
    $asAdded = $variants['incorporated_ingredients'];
    $cured = $variants['saponified_with_superfat'];

    expect($labeling['market_check']['market_code'])->toBe('us')
        ->and($labeling['prepared_material_names'])->toBe(['Turmeric infused in sunflower oil'])
        ->and($asAdded['final_labels'])->toContain('WATER (AQUA)', 'SUNFLOWER (HELIANTHUS ANNUUS) SEED OIL', 'TURMERIC (CURCUMA LONGA) ROOT POWDER')
        ->and(array_count_values($asAdded['final_labels'])['SUNFLOWER (HELIANTHUS ANNUUS) SEED OIL'])->toBe(1)
        ->and($asAdded['final_labels'])->not->toContain('TURMERIC INFUSED IN SUNFLOWER OIL')
        ->and(collect($cured['ingredient_rows'])->pluck('label')->all())->toContain('AQUA', 'SODIUM SUNFLOWERSEEDATE', 'HELIANTHUS ANNUUS (SUNFLOWER) SEED OIL')
        ->and($cured['final_labels'])->toContain('WATER (AQUA)', 'SUNFLOWER (HELIANTHUS ANNUUS) SEED OIL');

    $workbench = curedSoapCompositionInWorkbench($labeling);
    expect($workbench['list_text'])->toContain('Water (Aqua)', 'FD&C yellow no. 5')
        ->and($workbench['declaration_heading'])->toBe('output.lists.us_draft')
        ->and($workbench['as_added_label'])->toBe('output.lists.us_as_added')
        ->and($workbench['materials_to_review'])->toBe(['Turmeric infused in sunflower oil'])
        ->and($workbench['review_warnings'])->toContain('output.lists.us_blend_review');

    $unchecked = $component->previewCalculation([...$payload, 'regulatory_regime' => 'none'], $service)['labeling'];
    expect($unchecked['final_labels'])->toContain('AQUA')->not->toContain('WATER (AQUA)');
    expect(curedSoapCompositionInWorkbench($unchecked)['as_added_label'])->toBe('output.lists.as_added');

    $undocumentedBlend = Ingredient::factory()->create([
        'display_name' => 'Calendula infused in sunflower oil',
        'is_manufactured' => true,
    ]);
    IngredientMarketLabel::factory()->create([
        'ingredient_id' => $undocumentedBlend->id,
        'market_code' => 'us',
        'declaration_name' => 'Calendula-infused sunflower oil',
    ]);
    $payload['phase_items']['additives'][0]['ingredient_id'] = $undocumentedBlend->id;
    $withoutComponents = $component->previewCalculation([...$payload, 'regulatory_regime' => 'us_mocra_preview'], $service)['labeling'];
    expect($withoutComponents['warnings'])->toContain(__('workbench.output.lists.us_missing_composition', ['material' => 'Calendula infused in sunflower oil']))
        ->and(collect($withoutComponents['list_variants'])->firstWhere('key', 'incorporated_ingredients')['final_labels'])->toContain('CALENDULA-INFUSED SUNFLOWER OIL');
});

it('flags the free alkali when it merges into an additive declared under the same INCI', function (): void {
    $payload = soapDraftWithAddedMacerateAtNegativeSuperfat(carrierIsVerified: false);
    $phAdjuster = Ingredient::factory()->create([
        'category' => IngredientCategory::PhAdjustersBuffers,
        'display_name' => 'Sodium hydroxide pH adjuster',
        'inci_name' => 'SODIUM HYDROXIDE',
    ]);
    $payload['phase_items']['additives'][] = ['ingredient_id' => $phAdjuster->id, 'percentage' => 0.5, 'weight' => 5];
    $component = app(RecipeWorkbench::class);
    $component->mount();

    $result = $component->previewCalculation($payload, app(RecipeWorkbenchService::class));

    expect($result['ok'])->toBeTrue();
    $excessNaoh = (float) $result['calculation']['lye']['excess']['naoh_weight'];
    $labeling = $result['labeling'];
    $hydroxideRow = collect(collect($labeling['list_variants'])->firstWhere('key', 'saponified_with_superfat')['ingredient_rows'])
        ->firstWhere('label', 'SODIUM HYDROXIDE');

    expect($excessNaoh)->toBeGreaterThan(0)
        ->and($hydroxideRow['kind'])->not->toBe('lye')
        ->and($hydroxideRow['source_ingredients'])->toBe(['Sodium hydroxide pH adjuster', 'Excess lye'])
        ->and($hydroxideRow['weight'])->toEqualWithDelta($excessNaoh + 5, 0.0001)
        ->and($hydroxideRow['excess_lye_weight'])->toEqualWithDelta($excessNaoh, 0.0001);

    $curedWeight = (float) $labeling['basis']['cured_weight'];
    $workbench = curedSoapCompositionInWorkbench($labeling);
    $curedRows = collect(app(SoapCuredOutputBuilder::class)->build($labeling, $curedWeight)['rows'])->keyBy('name');

    expect($workbench['excess_lye_rows'])->toBe([['label' => 'SODIUM HYDROXIDE', 'in_weight_order' => true]])
        ->and($workbench['excess_lye_percent'])->toEqualWithDelta($excessNaoh / $curedWeight * 100, 0.0001)
        ->and($curedRows['SODIUM HYDROXIDE']['role'])->toBe('excess_lye');
});

it('shows a trace of excess lye as below 0.01% rather than as zero', function (): void {
    $labeling = [
        'default_variant_key' => 'saponified_with_superfat',
        'basis' => ['cured_weight' => 1000],
        'list_variants' => [[
            'key' => 'saponified_with_superfat',
            'ingredient_rows' => [
                ['label' => 'SODIUM OLIVATE', 'weight' => 999.96, 'lye_liquid_weight' => 0, 'excess_lye_weight' => 0, 'kind' => 'saponified_oil', 'source_ingredients' => ['Olive oil']],
                ['label' => 'SODIUM HYDROXIDE', 'weight' => 0.04, 'lye_liquid_weight' => 0, 'excess_lye_weight' => 0.04, 'kind' => 'lye', 'source_ingredients' => ['Excess lye']],
            ],
            'final_label_text' => 'SODIUM OLIVATE, SODIUM HYDROXIDE',
        ]],
    ];

    $workbench = curedSoapCompositionInWorkbench($labeling);

    expect($workbench['excess_lye_percent'])->toEqualWithDelta(0.004, 0.0000001)
        ->and($workbench['excess_lye_percent_label'])->toBe('<0.01');
});

/**
 * Olive oil at -5% superfat with a turmeric macerate in Additives. The
 * macerate's sunflower oil decides whether the leftover lye finds an oil: it
 * reacts when its SAP is verified and is left out otherwise.
 *
 * @return array<string, mixed>
 */
function soapDraftWithAddedMacerateAtNegativeSuperfat(bool $carrierIsVerified): array
{
    ProductFamily::factory()->create(['slug' => 'soap', 'name' => 'Soap']);
    $olive = makeSoapOilIngredient();
    $sunflower = makeSoapOilIngredient([
        'display_name' => 'Sunflower Oil High Oleic',
        'inci_name' => 'HELIANTHUS ANNUUS SEED OIL',
        'soap_inci_naoh_name' => 'SODIUM SUNFLOWERSEEDATE',
        'is_soap_saponification_trusted' => $carrierIsVerified,
    ], 0.191);
    $turmeric = Ingredient::factory()->create([
        'category' => IngredientCategory::BotanicalsExtracts,
        'display_name' => 'Turmeric Powder',
        'inci_name' => 'CURCUMA LONGA ROOT POWDER',
    ]);
    $macerate = Ingredient::factory()->create([
        'category' => IngredientCategory::Lipids,
        'display_name' => 'Turmeric infused in sunflower oil',
        'inci_name' => 'HELIANTHUS ANNUUS SEED OIL, CURCUMA LONGA ROOT POWDER',
    ]);
    IngredientComponent::factory()->create(['ingredient_id' => $macerate->id, 'component_ingredient_id' => $sunflower->id, 'percentage_in_parent' => 90, 'sort_order' => 1]);
    IngredientComponent::factory()->create(['ingredient_id' => $macerate->id, 'component_ingredient_id' => $turmeric->id, 'percentage_in_parent' => 10, 'sort_order' => 2]);
    $payload = soapDraftPayloadWithFragrance($olive, $olive);
    $payload['superfat'] = -5;
    $payload['phase_items']['fragrance'] = [];
    $payload['phase_items']['additives'] = [['ingredient_id' => $macerate->id, 'percentage' => 10, 'weight' => 100]];

    return $payload;
}

/**
 * Runs the workbench's cured composition logic in node on a server labeling
 * payload, so the test covers what the table and generated list show.
 *
 * @param  array<string, mixed>  $labeling
 * @return array{total_percent: float|int, list_text: string, declaration_heading: string, as_added_label: string, materials_to_review: list<string>, excess_lye_rows: list<array{label: string, in_weight_order: bool}>, excess_lye_percent: float|int, excess_lye_percent_label: string}
 */
function curedSoapCompositionInWorkbench(array $labeling): array
{
    $script = <<<'JS'
import { readFileSync } from 'node:fs';
import { createPresentationSection } from './resources/js/recipe-workbench/sections/presentation-section.js';

const labeling = JSON.parse(readFileSync(0, 'utf8'));
const state = {
    backendLabeling: labeling,
    isCosmeticFormula: false,
    isLiquidSoapFormula: false,
    selectedIngredientListVariantKey: null,
    curedWaterPercentage: 11,
    number: (value) => Number(value ?? 0),
    t: (key) => key,
    finalBatchWeight: () => 0,
    curedBatchWeight: () => 0,
    format: (value, decimals) => Number(value).toFixed(decimals),
};
const view = Object.defineProperties(state, Object.getOwnPropertyDescriptors(createPresentationSection()));
const rows = view.curedSoapIngredientRows;

process.stdout.write(JSON.stringify({
    total_percent: view.curedSoapIngredientTotalPercent,
    list_text: view.curedSoapOutputListText,
    declaration_heading: view.ingredientDeclarationHeading,
    as_added_label: view.ingredientListVariantLabel('incorporated_ingredients'),
    materials_to_review: view.preparedMaterialNames,
    review_warnings: view.labelingWarnings,
    excess_lye_rows: rows
        .map((row, index) => ({ row, index }))
        .filter(({ row }) => view.isExcessLyeRow(row))
        .map(({ row, index }) => ({
            label: row.label,
            in_weight_order: (index === 0 || rows[index - 1].adjusted_weight >= row.adjusted_weight)
                && (index === rows.length - 1 || rows[index + 1].adjusted_weight <= row.adjusted_weight),
        })),
    excess_lye_percent: view.curedSoapExcessLyePercent,
    excess_lye_percent_label: view.curedSoapExcessLyePercentLabel,
}));
JS;

    $process = new Process(['node', '--input-type=module', '-e', $script], base_path());
    $process->setInput(json_encode($labeling, JSON_THROW_ON_ERROR));
    $process->mustRun();

    return json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
}

/**
 * The EU regime as production seeds it: an active row mapping every allergen
 * at the 0.01% rinse-off / 0.001% leave-on thresholds.
 */
function seedEuRegimeCoveringAllergens(): RegulatoryRegime
{
    $regime = RegulatoryRegime::factory()->create(['code' => 'eu', 'market_code' => 'eu', 'status' => 'active']);

    Allergen::query()->pluck('id')->each(fn (int $allergenId) => RegulatoryRegimeAllergen::factory()->create([
        'regulatory_regime_id' => $regime->id,
        'allergen_id' => $allergenId,
    ]));

    return $regime;
}

function makeSoapOilIngredient(array $overrides = [], float $kohSapValue = 0.188): Ingredient
{
    $ingredient = Ingredient::factory()->create(array_merge([
        'category' => IngredientCategory::Lipids,
        'display_name' => 'Olive Oil',
        'inci_name' => 'OLEA EUROPAEA FRUIT OIL',
        'soap_inci_naoh_name' => 'SODIUM OLIVATE',
        'soap_inci_koh_name' => 'POTASSIUM OLIVATE',
        'is_soap_saponification_trusted' => true,
        'is_active' => true,
    ], $overrides));

    IngredientSapProfile::factory()->create([
        'ingredient_id' => $ingredient->id,
        'koh_sap_value' => $kohSapValue,
    ]);

    return $ingredient;
}

/**
 * @return array<string, mixed>
 */
function soapDraftPayloadWithFragrance(Ingredient $oilIngredient, Ingredient $fragranceIngredient): array
{
    return [
        'name' => 'Preview Formula',
        'oil_unit' => 'g',
        'oil_weight' => 1000,
        'manufacturing_mode' => 'saponify_in_formula',
        'exposure_mode' => 'rinse_off',
        'regulatory_regime' => 'eu',
        'editing_mode' => 'percentage',
        'lye_type' => 'naoh',
        'koh_purity_percentage' => 90,
        'dual_lye_koh_percentage' => 40,
        'water_mode' => 'percent_of_oils',
        'water_value' => 38,
        'superfat' => 5,
        'ifra_product_category_id' => null,
        'phase_items' => [
            'saponified_oils' => [
                [
                    'ingredient_id' => $oilIngredient->id,
                    'percentage' => 100,
                    'weight' => 1000,
                    'note' => null,
                ],
            ],
            'additives' => [],
            'fragrance' => [
                [
                    'ingredient_id' => $fragranceIngredient->id,
                    'percentage' => 2,
                    'weight' => 20,
                    'note' => null,
                ],
            ],
        ],
    ];
}
