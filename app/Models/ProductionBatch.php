<?php

namespace App\Models;

use App\Models\Concerns\HasPublicId;
use App\Services\RecipeWorkbenchPhaseBlueprints;
use Database\Factories\ProductionBatchFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'user_id',
    'workspace_id',
    'recipe_id',
    'recipe_version_id',
    'product_size_id',
    'product_size_label_snapshot',
    'recipe_name',
    'recipe_version_number',
    'product_family_slug',
    'production_batch_number',
    'manufacture_date',
    'batch_basis_label',
    'batch_basis_value',
    'batch_basis_unit',
    'units_produced',
    'currency',
    'ingredient_total',
    'packaging_total',
    'total_cost',
    'cost_per_unit',
    'has_unpriced_rows',
    'production_notes',
])]
class ProductionBatch extends Model
{
    /** @use HasFactory<ProductionBatchFactory> */
    use HasFactory;

    use HasPublicId;

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function recipe(): BelongsTo
    {
        return $this->belongsTo(Recipe::class);
    }

    public function productSize(): BelongsTo
    {
        return $this->belongsTo(ProductSize::class);
    }

    public function recipeVersion(): BelongsTo
    {
        return $this->belongsTo(RecipeVersion::class);
    }

    /**
     * Soap phases follow the workbench costing order; authored phases with no
     * fixed place (cosmetic phases) come after them in the order they were recorded.
     */
    public function ingredients(): HasMany
    {
        $phaseOrder = RecipeWorkbenchPhaseBlueprints::costingPhaseOrder();
        $cases = implode(' ', array_fill(0, count($phaseOrder), 'WHEN ? THEN ?'));
        $bindings = collect($phaseOrder)->flatMap(fn (string $key, int $rank): array => [$key, $rank])->all();

        return $this->hasMany(ProductionBatchIngredient::class)
            ->orderByRaw("CASE phase_key {$cases} ELSE ? END", [...$bindings, count($phaseOrder)])
            ->orderBy('id');
    }

    public function packagingItems(): HasMany
    {
        return $this->hasMany(ProductionBatchPackagingItem::class)->orderBy('position');
    }

    /**
     * The batch basis label in the interface language. Batches store the
     * English label they were recorded with; known labels are translated
     * when shown and anything else is displayed as recorded.
     */
    public function localizedBatchBasisLabel(): string
    {
        return match ($this->batch_basis_label) {
            'Oil quantity' => __('formula_documents.scale.oil_quantity'),
            'Total batch quantity' => __('formula_documents.scale.total_batch_quantity'),
            default => (string) $this->batch_basis_label,
        };
    }

    protected function casts(): array
    {
        return [
            'manufacture_date' => 'date',
            'batch_basis_value' => 'decimal:3',
            'units_produced' => 'integer',
            'ingredient_total' => 'decimal:4',
            'packaging_total' => 'decimal:4',
            'total_cost' => 'decimal:4',
            'cost_per_unit' => 'decimal:4',
            'has_unpriced_rows' => 'boolean',
        ];
    }
}
