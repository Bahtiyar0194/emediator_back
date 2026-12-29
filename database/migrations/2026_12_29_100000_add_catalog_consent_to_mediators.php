<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Каталог медиаторов на главной: отдельное согласие медиатора на публикацию
 * (договор присоединения, пункты 8.1 и 8.3). По умолчанию профиль не публикуется.
 */
return new class extends Migration
{
    public function up()
    {
        Schema::table('mediators', function (Blueprint $table) {
            $table->boolean('catalog_visible')->default(false)->after('status_type_id');
            $table->timestamp('catalog_consent_at')->nullable()->after('catalog_visible');
        });
    }

    public function down()
    {
        Schema::table('mediators', function (Blueprint $table) {
            $table->dropColumn(['catalog_visible', 'catalog_consent_at']);
        });
    }
};
