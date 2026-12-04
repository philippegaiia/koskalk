<?php

namespace App\Models;

use App\Models\Concerns\RefreshesIngredientOutputFingerprint;
use Database\Factories\IngredientAllergenEntryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'ingredient_id',
    'allergen_id',
    'concentration_percent',
    'source_notes',
    'source_data',
])]
class IngredientAllergenEntry extends Model
{
    /** @use HasFactory<IngredientAllergenEntryFactory> */
    use HasFactory;

    use RefreshesIngredientOutputFingerprint;

    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Ingredient::class);
    }

    public function allergen(): BelongsTo
    {
        return $this->belongsTo(Allergen::class);
    }

    protected function casts(): array
    {
        return [
            'concentration_percent' => 'decimal:5',
            'source_data' => 'array',
        ];
    }
}
