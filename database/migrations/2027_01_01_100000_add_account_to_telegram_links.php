<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Какой аккаунт Telegram подключён: имя и @username показываем в профиле, чтобы чужой подключённый чат было видно
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telegram_links', function (Blueprint $table) {
            $table->string('tg_name', 128)->nullable()->after('chat_id');
            $table->string('tg_username', 64)->nullable()->after('tg_name');
        });
    }

    public function down(): void
    {
        Schema::table('telegram_links', function (Blueprint $table) {
            $table->dropColumn(['tg_name', 'tg_username']);
        });
    }
};
