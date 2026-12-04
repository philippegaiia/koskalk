<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Tracks when the ingredient data that feeds formula output last changed.
 *
 * The fingerprint covers label names, soap chemistry and compliance data only.
 * Guidance, images, notes, taxonomy, review marks and enrichment bookkeeping are
 * left out, and a save that rewrites rows without changing them leaves the
 * fingerprint, and so `output_changed_at`, untouched.
 */
class IngredientOutputFingerprint
{
    /** @var array<int, true> */
    private array $pending = [];

    /**
     * Recompute once the surrounding transaction commits, so delete-and-recreate
     * saves are compared in their final state.
     */
    public function queue(mixed $ingredientId): void
    {
        $ingredientId = (int) $ingredientId;

        if ($ingredientId <= 0 || isset($this->pending[$ingredientId])) {
            return;
        }

        $this->pending[$ingredientId] = true;

        DB::afterRollBack(function () use ($ingredientId): void {
            unset($this->pending[$ingredientId]);
        });
        DB::afterCommit(function () use ($ingredientId): void {
            unset($this->pending[$ingredientId]);
            $this->refresh($ingredientId);
        });
    }

    /**
     * Store the current fingerprint and return whether the output data changed.
     * A first fingerprint is a baseline, not a change.
     */
    public function refresh(int $ingredientId): bool
    {
        $stored = DB::table('ingredients')->where('id', $ingredientId)->first(['output_fingerprint']);

        if ($stored === null) {
            return false;
        }

        $fingerprint = $this->fingerprint($ingredientId);

        if ($stored->output_fingerprint === $fingerprint) {
            return false;
        }

        $isChange = $stored->output_fingerprint !== null;

        DB::table('ingredients')->where('id', $ingredientId)->update([
            'output_fingerprint' => $fingerprint,
            ...($isChange ? ['output_changed_at' => now()] : []),
        ]);

        return $isChange;
    }

    public function fingerprint(int $ingredientId): string
    {
        return hash('sha256', json_encode($this->outputData($ingredientId), JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>
     */
    public function outputData(int $ingredientId): array
    {
        $ingredient = DB::table('ingredients')->where('id', $ingredientId)->first([
            'display_name',
            'inci_name',
            'soap_inci_naoh_name',
            'soap_inci_koh_name',
            'saponification_name',
            'category',
            'is_soap_saponification_trusted',
            'requires_aromatic_compliance',
            'liquid_soap_neutralizer',
        ]);
        $certificates = DB::table('ifra_certificates')
            ->where('ingredient_id', $ingredientId)
            ->where('is_current', true)
            ->orderBy('id')
            ->get(['id', 'ifra_amendment_id', 'peroxide_value']);
        $limits = DB::table('ifra_certificate_limits')
            ->whereIn('ifra_certificate_id', $certificates->pluck('id'))
            ->get(['ifra_certificate_id', 'ifra_product_category_id', 'max_percentage'])
            ->groupBy('ifra_certificate_id');

        return [
            'names' => [
                'display' => $ingredient?->display_name,
                'display_fr' => DB::table('ingredient_translations')->where('ingredient_id', $ingredientId)->where('locale', 'fr')->value('display_name'),
                'inci' => $ingredient?->inci_name,
                'soap_inci_naoh' => $ingredient?->soap_inci_naoh_name,
                'soap_inci_koh' => $ingredient?->soap_inci_koh_name,
                'saponification' => $ingredient?->saponification_name,
                'markets' => DB::table('ingredient_market_labels')
                    ->where('ingredient_id', $ingredientId)
                    ->get(['market_code', 'declaration_name', 'effective_from', 'effective_until'])
                    ->map(fn (object $label): array => [$label->market_code, $label->declaration_name, $label->effective_from, $label->effective_until])
                    ->sort()
                    ->values()
                    ->all(),
            ],
            'chemistry' => [
                'category' => $ingredient?->category,
                'soap_trusted' => (bool) ($ingredient?->is_soap_saponification_trusted ?? false),
                'liquid_soap_neutralizer' => $ingredient?->liquid_soap_neutralizer,
                'koh_sap' => $this->decimal(DB::table('ingredient_sap_profiles')->where('ingredient_id', $ingredientId)->value('koh_sap_value')),
                'fatty_acids' => $this->pairs('ingredient_fatty_acids', $ingredientId, 'fatty_acid_id', 'percentage'),
            ],
            'compliance' => [
                'aromatic' => (bool) ($ingredient?->requires_aromatic_compliance ?? false),
                'allergens' => $this->pairs('ingredient_allergen_entries', $ingredientId, 'allergen_id', 'concentration_percent'),
                'substances' => DB::table('ingredient_substance_entries')
                    ->where('ingredient_id', $ingredientId)
                    ->get(['substance_id', 'concentration_percent', 'concentration_source'])
                    ->map(fn (object $entry): array => [(int) $entry->substance_id, $this->decimal($entry->concentration_percent), $entry->concentration_source])
                    ->sort()
                    ->values()
                    ->all(),
                'components' => $this->pairs('ingredient_components', $ingredientId, 'component_ingredient_id', 'percentage_in_parent'),
                'ifra' => $certificates
                    ->map(fn (object $certificate): array => [
                        'amendment' => $certificate->ifra_amendment_id === null ? null : (int) $certificate->ifra_amendment_id,
                        'peroxide' => $this->decimal($certificate->peroxide_value),
                        'limits' => collect($limits->get($certificate->id, []))
                            ->map(fn (object $limit): array => [(int) $limit->ifra_product_category_id, $this->decimal($limit->max_percentage)])
                            ->sort()
                            ->values()
                            ->all(),
                    ])
                    ->sortBy(fn (array $certificate): string => json_encode($certificate, JSON_THROW_ON_ERROR))
                    ->values()
                    ->all(),
            ],
        ];
    }

    /**
     * @return list<array{0: int|null, 1: string|null}>
     */
    private function pairs(string $table, int $ingredientId, string $keyColumn, string $valueColumn): array
    {
        return DB::table($table)
            ->where('ingredient_id', $ingredientId)
            ->get([$keyColumn, $valueColumn])
            ->map(fn (object $row): array => [$row->{$keyColumn} === null ? null : (int) $row->{$keyColumn}, $this->decimal($row->{$valueColumn})])
            ->sort()
            ->values()
            ->all();
    }

    private function decimal(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return rtrim(rtrim(number_format((float) $value, 6, '.', ''), '0'), '.');
    }
}
