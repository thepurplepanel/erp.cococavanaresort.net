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
        Schema::create('hr_employment_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->date('effective_on');
            $table->string('position', 100);
            $table->string('employment_type', 100);
            $table->string('status', 20);
            $table->string('reason');
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->index(['branch_id', 'employee_id', 'effective_on', 'id'], 'hr_employment_history_lookup');
        });
        Schema::create('hr_salary_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->date('effective_on');
            $table->unsignedBigInteger('rate');
            $table->string('rate_unit', 20);
            $table->string('reason');
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->index(['branch_id', 'employee_id', 'effective_on', 'id'], 'hr_salary_history_lookup');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('hr_salary_changes');
        Schema::dropIfExists('hr_employment_changes');
    }
};
