<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Подключённый Telegram: куда слать уведомления человеку, на каком языке и какие группы он выключил
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_links', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('user_id')->unsigned()->unique();
            $table->foreign('user_id')->references('user_id')->on('users')->onDelete('cascade');
            $table->bigInteger('chat_id')->index();
            $table->string('lang', 2)->default('ru');
            $table->json('muted')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_links');
    }
};
