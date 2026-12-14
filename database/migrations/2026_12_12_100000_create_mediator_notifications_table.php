<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Письма медиатору «все стороны подписали — ваша очередь».
 * Одна строка на документ (соглашение или договор медиации): письмо уходит один раз,
 * напоминание — один раз через сутки, если медиатор так и не подписал.
 */
class CreateMediatorNotificationsTable extends Migration
{
    public function up()
    {
        Schema::create('mediator_notifications', function (Blueprint $table) {
            $table->increments('id');
            // agreement или contract
            $table->string('document_type', 20);
            $table->integer('document_id')->unsigned();
            $table->integer('user_id')->unsigned();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('reminded_at')->nullable();
            $table->timestamps();

            $table->unique(['document_type', 'document_id']);
            $table->index(['reminded_at', 'sent_at']);
        });
    }

    public function down()
    {
        Schema::dropIfExists('mediator_notifications');
    }
}
