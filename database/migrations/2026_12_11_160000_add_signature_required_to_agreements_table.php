<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Платное ли соглашение (списывает подпись из пакета медиатора, когда подписано всеми).
 * Соглашения, созданные до запуска пакетов, остаются бесплатными (0);
 * новые получают 1 при создании.
 */
class AddSignatureRequiredToAgreementsTable extends Migration
{
    public function up()
    {
        Schema::table('agreements', function (Blueprint $table) {
            $table->boolean('signature_required')->default(false);
        });
    }

    public function down()
    {
        Schema::table('agreements', function (Blueprint $table) {
            $table->dropColumn('signature_required');
        });
    }
}
