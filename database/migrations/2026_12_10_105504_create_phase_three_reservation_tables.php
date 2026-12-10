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
        Schema::table('promo_codes', function (Blueprint $table): void {
            $table->unique(['branch_id', 'id']);
        });

        Schema::create('guests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->string('first_name');
            $table->string('last_name');
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('nationality', 100)->nullable();
            $table->string('id_type', 100)->nullable();
            $table->string('id_number', 100)->nullable();
            $table->date('birth_date')->nullable();
            $table->text('address')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['organization_id', 'id']);
            $table->index(['organization_id', 'last_name', 'first_name']);
            $table->index(['organization_id', 'email']);
        });

        Schema::create('companies', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->string('name');
            $table->enum('type', ['corporate', 'agent']);
            $table->string('tax_id')->nullable();
            $table->string('contact_name')->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->unsignedBigInteger('credit_limit')->default(0);
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['organization_id', 'id']);
            $table->index(['organization_id', 'name']);
        });

        Schema::create('reservations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->string('code')->unique();
            $table->foreignId('guest_id')->constrained()->restrictOnDelete();
            $table->foreignId('company_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('promo_code_id')->nullable();
            $table->enum('source', ['walk_in', 'phone', 'website', 'ota', 'agent', 'corporate']);
            $table->enum('status', ['pending', 'confirmed', 'checked_in', 'checked_out', 'cancelled', 'no_show'])
                ->default('pending');
            $table->date('check_in');
            $table->date('check_out');
            $table->unsignedTinyInteger('adults')->default(1);
            $table->unsignedTinyInteger('children')->default(0);
            $table->unsignedBigInteger('total_amount')->default(0);
            $table->unsignedBigInteger('discount_amount')->default(0);
            $table->unsignedBigInteger('deposit_required')->default(0);
            $table->text('special_requests')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['branch_id', 'id']);
            $table->index(['branch_id', 'status', 'check_in']);
            $table->index('guest_id');
            $table->foreign(['branch_id', 'promo_code_id'])
                ->references(['branch_id', 'id'])
                ->on('promo_codes')
                ->restrictOnDelete();
        });

        Schema::create('reservation_rooms', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('reservation_id');
            $table->unsignedBigInteger('room_id');
            $table->unsignedBigInteger('rate_plan_id');
            $table->enum('stay_type', ['night', 'day']);
            $table->date('check_in');
            $table->date('check_out');
            $table->unsignedTinyInteger('adults')->default(1);
            $table->unsignedTinyInteger('children')->default(0);
            $table->unsignedTinyInteger('infants')->default(0);
            $table->unsignedTinyInteger('extra_adults')->default(0);
            $table->unsignedTinyInteger('extra_children')->default(0);
            $table->unsignedBigInteger('extra_amount')->default(0);
            $table->unsignedBigInteger('total_amount')->default(0);
            $table->enum('status', ['reserved', 'assigned', 'in_house', 'completed', 'cancelled'])
                ->default('reserved');
            $table->timestamps();
            $table->unique(['branch_id', 'id']);
            $table->index('reservation_id');
            $table->index(['room_id', 'check_in']);
            $table->foreign(['branch_id', 'reservation_id'])
                ->references(['branch_id', 'id'])
                ->on('reservations')
                ->cascadeOnDelete();
            $table->foreign(['branch_id', 'room_id'])
                ->references(['branch_id', 'id'])
                ->on('rooms')
                ->restrictOnDelete();
            $table->foreign(['branch_id', 'rate_plan_id'])
                ->references(['branch_id', 'id'])
                ->on('rate_plans')
                ->restrictOnDelete();
        });

        Schema::create('reservation_guests', function (Blueprint $table): void {
            $table->unsignedBigInteger('reservation_room_id');
            $table->foreignId('guest_id')->constrained()->restrictOnDelete();
            $table->boolean('is_primary')->default(false);
            $table->primary(['reservation_room_id', 'guest_id']);
            $table->foreign('reservation_room_id')
                ->references('id')
                ->on('reservation_rooms')
                ->cascadeOnDelete();
            $table->index(['guest_id', 'is_primary']);
        });

        Schema::create('room_blocks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('room_id');
            $table->date('block_date');
            $table->enum('period', ['am', 'pm']);
            $table->unsignedBigInteger('reservation_room_id')->nullable();
            $table->timestamps();
            $table->unique(['room_id', 'block_date', 'period']);
            $table->index(['branch_id', 'block_date']);
            $table->foreign(['branch_id', 'room_id'])
                ->references(['branch_id', 'id'])
                ->on('rooms')
                ->cascadeOnDelete();
            $table->foreign(['branch_id', 'reservation_room_id'])
                ->references(['branch_id', 'id'])
                ->on('reservation_rooms')
                ->cascadeOnDelete();
        });

        Schema::create('room_nights', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('room_id');
            $table->date('stay_date');
            $table->unsignedBigInteger('reservation_room_id');
            $table->unsignedBigInteger('rate_amount');
            $table->enum('status', ['held', 'occupied', 'blocked'])->default('held');
            $table->timestamps();
            $table->unique(['reservation_room_id', 'stay_date']);
            $table->index(['branch_id', 'stay_date']);
            $table->foreign(['branch_id', 'room_id'])
                ->references(['branch_id', 'id'])
                ->on('rooms')
                ->cascadeOnDelete();
            $table->foreign(['branch_id', 'reservation_room_id'])
                ->references(['branch_id', 'id'])
                ->on('reservation_rooms')
                ->cascadeOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('room_nights');
        Schema::dropIfExists('room_blocks');
        Schema::dropIfExists('reservation_guests');
        Schema::dropIfExists('reservation_rooms');
        Schema::dropIfExists('reservations');
        Schema::dropIfExists('companies');
        Schema::dropIfExists('guests');

        Schema::table('promo_codes', function (Blueprint $table): void {
            $table->dropUnique(['branch_id', 'id']);
        });
    }
};
