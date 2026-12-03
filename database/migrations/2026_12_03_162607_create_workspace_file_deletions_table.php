<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workspace_file_deletions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('workspace_id');
            $table->string('disk', 64);
            $table->text('path');
            $table->char('file_fingerprint', 64);
            $table->unsignedInteger('attempts')->default(0);
            $table->uuid('lease_token')->nullable();
            $table->timestamp('available_at');

            $table->unique(['workspace_id', 'file_fingerprint'], 'workspace_file_deletions_workspace_file_unique');
            $table->index(['available_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workspace_file_deletions');
    }
};
