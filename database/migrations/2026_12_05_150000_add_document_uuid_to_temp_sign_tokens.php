<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Попытка подписи документа через приложение eGov: какой документ подписывают.
 * По ней возврат из приложения (/dashboard?d=ключ) открывает документ и показывает результат.
 */
class AddDocumentUuidToTempSignTokens extends Migration
{
    public function up()
    {
        Schema::table('temp_sign_tokens', function (Blueprint $table) {
            $table->string('document_uuid', 64)->nullable()->after('data');
        });
    }

    public function down()
    {
        Schema::table('temp_sign_tokens', function (Blueprint $table) {
            $table->dropColumn('document_uuid');
        });
    }
}
