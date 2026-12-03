<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('product_collections', function (Blueprint $table): void {
            $table->index('workspace_id');
        });
        Schema::table('workspace_ingredient_codes', function (Blueprint $table): void {
            $table->index('ingredient_id');
        });
        Schema::table('stock_lot_cost_adjustments', function (Blueprint $table): void {
            $table->index('stock_lot_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('stock_lot_cost_adjustments', function (Blueprint $table): void {
            $table->dropIndex(['stock_lot_id']);
        });
        Schema::table('workspace_ingredient_codes', function (Blueprint $table): void {
            $table->dropIndex(['ingredient_id']);
        });
        Schema::table('product_collections', function (Blueprint $table): void {
            $table->dropIndex(['workspace_id']);
        });
    }
};
