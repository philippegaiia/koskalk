<?php

namespace App\Models\Concerns;

use App\Services\IngredientOutputFingerprint;
use Illuminate\Database\Eloquent\Model;

/**
 * Queues an output-fingerprint check for the owning ingredient whenever a row
 * that may feed formula output is saved or deleted.
 */
trait RefreshesIngredientOutputFingerprint
{
    protected static function bootRefreshesIngredientOutputFingerprint(): void
    {
        $queue = function (Model $model): void {
            app(IngredientOutputFingerprint::class)->queue($model->outputFingerprintIngredientId());
        };

        static::saved($queue);
        static::deleted($queue);
    }

    public function outputFingerprintIngredientId(): ?int
    {
        $ingredientId = $this->getAttribute('ingredient_id');

        return $ingredientId === null ? null : (int) $ingredientId;
    }
}
