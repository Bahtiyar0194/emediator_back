<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Роль «Владелец»: права супер-администратора и «Данные ИП», которые доступны только ему.
 * Первого владельца назначает команда owner:grant, следующих — он сам в карточке пользователя.
 * Номер роли фронтенд знает так же, как и остальные (layouts/dashboard.vue).
 */
class AddOwnerRole extends Migration
{
    const ID = 5;

    public function up()
    {
        // Пустая база: справочники загружаются после миграций, роль есть и в них
        if (!DB::table('types_of_user_roles')->exists()) {
            return;
        }

        DB::transaction(function () {
            DB::table('types_of_user_roles')->insert([
                'role_type_id' => self::ID, 'role_type_slug' => 'owner', 'show_status_id' => 1,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            foreach (['kk' => 'Иесі', 'ru' => 'Владелец'] as $tag => $name) {
                DB::table('types_of_user_roles_lang')->insert([
                    'user_role_type_name' => $name, 'role_type_id' => self::ID,
                    'lang_id' => DB::table('languages')->where('lang_tag', $tag)->value('lang_id'),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });
    }

    public function down()
    {
        DB::table('users')->where('current_role_id', self::ID)->update(['current_role_id' => 4]);
        DB::table('users_roles')->where('role_type_id', self::ID)->delete();
        DB::table('types_of_user_roles_lang')->where('role_type_id', self::ID)->delete();
        DB::table('types_of_user_roles')->where('role_type_id', self::ID)->delete();
    }
}
