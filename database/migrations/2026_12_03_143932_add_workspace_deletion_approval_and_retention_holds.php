<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workspace_closure_reviews', function (Blueprint $table): void {
            $table->timestamp('deletion_approved_at')->nullable();
            $table->foreignId('deletion_approved_by_user_id')->nullable()->index()->constrained('users')->nullOnDelete();
        });

        Schema::create('workspace_retention_holds', function (Blueprint $table): void {
            $table->foreignId('workspace_id')->primary()->constrained()->restrictOnDelete();
            $table->foreignId('held_by_user_id')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->text('reason');
            $table->timestamp('held_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workspace_retention_holds');

        Schema::table('workspace_closure_reviews', function (Blueprint $table): void {
            $table->dropForeign(['deletion_approved_by_user_id']);
            $table->dropIndex(['deletion_approved_by_user_id']);
            $table->dropColumn(['deletion_approved_at', 'deletion_approved_by_user_id']);
        });
    }
};
