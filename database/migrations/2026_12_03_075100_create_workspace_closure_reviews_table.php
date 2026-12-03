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
        Schema::create('workspace_closure_reviews', function (Blueprint $table) {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->timestamp('paid_access_ended_at');
            $table->foreignId('reviewed_by_user_id')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->string('outcome', 32);
            $table->date('last_contacted_on')->nullable();
            $table->date('follow_up_on')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['workspace_id', 'paid_access_ended_at'], 'workspace_closure_reviews_paid_period_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('workspace_closure_reviews');
    }
};
