<?php

use App\Services\IngredientOutputFingerprint;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Formula review alerts now follow changes to the ingredient data that feeds
 * formula output. Existing ingredients get a baseline fingerprint and no change
 * time, so alerts raised by unrelated saves before this release are cleared.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ingredients', function (Blueprint $table): void {
            $table->string('output_fingerprint', 64)->nullable();
            $table->timestamp('output_changed_at')->nullable();
        });

        $fingerprints = app(IngredientOutputFingerprint::class);

        DB::table('ingredients')->orderBy('id')->select('id')->chunkById(200, function ($ingredients) use ($fingerprints): void {
            foreach ($ingredients as $ingredient) {
                DB::table('ingredients')
                    ->where('id', $ingredient->id)
                    ->update(['output_fingerprint' => $fingerprints->fingerprint((int) $ingredient->id)]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('ingredients', function (Blueprint $table): void {
            $table->dropColumn(['output_fingerprint', 'output_changed_at']);
        });
    }
};
