<?php

namespace App\Console\Commands;

use App\Models\RoleType;
use App\Models\User;
use Illuminate\Console\Command;

// Назначить владельца с сервера: первого больше некому, на сайте эту роль выдаёт только владелец
class GrantOwner extends Command
{
    protected $signature = 'owner:grant {user_id : Номер пользователя}';

    protected $description = 'Give the owner role to a user';

    public function handle()
    {
        $user = User::find($this->argument('user_id'));
        $role = RoleType::where('role_type_slug', 'owner')->first();

        if (!$user || !$role) {
            $this->error($user ? 'Роли владельца нет в базе: выполните миграции' : 'Пользователь не найден');
            return 1;
        }

        if ($user->hasRole('owner')) {
            $this->info("$user->last_name $user->first_name — уже владелец");
            return 0;
        }

        if (!$this->confirm("Сделать владельцем: $user->last_name $user->first_name?")) {
            return 1;
        }

        $user->roles()->attach($role->role_type_id);
        $user->current_role_id = $role->role_type_id;
        $user->save();

        $this->info('Готово. Пользователю нужно обновить страницу');
        return 0;
    }
}
