<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('recipe_versions')->select('recipe_id')->groupBy('recipe_id')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('Duplicate formula rows remain. Run recipes:collapse-formula-versions --apply before migrating.');
        }

        Schema::table('recipe_versions', function (Blueprint $table): void {
            $table->unique('recipe_id');
        });
    }

    public function down(): void
    {
        Schema::table('recipe_versions', function (Blueprint $table): void {
            $table->dropUnique(['recipe_id']);
        });
    }
};
