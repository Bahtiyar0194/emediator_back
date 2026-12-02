<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Язык шаблона соглашения/договора: тот, что был выбран в форме
 * при создании или последнем сохранении шаблона.
 * Существующие шаблоны составлены на русском (lang_id = 2).
 */
class AddLangIdToCustomTemplatesTables extends Migration
{
    private $tables = ['custom_agreement_templates', 'custom_mediation_contract_templates'];

    public function up()
    {
        foreach ($this->tables as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->integer('lang_id')->unsigned()->default(2)->after('data');
                $table->foreign('lang_id')->references('lang_id')->on('languages');
            });
        }
    }

    public function down()
    {
        foreach ($this->tables as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                $table->dropForeign($tableName . '_lang_id_foreign');
                $table->dropColumn('lang_id');
            });
        }
    }
}
