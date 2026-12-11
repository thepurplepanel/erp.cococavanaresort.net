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
        Schema::create('hr_employee_private_details', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete()->unique();
            foreach (['birth_date', 'address', 'sss_number', 'philhealth_number', 'pagibig_number', 'tax_number', 'bank_name', 'bank_account', 'emergency_name', 'emergency_phone'] as $column) {
                $table->text($column)->nullable();
            }
            $table->foreignId('updated_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });
        Schema::create('hr_employee_private_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('private_details_id')->constrained('hr_employee_private_details')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->json('fields');
            $table->timestamp('created_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('hr_employee_private_events');
        Schema::dropIfExists('hr_employee_private_details');
    }
};
