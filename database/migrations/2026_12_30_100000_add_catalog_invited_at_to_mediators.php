<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Когда медиатору отправили приглашение в каталог (один раз на человека)
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mediators', function (Blueprint $table) {
            $table->timestamp('catalog_invited_at')->nullable()->after('catalog_consent_at');
        });
    }

    public function down(): void
    {
        Schema::table('mediators', function (Blueprint $table) {
            $table->dropColumn('catalog_invited_at');
        });
    }
};
