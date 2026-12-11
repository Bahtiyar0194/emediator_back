<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Пакеты подписей, которые медиатор может заказать в кабинете.
 * Редактирует администратор (страница «Заказы подписей» → «Пакеты»).
 * Заказ копирует число подписей и цену, поэтому смена цены старые заказы не меняет.
 */
class CreateSignaturePackagesTable extends Migration
{
    public function up()
    {
        Schema::create('signature_packages', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('signatures')->unsigned()->unique();
            // Цена всего пакета в тенге
            $table->integer('price')->unsigned();
            // Скрытый пакет медиатор не видит
            $table->boolean('is_active')->default(true);
            // Рекомендуемый пакет выбран в окне покупки заранее и помечен «Популярный» (один на всех)
            $table->boolean('is_recommended')->default(false);
            $table->timestamps();
        });

        $now = now();

        DB::table('signature_packages')->insert([
            ['signatures' => 5, 'price' => 10000, 'is_active' => true, 'is_recommended' => false, 'created_at' => $now, 'updated_at' => $now],
            ['signatures' => 10, 'price' => 18000, 'is_active' => true, 'is_recommended' => true, 'created_at' => $now, 'updated_at' => $now],
            ['signatures' => 20, 'price' => 32000, 'is_active' => true, 'is_recommended' => false, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    public function down()
    {
        Schema::dropIfExists('signature_packages');
    }
}
