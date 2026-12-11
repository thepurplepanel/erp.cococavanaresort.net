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
        Schema::create('report_occupancy_snapshots', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->date('business_date');
            $table->unsignedInteger('sellable_rooms');
            $table->unsignedInteger('occupied_rooms');
            $table->unsignedInteger('unavailable_occupied_rooms');
            $table->unsignedInteger('out_of_order_rooms');
            $table->unsignedInteger('blocked_rooms');
            $table->unsignedInteger('inactive_rooms');
            $table->unsignedInteger('day_only_rooms');
            $table->unsignedInteger('manual_blocked_rooms');
            $table->timestamp('captured_at');
            $table->unique(['branch_id', 'business_date']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('report_occupancy_snapshots');
    }
};
