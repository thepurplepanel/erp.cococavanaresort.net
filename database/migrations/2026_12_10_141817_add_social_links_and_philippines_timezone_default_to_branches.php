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
        Schema::table('branches', function (Blueprint $table) {
            $table->string('timezone', 64)->default('Asia/Manila')->change();
            $table->string('facebook_url', 2048)->nullable();
            $table->string('instagram_url', 2048)->nullable();
            $table->string('tiktok_url', 2048)->nullable();
            $table->string('messenger_url', 2048)->nullable();
            $table->string('whatsapp_url', 2048)->nullable();
            $table->string('viber_url', 2048)->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->dropColumn([
                'facebook_url',
                'instagram_url',
                'tiktok_url',
                'messenger_url',
                'whatsapp_url',
                'viber_url',
            ]);
            $table->string('timezone', 64)->default('UTC')->change();
        });
    }
};
