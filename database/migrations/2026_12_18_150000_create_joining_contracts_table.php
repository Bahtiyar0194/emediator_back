<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Договоры присоединения медиаторов к платформе (App\Services\JoiningContracts).
 *
 * Подписывает только медиатор: условия одинаковы для всех, их предлагает ИП.
 * signed_at = null — черновик, его PDF пересобирается при изменении данных или текста.
 * Подписанная строка не меняется: новая редакция (version) подписывается новой строкой.
 *
 * data — данные, с которыми собран PDF (медиатор, оператор, отпечаток текста), зашифрованным JSON.
 * Файлы — App\Support\DocumentFiles, тип joining.
 */
class CreateJoiningContractsTable extends Migration
{
    public function up()
    {
        Schema::create('joining_contracts', function (Blueprint $table) {
            $table->increments('id');
            $table->uuid('uuid')->unique();
            // Без каскада: подписанный договор не должен исчезнуть вместе с пользователем
            $table->integer('user_id')->unsigned();
            $table->foreign('user_id')->references('user_id')->on('users');
            $table->string('version', 20);
            $table->longText('data');
            $table->string('sigex_document_id')->nullable();
            $table->string('sigex_sign_id')->nullable();
            $table->longText('sigex_sign')->nullable();
            $table->timestamp('signed_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'signed_at']);
        });
    }

    public function down()
    {
        Schema::dropIfExists('joining_contracts');
    }
}
