<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->setOwnerDeleteRule('restrict');
    }

    public function down(): void
    {
        $this->setOwnerDeleteRule('cascade');
    }

    private function setOwnerDeleteRule(string $rule): void
    {
        Schema::table('workspaces', function (Blueprint $table) use ($rule): void {
            $table->dropForeign(['owner_user_id']);
            $table->foreign('owner_user_id')->references('id')->on('users')->onDelete($rule);
        });
    }
};
