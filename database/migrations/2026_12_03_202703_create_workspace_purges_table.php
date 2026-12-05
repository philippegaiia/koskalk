<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workspace_purges', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('workspace_id')->unique();
            $table->uuid('workspace_public_id')->unique();
            $table->timestamp('paid_access_ended_at');
            $table->unsignedBigInteger('approved_by_user_id')->nullable();
            $table->timestamp('approved_at');
            $table->unsignedBigInteger('purged_by_user_id');
            $table->timestamp('purged_at');
            $table->unsignedInteger('files_queued');
            $table->timestamp('file_cleanup_completed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workspace_purges');
    }
};
