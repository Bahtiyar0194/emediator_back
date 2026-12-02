<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Язык медиативного соглашения (ru | kk): на нём формируются шапка, текст и подписи PDF.
 * Существующие соглашения — русские.
 */
class AddLangToAgreementsTable extends Migration
{
    public function up()
    {
        Schema::table('agreements', function (Blueprint $table) {
            $table->string('lang', 5)->default('ru')->after('data');
        });
    }

    public function down()
    {
        Schema::table('agreements', function (Blueprint $table) {
            $table->dropColumn('lang');
        });
    }
}
