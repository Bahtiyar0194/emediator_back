<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// ФИО медиатора в родительном падеже («с участием медиатора Хабиевой Мавлины…»), если он исправил предложенное.
// null — склонение по правилам (App\Support\RussianNames). Попадает в снимок медиатора при сохранении документа
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mediators', function (Blueprint $table) {
            $table->string('name_genitive', 255)->nullable()->after('cert_date');
        });
    }

    public function down(): void
    {
        Schema::table('mediators', function (Blueprint $table) {
            $table->dropColumn('name_genitive');
        });
    }
};
