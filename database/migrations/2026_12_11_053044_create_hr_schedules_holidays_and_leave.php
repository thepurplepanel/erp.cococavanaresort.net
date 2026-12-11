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
        Schema::create('hr_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->date('work_date');
            $table->boolean('is_rest_day');
            $table->string('starts_at', 5)->nullable();
            $table->string('ends_at', 5)->nullable();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['branch_id', 'employee_id', 'work_date'], 'hr_schedule_employee_date_unique');
        });
        Schema::create('hr_schedule_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('schedule_id')->constrained('hr_schedules')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->json('before')->nullable();
            $table->json('after');
            $table->timestamp('created_at');
        });
        Schema::create('hr_holidays', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->date('holiday_date');
            $table->string('name', 100);
            $table->string('kind', 30);
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('void_reason')->nullable();
            $table->timestamp('created_at');
            $table->index(['branch_id', 'holiday_date'], 'hr_holiday_branch_date');
        });
        Schema::create('hr_leave_allowances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('year');
            $table->string('leave_type', 50);
            $table->unsignedInteger('half_days');
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['branch_id', 'employee_id', 'year', 'leave_type'], 'hr_leave_allowance_unique');
        });
        Schema::create('hr_leave_allowance_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('allowance_id')->constrained('hr_leave_allowances')->restrictOnDelete();
            $table->unsignedInteger('previous_half_days')->nullable();
            $table->unsignedInteger('new_half_days');
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
        });
        Schema::create('hr_leave_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->string('leave_type', 50);
            $table->date('starts_on');
            $table->date('ends_on');
            $table->unsignedInteger('half_days');
            $table->string('status', 20);
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('review_reason')->nullable();
            $table->timestamps();
            $table->index(['branch_id', 'employee_id', 'starts_on', 'ends_on'], 'hr_leave_employee_dates');
        });
        Schema::create('hr_leave_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_id')->constrained('hr_leave_requests')->restrictOnDelete();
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
        Schema::dropIfExists('hr_leave_events');
        Schema::dropIfExists('hr_leave_requests');
        Schema::dropIfExists('hr_leave_allowance_events');
        Schema::dropIfExists('hr_leave_allowances');
        Schema::dropIfExists('hr_holidays');
        Schema::dropIfExists('hr_schedule_events');
        Schema::dropIfExists('hr_schedules');
    }
};
