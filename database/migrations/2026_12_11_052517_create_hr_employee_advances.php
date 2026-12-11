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
        Schema::create('hr_employee_advances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('amount');
            $table->string('status', 20)->default('pending');
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('review_reason')->nullable();
            $table->date('issued_on')->nullable();
            $table->foreignId('receivable_account_id')->nullable()->constrained('accounting_accounts')->restrictOnDelete();
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('reversal_entry_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('voided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->date('voided_on')->nullable();
            $table->string('void_reason')->nullable();
            $table->timestamps();
            $table->index(['branch_id', 'employee_id', 'status']);
        });
        Schema::table('hr_payroll_lines', function (Blueprint $table) {
            $table->foreignId('advance_id')->nullable()->constrained('hr_employee_advances')->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('hr_payroll_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('advance_id');
        });
        Schema::dropIfExists('hr_employee_advances');
    }
};
