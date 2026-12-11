<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Заказы пакетов подписей.
 *
 * Медиатор выбирает пакет → заказ pending с номером → оплачивает по Kaspi QR и
 * сообщает номер заказа → администратор проверяет поступление и одобряет:
 * заказ approved, в журнал signature_transactions пишется purchase на число подписей.
 * Отменить неоплаченный заказ может сам медиатор или администратор (cancelled).
 */
class CreateSignatureOrdersTable extends Migration
{
    public function up()
    {
        Schema::create('signature_orders', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('user_id')->unsigned();
            $table->foreign('user_id')->references('user_id')->on('users')->onDelete('cascade');
            // Пакет на момент заказа: смена цен в config/billing.php его не меняет
            $table->integer('signatures')->unsigned();
            $table->integer('price')->unsigned();
            $table->string('status', 20)->default('pending');
            $table->string('comment', 255)->nullable();
            // Кто и когда одобрил или отменил
            $table->integer('processed_by')->unsigned()->nullable();
            $table->timestamp('processed_at')->nullable();
            // Начисление в журнале за одобренный заказ
            $table->integer('transaction_id')->unsigned()->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index(['user_id', 'status']);
        });
    }

    public function down()
    {
        Schema::dropIfExists('signature_orders');
    }
}
