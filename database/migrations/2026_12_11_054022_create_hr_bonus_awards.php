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
        Schema::create('hr_bonus_awards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->string('category', 20);
            $table->unsignedSmallInteger('year');
            $table->unsignedBigInteger('amount');
            $table->unsignedBigInteger('basic_earned')->nullable();
            $table->unsignedBigInteger('estimate')->nullable();
            $table->string('reason');
            $table->string('status', 20)->default('pending');
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('review_reason')->nullable();
            $table->timestamps();
            $table->index(['branch_id', 'employee_id', 'year', 'category']);
        });
        Schema::table('hr_payroll_lines', function (Blueprint $table) {
            $table->foreignId('bonus_award_id')->nullable()->constrained('hr_bonus_awards')->restrictOnDelete();
        });
        Schema::create('hr_bonus_award_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('award_id')->constrained('hr_bonus_awards')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('event', 20);
            $table->string('reason')->nullable();
            $table->timestamp('created_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('hr_bonus_award_events');
        Schema::table('hr_payroll_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('bonus_award_id');
        });
        Schema::dropIfExists('hr_bonus_awards');
    }
};
