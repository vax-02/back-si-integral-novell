<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('institutions', function (Blueprint $table) {
            $table->string('facebook', 255)->nullable()->after('rm');
            $table->string('tiktok', 255)->nullable()->after('facebook');
            $table->string('whatsapp', 255)->nullable()->after('tiktok');
            $table->string('instagram', 255)->nullable()->after('whatsapp');
        });
    }

    public function down(): void
    {
        Schema::table('institutions', function (Blueprint $table) {
            $table->dropColumn(['facebook', 'tiktok', 'whatsapp', 'instagram']);
        });
    }
};
