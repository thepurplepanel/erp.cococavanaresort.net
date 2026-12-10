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
        Schema::create('cancellation_policies', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->unsignedSmallInteger('free_cancel_days')->default(0);
            $table->enum('penalty_type', ['none', 'nights', 'percent', 'fixed'])->default('none');
            $table->unsignedBigInteger('penalty_value')->default(0);
            $table->unsignedBigInteger('no_show_penalty')->default(0);
            $table->timestamps();
            $table->unique(['branch_id', 'id']);
        });

        Schema::create('rate_plans', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('cancellation_policy_id')->nullable();
            $table->string('name');
            $table->string('code');
            $table->enum('type', ['rack', 'promo', 'package'])->default('rack');
            $table->enum('meal_plan', ['room_only', 'breakfast', 'half_board', 'full_board', 'all_inclusive'])
                ->default('room_only');
            $table->boolean('is_public')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['branch_id', 'code']);
            $table->unique(['branch_id', 'id']);
            $table->foreign(['branch_id', 'cancellation_policy_id'])
                ->references(['branch_id', 'id'])
                ->on('cancellation_policies')
                ->restrictOnDelete();
        });

        Schema::create('promo_codes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('rate_plan_id');
            $table->string('code');
            $table->enum('discount_type', ['percent', 'fixed']);
            $table->unsignedInteger('discount_value');
            $table->date('valid_from')->nullable();
            $table->date('valid_to')->nullable();
            $table->unsignedInteger('usage_limit')->nullable();
            $table->unsignedInteger('used_count')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['branch_id', 'code']);
            $table->foreign(['branch_id', 'rate_plan_id'])
                ->references(['branch_id', 'id'])
                ->on('rate_plans')
                ->restrictOnDelete();
        });

        Schema::create('rates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('room_id')->nullable();
            $table->unsignedBigInteger('room_type_id')->nullable();
            $table->unsignedBigInteger('rate_plan_id');
            $table->enum('stay_type', ['night', 'day']);
            $table->date('start_date');
            $table->date('end_date');
            $table->unsignedTinyInteger('days_of_week')->default(127);
            $table->unsignedBigInteger('price');
            $table->timestamps();
            $table->unique(['branch_id', 'id']);
            $table->index(['room_id', 'stay_type', 'start_date', 'end_date'], 'rates_room_stay_dates_index');
            $table->index(
                ['room_type_id', 'rate_plan_id', 'stay_type', 'start_date', 'end_date'],
                'rates_type_plan_stay_dates_index',
            );
            $table->foreign(['branch_id', 'room_id'])
                ->references(['branch_id', 'id'])
                ->on('rooms')
                ->restrictOnDelete();
            $table->foreign(['branch_id', 'room_type_id'])
                ->references(['branch_id', 'id'])
                ->on('room_types')
                ->restrictOnDelete();
            $table->foreign(['branch_id', 'rate_plan_id'])
                ->references(['branch_id', 'id'])
                ->on('rate_plans')
                ->restrictOnDelete();
        });

        Schema::create('rate_restrictions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('room_id')->nullable();
            $table->unsignedBigInteger('room_type_id')->nullable();
            $table->unsignedBigInteger('rate_plan_id')->nullable();
            $table->enum('stay_type', ['night', 'day']);
            $table->date('start_date');
            $table->date('end_date');
            $table->unsignedSmallInteger('min_stay')->nullable();
            $table->unsignedSmallInteger('max_stay')->nullable();
            $table->boolean('closed')->default(false);
            $table->boolean('closed_to_arrival')->default(false);
            $table->boolean('closed_to_departure')->default(false);
            $table->timestamps();
            $table->index(['room_id', 'room_type_id', 'start_date', 'end_date'], 'rate_restrictions_scope_dates_index');
            $table->foreign(['branch_id', 'room_id'])
                ->references(['branch_id', 'id'])
                ->on('rooms')
                ->restrictOnDelete();
            $table->foreign(['branch_id', 'room_type_id'])
                ->references(['branch_id', 'id'])
                ->on('room_types')
                ->restrictOnDelete();
            $table->foreign(['branch_id', 'rate_plan_id'])
                ->references(['branch_id', 'id'])
                ->on('rate_plans')
                ->restrictOnDelete();
        });

        Schema::create('tax_rules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->enum('kind', ['tax', 'service']);
            $table->unsignedInteger('rate_bps');
            $table->enum('applies_to', ['room', 'outlet', 'all'])->default('room');
            $table->boolean('is_inclusive')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['branch_id', 'name']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tax_rules');
        Schema::dropIfExists('rate_restrictions');
        Schema::dropIfExists('rates');
        Schema::dropIfExists('promo_codes');
        Schema::dropIfExists('rate_plans');
        Schema::dropIfExists('cancellation_policies');
    }
};
