<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Данные владельца платформы (ИП): контакты, адрес, реквизиты. Одна строка.
 * Отсюда их берут сайт (GET /contacts) и договор присоединения медиатора
 * (App\Models\OperatorDetails).
 */
class CreateOperatorDetailsTable extends Migration
{
    public function up()
    {
        Schema::create('operator_details', function (Blueprint $table) {
            $table->increments('id');
            $table->string('owner_name');
            $table->string('owner_short');
            $table->string('iin', 12);
            $table->string('legal_name_ru');
            $table->string('legal_name_kk');
            $table->string('legal_name_full_ru');
            $table->string('legal_name_full_kk');
            $table->string('email');
            $table->string('phone', 20); // +7XXXXXXXXXX
            $table->string('postal_code', 10);
            $table->string('city_ru', 100);
            $table->string('city_kk', 100);
            $table->string('street_ru');
            $table->string('street_kk');
            $table->string('legal_address_ru', 500);
            $table->string('legal_address_kk', 500);
            $table->string('fact_address_ru', 500);
            $table->string('fact_address_kk', 500);
            $table->string('map_link')->nullable();
            $table->string('bank_name_ru')->nullable();
            $table->string('bank_name_kk')->nullable();
            $table->string('bank_bik', 20)->nullable();
            $table->string('bank_iik', 34)->nullable();
            $table->decimal('vat_percent', 5, 2)->nullable();
            $table->timestamps();
        });

        // Перенесено из plugins/contacts.js фронтенда
        DB::table('operator_details')->insert([
            'owner_name' => 'Марқаш Мейір Кенжалықызы',
            'owner_short' => 'Марқаш М.К.',
            'iin' => '970803400548',
            'legal_name_ru' => 'ИП Марқаш М.К.',
            'legal_name_kk' => 'ЖК Марқаш М.К.',
            'legal_name_full_ru' => 'Индивидуальный предприниматель "Марқаш М.К."',
            'legal_name_full_kk' => 'Жеке кәсіпкер "Марқаш М.К."',
            'email' => 'info@emediator.kz',
            'phone' => '+77013814026',
            'postal_code' => '090000',
            'city_ru' => 'Уральск',
            'city_kk' => 'Орал',
            'street_ru' => 'ул. Абиша Кекилбаева, 142',
            'street_kk' => 'Әбіш Кекілбаев көш., 142',
            'legal_address_ru' => 'Республика Казахстан, Западно-Казахстанская область, г. Уральск, ул. Абиша Кекилбаева, 142',
            'legal_address_kk' => 'Қазақстан Республикасы, Батыс Қазақстан облысы, Орал қ, Әбіш Кекілбаев көш 142',
            'fact_address_ru' => 'Республика Казахстан, Западно-Казахстанская область, г. Уральск, ул. Абиша Кекилбаева, 142',
            'fact_address_kk' => 'Қазақстан Республикасы, Батыс Қазақстан облысы, Орал қ, Әбіш Кекілбаев көш 142',
            'map_link' => 'https://yandex.kz/maps/-/CLAbqGk-',
            'bank_name_ru' => 'АО "Kaspi Bank"',
            'bank_name_kk' => '"Kaspi Bank" АҚ',
            'bank_bik' => 'CASPKZKA',
            'bank_iik' => 'KZ30722C000023118888',
            'vat_percent' => 12,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down()
    {
        Schema::dropIfExists('operator_details');
    }
}
