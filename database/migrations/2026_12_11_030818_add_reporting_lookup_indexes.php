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
        Schema::table('folio_items', function (Blueprint $table): void {
            $table->index(['branch_id', 'posted_on'], 'report_folio_date_idx');
        });
        Schema::table('payments', function (Blueprint $table): void {
            $table->index(['branch_id', 'paid_at'], 'report_payment_date_idx');
        });
        Schema::table('reservations', function (Blueprint $table): void {
            $table->index(['branch_id', 'created_at'], 'report_reservation_date_idx');
        });
        Schema::table('reservation_rooms', function (Blueprint $table): void {
            $table->index(['branch_id', 'check_in'], 'report_room_arrival_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('folio_items', function (Blueprint $table): void {
            $table->dropIndex('report_folio_date_idx');
        });
        Schema::table('payments', function (Blueprint $table): void {
            $table->dropIndex('report_payment_date_idx');
        });
        Schema::table('reservations', function (Blueprint $table): void {
            $table->dropIndex('report_reservation_date_idx');
        });
        Schema::table('reservation_rooms', function (Blueprint $table): void {
            $table->dropIndex('report_room_arrival_idx');
        });
    }
};
