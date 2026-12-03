<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Опечатка в названии типа «Мои шаблоны»: «соглашении» → «соглашений».
 */
class FixCustomAgreementTypeName extends Migration
{
    public function up()
    {
        DB::table('types_of_agreements_lang')
            ->where('agreement_type_id', 28)
            ->where('agreement_type_name', 'Мои произвольные шаблоны для соглашении')
            ->update(['agreement_type_name' => 'Мои произвольные шаблоны для соглашений']);
    }

    public function down()
    {
        DB::table('types_of_agreements_lang')
            ->where('agreement_type_id', 28)
            ->where('agreement_type_name', 'Мои произвольные шаблоны для соглашений')
            ->update(['agreement_type_name' => 'Мои произвольные шаблоны для соглашении']);
    }
}
