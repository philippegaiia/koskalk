<?php

use App\Models\InterfaceTranslation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;

/**
 * The workbench link and the saved sheet page now share the "Formula sheet" name.
 * The catalogue import keeps existing database values, so this swaps only the
 * values that still match the previously shipped wording; administrator edits stay.
 */
return new class extends Migration
{
    /**
     * @var array<string, array<string, array{old: string, new: string}>>
     */
    private const RENAMES = [
        'workbench|header.product_sheet' => [
            'de' => ['old' => 'Produktblatt', 'new' => 'Formelblatt'],
            'es' => ['old' => 'Ficha del producto', 'new' => 'Ficha de fórmula'],
            'fr' => ['old' => 'Fiche produit', 'new' => 'Fiche de formule'],
            'it' => ['old' => 'Scheda prodotto', 'new' => 'Scheda formula'],
            'nl' => ['old' => 'Productblad', 'new' => 'Formuleblad'],
            'pt_BR' => ['old' => 'Ficha do produto', 'new' => 'Ficha de fórmula'],
        ],
        'formula_documents|title' => [
            'de' => ['old' => 'Rezepturblatt', 'new' => 'Formelblatt'],
            'pt_BR' => ['old' => 'Ficha da fórmula', 'new' => 'Ficha de fórmula'],
        ],
    ];

    public function up(): void
    {
        $this->swap('old', 'new');
    }

    public function down(): void
    {
        $this->swap('new', 'old');
    }

    private function swap(string $from, string $to): void
    {
        foreach (self::RENAMES as $groupKey => $locales) {
            [$group, $key] = explode('|', $groupKey);
            $translation = InterfaceTranslation::query()->where('group', $group)->where('key', $key)->first();

            if ($translation === null) {
                continue;
            }

            $text = $translation->text ?? [];
            $changedLocales = [];

            foreach ($locales as $locale => $values) {
                if (($text[$locale] ?? null) === $values[$from]) {
                    $text[$locale] = $values[$to];
                    $changedLocales[] = $locale;
                }
            }

            if ($changedLocales === []) {
                continue;
            }

            $translation->forceFill(['text' => $text])->save();

            foreach ($changedLocales as $locale) {
                Cache::forget(InterfaceTranslation::getCacheKey($group, $locale));
            }
        }
    }
};
