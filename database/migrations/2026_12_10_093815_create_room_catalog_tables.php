<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('room_types', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('code');
            $table->text('description')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['branch_id', 'code']);
            $table->unique(['branch_id', 'id']);
        });

        Schema::create('rooms', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('room_type_id')->nullable();
            $table->string('name');
            $table->string('number');
            $table->string('floor')->nullable();
            $table->string('building')->nullable();
            $table->text('description')->nullable();
            $table->unsignedTinyInteger('max_adults')->default(2);
            $table->unsignedTinyInteger('max_children')->default(0);
            $table->unsignedTinyInteger('max_occupancy')->default(2);
            $table->unsignedBigInteger('base_rate')->default(0);
            $table->unsignedTinyInteger('included_max')->default(2);
            $table->unsignedBigInteger('extra_adult_fee')->default(0);
            $table->unsignedBigInteger('extra_child_fee')->default(0);
            $table->enum('stay_types', ['night', 'day', 'both'])->default('night');
            $table->enum('status', ['available', 'out_of_order', 'blocked'])->default('available');
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['branch_id', 'number']);
            $table->unique(['branch_id', 'id']);
            $table->index(['branch_id', 'status', 'is_active']);
            $table->foreign(['branch_id', 'room_type_id'])
                ->references(['branch_id', 'id'])
                ->on('room_types')
                ->restrictOnDelete();
        });

        Schema::create('amenities', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('icon')->nullable();
            $table->timestamps();
            $table->unique(['branch_id', 'name']);
            $table->unique(['branch_id', 'id']);
        });

        Schema::create('amenity_room', function (Blueprint $table): void {
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('room_id');
            $table->unsignedBigInteger('amenity_id');
            $table->primary(['branch_id', 'room_id', 'amenity_id']);
            $table->foreign(['branch_id', 'room_id'])
                ->references(['branch_id', 'id'])
                ->on('rooms')
                ->cascadeOnDelete();
            $table->foreign(['branch_id', 'amenity_id'])
                ->references(['branch_id', 'id'])
                ->on('amenities')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('amenity_room');
        Schema::dropIfExists('amenities');
        Schema::dropIfExists('rooms');
        Schema::dropIfExists('room_types');
    }
};
