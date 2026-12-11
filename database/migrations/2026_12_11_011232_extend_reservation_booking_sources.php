<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('reservations', function (Blueprint $table): void {
            $table->enum('source', [
                'walk_in', 'phone', 'website', 'ota', 'agent', 'corporate',
                'facebook', 'instagram', 'tiktok', 'messenger', 'whatsapp', 'viber',
            ])->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $originalSources = ['walk_in', 'phone', 'website', 'ota', 'agent', 'corporate'];

        if (DB::table('reservations')->whereNotIn('source', $originalSources)->exists()) {
            throw new RuntimeException('Cannot remove social booking sources while reservations use them.');
        }

        Schema::table('reservations', function (Blueprint $table) use ($originalSources): void {
            $table->enum('source', $originalSources)->change();
        });
    }
};
