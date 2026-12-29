<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\DatabaseTestCase;

// Медиатор сам завершает деятельность (договор присоединения, пункты 10.2 и 10.4)
class MediatorLeavingTest extends DatabaseTestCase
{
    private function agreementWithMediator(int $mediatorId, int $status, ?int $contractStatus = null): string
    {
        $uuid = (string) Str::uuid();
        $id = DB::table('agreements')->insertGetId([
            'uuid' => $uuid, 'initiator_id' => $mediatorId, 'data' => '{}', 'lang' => 'ru',
            'agreement_type_id' => 1, 'status_type_id' => $status, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('agreement_parties')->insert(['agreement_id' => $id, 'user_id' => $mediatorId, 'is_mediator' => 1]);

        if ($contractStatus) {
            DB::table('mediation_contracts')->insert([
                'uuid' => (string) Str::uuid(), 'agreement_id' => $id, 'status_type_id' => $contractStatus, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $uuid;
    }

    private function signContract(int $userId): void
    {
        DB::table('joining_contracts')->insert([
            'uuid' => (string) Str::uuid(), 'user_id' => $userId, 'version' => config('joining_contract.version'),
            'data' => 'x', 'signed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_mediator_leaves_and_team_is_notified()
    {
        $mediator = $this->createMediator();
        DB::table('mediators')->update(['catalog_visible' => true]);
        DB::table('users')->where('user_id', $mediator->user_id)->update(['current_role_id' => 3]);
        $this->signContract($mediator->user_id);
        $owner = $this->createUser(self::ADMIN, [5, 4]);
        $this->createUser(self::SECOND, [2, 4]); // обычный администратор уведомления не получает

        $open = $this->agreementWithMediator($mediator->user_id, 12);
        $contractOpen = $this->agreementWithMediator($mediator->user_id, 13, 11);
        $this->agreementWithMediator($mediator->user_id, 13, 13);

        $this->loginAs(self::MEDIATOR);
        $leave = $this->getJson('/api/v1/cabinet/profile?lang=ru')->assertOk()->json('leave');
        $this->assertEqualsCanonicalizing([$open, $contractOpen], array_column($leave['unfinished'], 'uuid'));

        // Без подтверждения — нельзя
        $this->postJson('/api/v1/cabinet/leave', [])->assertStatus(422)->assertJsonStructure(['confirm']);

        $this->postJson('/api/v1/cabinet/leave', ['confirm' => true])->assertOk();

        $roles = DB::table('users_roles')->where('user_id', $mediator->user_id)->pluck('role_type_id')->map(fn ($r) => (int) $r)->all();
        $this->assertSame([4], $roles);
        $this->assertSame(4, (int) $mediator->fresh()->current_role_id);
        $this->assertDatabaseHas('mediators', ['user_id' => $mediator->user_id, 'status_type_id' => 2, 'catalog_visible' => 0]);
        $this->assertNotNull(DB::table('joining_contracts')->where('user_id', $mediator->user_id)->value('terminated_at'));

        // Кнопки больше нет, договор в профиле — с датой прекращения
        $profile = $this->getJson('/api/v1/cabinet/profile?lang=ru')->assertOk();
        $this->assertNull($profile->json('leave'));
        $this->assertNull($profile->json('mediator'));
        $this->assertNotNull($profile->json('contract.signed.terminated_at'));
        $this->postJson('/api/v1/cabinet/leave', ['confirm' => true])->assertStatus(422);

        // Владельцу — уведомление с именем медиатора, администратору — нет
        $this->assertSame([(int) $owner->user_id], DB::table('user_notifications')->where('type', 'mediator_left')
            ->pluck('user_id')->map(fn ($id) => (int) $id)->all());
        $this->loginAs(self::ADMIN)->getJson('/api/v1/notifications?lang=ru')
            ->assertJson(['items' => [['type' => 'mediator_left', 'actor' => 'Медиаторов Бауыржан', 'due' => null]]]);
    }

    public function test_returning_mediator_signs_the_contract_again()
    {
        $mediator = $this->createMediator();
        $this->signContract($mediator->user_id);

        $this->loginAs(self::MEDIATOR)->postJson('/api/v1/cabinet/leave', ['confirm' => true])->assertOk();

        // Одобренная заявка ждёт новой подписи: прекращённый договор не засчитывается
        DB::table('mediator_applications')->insert([
            'user_id' => $mediator->user_id, 'status' => 'signing', 'data' => \Illuminate\Support\Facades\Crypt::encryptString(json_encode(['cert_num' => '777'])),
            'submitted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->getJson('/api/v1/cabinet/profile?lang=ru')->assertJson(['contract' => ['required' => true]]);
    }

    public function test_operator_and_non_mediators_cannot_leave()
    {
        $this->createUser(self::USER);
        $this->loginAs(self::USER)->postJson('/api/v1/cabinet/leave', ['confirm' => true])->assertStatus(422);
        $this->getJson('/api/v1/cabinet/profile?lang=ru')->assertJson(['leave' => null]);

        $mediator = $this->createMediator();
        DB::table('operator_details')->update(['iin' => $mediator->iin]);
        \Illuminate\Support\Facades\Cache::flush();

        $this->loginAs(self::MEDIATOR)->getJson('/api/v1/cabinet/profile?lang=ru')->assertJson(['leave' => null]);
        $this->postJson('/api/v1/cabinet/leave', ['confirm' => true])->assertStatus(422);
        $this->assertTrue($mediator->fresh()->hasRole('mediator'));
    }
}
