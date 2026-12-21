<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\DatabaseTestCase;

class OwnerRoleTest extends DatabaseTestCase
{
    private function saveRoles(array $person, array $roles)
    {
        return $this->postJson('/api/v1/users/update', [
            'lang' => 'ru',
            'user_id' => $this->userId($person),
            'first_name' => 'Имя',
            'last_name' => 'Фамилия',
            'data' => ['email' => 'person@example.test', 'phone' => '+7 (701) 000-00-04', 'location' => $this->location()],
            'new_roles' => array_map(fn ($id) => ['role_type_id' => $id, 'selected' => true], $roles),
            'mediator_is_selected' => false,
        ]);
    }

    private function roles(array $person): array
    {
        return DB::table('users_roles')->where('user_id', $this->userId($person))->orderBy('role_type_id')->pluck('role_type_id')->all();
    }

    public function test_owner_can_do_everything_a_super_admin_can()
    {
        $mediator = $this->createMediator();
        $this->createUser(self::ADMIN, [5, 4]);
        $this->loginAs(self::ADMIN);

        foreach (['reports/mediators', 'billing/orders', 'billing/packages', 'mediator_applications', "billing/user/$mediator->user_id", 'operator'] as $path) {
            $this->getJson("/api/v1/$path")->assertOk();
        }

        $this->postJson('/api/v1/users/get', ['lang' => 'ru'])->assertOk();

        // Назначает и снимает супер-администраторов и других владельцев
        $this->createUser(self::USER);
        $this->saveRoles(self::USER, [5, 1, 4])->assertOk();
        $this->assertSame([1, 4, 5], $this->roles(self::USER));
        $this->saveRoles(self::USER, [4])->assertOk();
        $this->assertSame([4], $this->roles(self::USER));

        // Себя без роли владельца не оставит
        $this->saveRoles(self::ADMIN, [1, 4])->assertStatus(422);
        $this->assertSame([4, 5], $this->roles(self::ADMIN));
    }

    public function test_only_the_owner_manages_the_owner()
    {
        $this->createUser(self::SECOND, [5, 4]);
        $this->createUser(self::USER);
        $this->createUser(self::ADMIN, [1, 4]);
        $this->loginAs(self::ADMIN);

        $this->saveRoles(self::ADMIN, [5, 1, 4])->assertStatus(422);
        $this->saveRoles(self::USER, [5, 4])->assertStatus(422);
        $this->saveRoles(self::SECOND, [4])->assertStatus(422);
        $this->saveRoles(self::SECOND, [5, 4])->assertStatus(422);

        $this->assertSame([1, 4], $this->roles(self::ADMIN));
        $this->assertSame([4, 5], $this->roles(self::SECOND));

        // Остальных супер-администратор назначает, как раньше
        $this->saveRoles(self::USER, [1, 4])->assertOk();
    }

    public function test_first_owner_is_granted_from_the_server()
    {
        $user = $this->createUser(self::ADMIN, [1, 4]);
        $question = "Сделать владельцем: $user->last_name $user->first_name?";

        $this->artisan('owner:grant', ['user_id' => $user->user_id])->expectsConfirmation($question, 'no')->assertExitCode(1);
        $this->assertSame([1, 4], $this->roles(self::ADMIN));

        $this->artisan('owner:grant', ['user_id' => $user->user_id])->expectsConfirmation($question, 'yes')->assertExitCode(0);
        $this->assertSame([1, 4, 5], $this->roles(self::ADMIN));
        $this->loginAs(self::ADMIN)->getJson('/api/v1/auth/me')->assertJson(['current_role_id' => 5, 'roles' => [['role_type_slug' => 'owner']]]);

        $this->artisan('owner:grant', ['user_id' => $user->user_id])->assertExitCode(0);
        $this->assertSame([1, 4, 5], $this->roles(self::ADMIN));
        $this->artisan('owner:grant', ['user_id' => 999999])->assertExitCode(1);
    }
}
