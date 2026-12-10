<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $tableNames = config('permission.table_names');
        $branchKey = config('permission.column_names.team_foreign_key');

        if (
            DB::table($tableNames['roles'])->whereNull($branchKey)->exists()
            || DB::table($tableNames['model_has_roles'])->whereNull($branchKey)->exists()
            || DB::table($tableNames['model_has_permissions'])->whereNull($branchKey)->exists()
        ) {
            throw new RuntimeException('Permission records must be assigned to a branch before branch IDs can be required.');
        }

        foreach ([
            $tableNames['roles'],
            $tableNames['model_has_roles'],
            $tableNames['model_has_permissions'],
        ] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($branchKey) {
                $table->unsignedBigInteger($branchKey)->nullable(false)->change();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $tableNames = config('permission.table_names');
        $branchKey = config('permission.column_names.team_foreign_key');

        foreach ([
            $tableNames['roles'],
            $tableNames['model_has_roles'],
            $tableNames['model_has_permissions'],
        ] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($branchKey) {
                $table->unsignedBigInteger($branchKey)->nullable()->change();
            });
        }
    }
};
