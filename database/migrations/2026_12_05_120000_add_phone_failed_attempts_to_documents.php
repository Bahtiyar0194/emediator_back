<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Неверные попытки открыть документ по последним 4 цифрам телефона.
 * После 10 подряд проверка по телефону для документа блокируется (DocumentController).
 */
class AddPhoneFailedAttemptsToDocuments extends Migration
{
    public function up()
    {
        Schema::table('agreements', function (Blueprint $table) {
            $table->unsignedTinyInteger('phone_failed_attempts')->default(0);
        });

        Schema::table('mediation_contracts', function (Blueprint $table) {
            $table->unsignedTinyInteger('phone_failed_attempts')->default(0);
        });
    }

    public function down()
    {
        Schema::table('agreements', function (Blueprint $table) {
            $table->dropColumn('phone_failed_attempts');
        });

        Schema::table('mediation_contracts', function (Blueprint $table) {
            $table->dropColumn('phone_failed_attempts');
        });
    }
}
