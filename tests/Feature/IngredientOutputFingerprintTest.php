<?php

use App\Models\IfraCertificate;
use App\Models\IfraCertificateLimit;
use App\Models\Ingredient;
use App\Models\IngredientFattyAcid;
use App\Models\IngredientMarketLabel;
use App\Models\IngredientSapProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/**
 * @return array{ingredient: Ingredient, fattyAcid: IngredientFattyAcid, limit: IfraCertificateLimit}
 */
function fingerprintedIngredient(): array
{
    Carbon::setTestNow('2026-11-01 09:00:00');
    $ingredient = Ingredient::factory()->create(['owner_type' => null, 'owner_id' => null, 'workspace_id' => null, 'inci_name' => 'Helianthus Annuus Seed Oil']);
    IngredientSapProfile::factory()->create(['ingredient_id' => $ingredient->id, 'koh_sap_value' => 0.191]);
    $fattyAcid = IngredientFattyAcid::factory()->create(['ingredient_id' => $ingredient->id, 'percentage' => 82.5]);
    $certificate = IfraCertificate::factory()->create(['ingredient_id' => $ingredient->id, 'is_current' => true]);
    $limit = IfraCertificateLimit::factory()->create(['ifra_certificate_id' => $certificate->id, 'max_percentage' => 1.2]);
    IngredientMarketLabel::factory()->create(['ingredient_id' => $ingredient->id, 'declaration_name' => 'Sunflower Seed Oil']);
    Carbon::setTestNow('2026-11-05 09:00:00');

    return compact('ingredient', 'fattyAcid', 'limit');
}

it('gives a new ingredient a baseline fingerprint without a change time', function (): void {
    $ingredient = Ingredient::factory()->create(['owner_type' => null, 'owner_id' => null, 'workspace_id' => null]);

    expect($ingredient->fresh()->output_fingerprint)->not->toBeNull()
        ->and($ingredient->fresh()->output_changed_at)->toBeNull();
});

it('ignores guidance, notes, review marks and rewrites that keep the same values', function (): void {
    ['ingredient' => $ingredient, 'fattyAcid' => $fattyAcid, 'limit' => $limit] = fingerprintedIngredient();
    $changedAtBefore = $ingredient->fresh()->output_changed_at?->toDateTimeString();

    $ingredient->update(['info_markdown' => 'New guidance', 'notes' => 'Internal note', 'requires_admin_review' => false, 'featured_image_path' => 'images/new.jpg']);
    $ingredient->sapProfile->update(['source_notes' => 'Rechecked', 'iodine_value' => 88]);
    DB::transaction(function () use ($fattyAcid, $limit): void {
        $fattyAcid->delete();
        IngredientFattyAcid::query()->create(['ingredient_id' => $fattyAcid->ingredient_id, 'fatty_acid_id' => $fattyAcid->fatty_acid_id, 'percentage' => '82.50000', 'source_notes' => 'Reimported']);
        $limit->delete();
        IfraCertificateLimit::query()->create(['ifra_certificate_id' => $limit->ifra_certificate_id, 'ifra_product_category_id' => $limit->ifra_product_category_id, 'max_percentage' => '1.20000']);
    });

    expect($ingredient->fresh()->output_changed_at?->toDateTimeString())->toBe($changedAtBefore)
        ->not->toBe('2026-11-05 09:00:00');
});

it('records a change when label, chemistry or compliance data changes', function (string $change): void {
    ['ingredient' => $ingredient, 'fattyAcid' => $fattyAcid, 'limit' => $limit] = fingerprintedIngredient();

    match ($change) {
        'inci' => $ingredient->update(['inci_name' => 'Helianthus Annuus (Sunflower) Seed Oil']),
        'display name' => $ingredient->update(['display_name' => 'High oleic sunflower oil']),
        'sap' => $ingredient->sapProfile->update(['koh_sap_value' => 0.189]),
        'fatty acid' => $fattyAcid->update(['percentage' => 80]),
        'ifra limit' => $limit->update(['max_percentage' => 0.8]),
        'market name' => IngredientMarketLabel::query()->where('ingredient_id', $ingredient->id)->first()->update(['declaration_name' => 'Helianthus Annuus Seed Oil']),
    };

    expect($ingredient->fresh()->output_changed_at?->toDateTimeString())->toBe('2026-11-05 09:00:00');
})->with(['inci', 'display name', 'sap', 'fatty acid', 'ifra limit', 'market name']);

it('compares a delete-and-recreate save in its final state after commit', function (): void {
    ['ingredient' => $ingredient, 'fattyAcid' => $fattyAcid] = fingerprintedIngredient();

    DB::transaction(function () use ($fattyAcid): void {
        IngredientFattyAcid::query()->where('ingredient_id', $fattyAcid->ingredient_id)->delete();
        IngredientFattyAcid::query()->create(['ingredient_id' => $fattyAcid->ingredient_id, 'fatty_acid_id' => $fattyAcid->fatty_acid_id, 'percentage' => 70]);
    });

    expect($ingredient->fresh()->output_changed_at?->toDateTimeString())->toBe('2026-11-05 09:00:00');
});
