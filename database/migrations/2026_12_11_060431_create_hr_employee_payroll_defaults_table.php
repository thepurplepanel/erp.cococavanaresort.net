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
        Schema::create('hr_employee_payroll_defaults', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->date('effective_on');
            foreach (['basic', 'sss', 'philhealth', 'pagibig', 'tax', 'employer_sss', 'employer_philhealth', 'employer_pagibig'] as $field) {
                $table->unsignedBigInteger($field)->default(0);
            }
            $table->string('reason');
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->index(['branch_id', 'employee_id', 'effective_on'], 'hr_payroll_defaults_lookup');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('hr_employee_payroll_defaults');
    }
};
