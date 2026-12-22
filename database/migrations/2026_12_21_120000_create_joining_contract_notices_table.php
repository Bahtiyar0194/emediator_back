<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Когда действующего медиатора уведомили о договоре присоединения: от этой даты идёт срок
 * подписания (App\Services\JoiningContractNotices). Одна строка на человека и редакцию.
 *
 * last_reminder — последнее отправленное напоминание: 7 или 1 (дней до срока), 0 — срок прошёл.
 *
 * Уведомления о договоре приходят в тот же «колокольчик», но без соглашения: agreement_id необязателен.
 */
return new class extends Migration
{
    public function up()
    {
        Schema::create('joining_contract_notices', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('user_id')->unsigned();
            $table->foreign('user_id')->references('user_id')->on('users')->onDelete('cascade');
            $table->string('version', 20);
            $table->timestamp('notified_at')->nullable();
            $table->unsignedTinyInteger('last_reminder')->nullable();

            $table->unique(['user_id', 'version']);
        });

        Schema::table('user_notifications', function (Blueprint $table) {
            $table->integer('agreement_id')->unsigned()->nullable()->change();
        });
    }

    public function down()
    {
        DB::table('user_notifications')->whereNull('agreement_id')->delete();

        Schema::table('user_notifications', function (Blueprint $table) {
            $table->integer('agreement_id')->unsigned()->nullable(false)->change();
        });

        Schema::dropIfExists('joining_contract_notices');
    }
};
