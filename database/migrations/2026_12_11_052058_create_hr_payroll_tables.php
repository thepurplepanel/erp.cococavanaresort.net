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
        Schema::create('hr_payroll_periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->string('status', 20)->default('draft');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('paid_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('payment_entry_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('payroll_liability_account_id')->nullable()->constrained('accounting_accounts')->restrictOnDelete();
            $table->foreignId('deduction_liability_account_id')->nullable()->constrained('accounting_accounts')->restrictOnDelete();
            $table->foreignId('service_charge_liability_account_id')->nullable()->constrained('accounting_accounts')->restrictOnDelete();
            $table->date('approved_on')->nullable();
            $table->date('paid_on')->nullable();
            $table->timestamps();
            $table->index(['branch_id', 'starts_on', 'ends_on']);
        });
        Schema::create('hr_payroll_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('period_id')->constrained('hr_payroll_periods')->restrictOnDelete();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->string('employee_name');
            $table->string('employee_number', 50);
            foreach (['basic', 'premium', 'bonus', 'other_earnings', 'service_charge', 'sss', 'philhealth', 'pagibig', 'tax', 'other_deductions', 'advance_repayment', 'employer_sss', 'employer_philhealth', 'employer_pagibig', 'employer_other'] as $column) {
                $table->unsignedBigInteger($column)->default(0);
            }
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['period_id', 'employee_id']);
        });
        Schema::create('hr_payroll_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('period_id')->constrained('hr_payroll_periods')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('event', 30);
            $table->json('details')->nullable();
            $table->timestamp('created_at');
        });
        Schema::create('hr_payroll_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('period_id')->constrained('hr_payroll_periods')->restrictOnDelete();
            $table->foreignId('line_id')->constrained('hr_payroll_lines')->restrictOnDelete();
            $table->json('inputs');
            $table->foreignId('submitted_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->index(['period_id', 'line_id', 'id']);
        });
        Schema::create('hr_payroll_remittances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('period_id')->constrained('hr_payroll_periods')->restrictOnDelete();
            $table->string('category', 20);
            $table->unsignedBigInteger('amount');
            $table->uuid('request_key')->unique();
            $table->date('paid_on');
            $table->foreignId('payment_method_id')->constrained('payment_methods')->restrictOnDelete();
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->index(['period_id', 'category']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('hr_payroll_remittances');
        Schema::dropIfExists('hr_payroll_snapshots');
        Schema::dropIfExists('hr_payroll_events');
        Schema::dropIfExists('hr_payroll_lines');
        Schema::dropIfExists('hr_payroll_periods');
    }
};
