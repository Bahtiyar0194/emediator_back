<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Уведомления в кабинете («колокольчик»): что произошло с документом, где человек участвует.
 *
 * type     — created (создан с вашим участием), updated (изменён), signed (новая подпись),
 *            completed (подписан всеми), your_turn (все стороны подписали, осталась ваша подпись);
 * document — agreement или contract (для подписей), null для created и updated;
 * actor_id — кто совершил действие (создал, изменил, подписал).
 *
 * Текст не хранится: его собирает сайт на языке пользователя. Старше 90 дней удаляются
 * (App\Console\Kernel), App\Services\UserNotifier.
 */
class CreateUserNotificationsTable extends Migration
{
    public function up()
    {
        Schema::create('user_notifications', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->integer('user_id')->unsigned();
            $table->foreign('user_id')->references('user_id')->on('users')->onDelete('cascade');
            $table->string('type', 20);
            $table->integer('agreement_id')->unsigned();
            $table->foreign('agreement_id')->references('agreement_id')->on('agreements')->onDelete('cascade');
            $table->string('document', 10)->nullable();
            $table->integer('actor_id')->unsigned()->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['user_id', 'read_at']);
            $table->index(['user_id', 'agreement_id']);
            $table->index('created_at');
        });
    }

    public function down()
    {
        Schema::dropIfExists('user_notifications');
    }
}
