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
        Schema::table('branch_user', function (Blueprint $table) {
            $table->index(['user_id', 'branch_id'], 'branch_user_user_branch_index');
        });

        Schema::table('activity_log', function (Blueprint $table) {
            $table->index(['branch_id', 'created_at'], 'activity_log_branch_created_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('activity_log', function (Blueprint $table) {
            $table->dropIndex('activity_log_branch_created_index');
        });

        Schema::table('branch_user', function (Blueprint $table) {
            $table->dropIndex('branch_user_user_branch_index');
        });
    }
};
