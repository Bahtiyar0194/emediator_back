<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\MediatorCatalog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\DatabaseTestCase;

// Каталог медиаторов на главной: кто в него попадает, порядок, что отдаётся наружу
class MediatorCatalogTest extends DatabaseTestCase
{
    // Медиатор, у которого есть всё для каталога
    private function listedMediator(array $person, array $roles = [3, 4], string $phone = '+7 (701) 000-00-04'): User
    {
        $user = $this->createUser($person, $roles);
        $user->avatar = Str::random(40) . '.jpg';
        $profile = json_decode(\Illuminate\Support\Facades\Crypt::decryptString($user->data), true);
        $profile['phone'] = $phone;
        $user->data = \Illuminate\Support\Facades\Crypt::encryptString(json_encode($profile));
        $user->save();

        DB::table('mediators')->insert([
            'user_id' => $user->user_id,
            'association_name_short' => 'ОО «Тест»',
            'association_name_full' => 'Тестовый центр медиации',
            'cert_num' => '777',
            'cert_date' => '2024-01-15',
            'cert_file' => Str::random(20) . '.pdf',
            'location_id' => 3,
            'languages' => json_encode(['kk', 'ru']),
            'specializations' => json_encode(['family']),
            'about' => 'Веду семейные споры',
            'status_type_id' => 1,
            'catalog_visible' => true,
        ]);

        $this->signContract($user);

        return $user;
    }

    private function signContract(User $user, string $version = '1'): void
    {
        DB::table('joining_contracts')->insert([
            'uuid' => (string) Str::uuid(), 'user_id' => $user->user_id, 'version' => $version,
            'data' => 'x', 'signed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function catalog(): array
    {
        Cache::flush();

        return $this->asGuest()->getJson('/api/v1/catalog/mediators?lang=ru')->assertOk()->json('mediators');
    }

    private function signedAgreements(User $mediator, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $id = DB::table('agreements')->insertGetId([
                'uuid' => (string) Str::uuid(), 'initiator_id' => $mediator->user_id,
                'data' => '{}', 'lang' => 'ru', 'agreement_type_id' => 1, 'status_type_id' => 13,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('agreement_parties')->insert(['agreement_id' => $id, 'user_id' => $mediator->user_id, 'is_mediator' => 1]);
        }
    }

    public function test_only_complete_mediators_with_consent_and_contract_are_listed()
    {
        $listed = $this->listedMediator(self::MEDIATOR);
        $rows = $this->catalog();

        $this->assertCount(1, $rows);
        $this->assertSame('Медиаторов Бауыржан Аскарович', $rows[0]['name']);

        // Наружу не уходят ИИН, почта, телефон и скан сертификата (пункт 8.2)
        $json = json_encode($rows, JSON_UNESCAPED_UNICODE);
        foreach ([self::MEDIATOR['iin'], 'example.test', '000-00-04', 'cert_file', '.pdf'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }

        $mediator = fn () => DB::table('mediators')->where('user_id', $listed->user_id);

        // Каждое условие по отдельности убирает из каталога
        $breaks = [
            'consent' => [fn () => $mediator()->update(['catalog_visible' => false]), fn () => $mediator()->update(['catalog_visible' => true])],
            'about' => [fn () => $mediator()->update(['about' => '']), fn () => $mediator()->update(['about' => 'Текст'])],
            'languages' => [fn () => $mediator()->update(['languages' => '[]']), fn () => $mediator()->update(['languages' => '["ru"]'])],
            'certificate' => [fn () => $mediator()->update(['cert_file' => null]), fn () => $mediator()->update(['cert_file' => 'a.pdf'])],
            'blocked' => [fn () => $mediator()->update(['status_type_id' => 2]), fn () => $mediator()->update(['status_type_id' => 1])],
            'photo' => [fn () => DB::table('users')->where('user_id', $listed->user_id)->update(['avatar' => null]),
                fn () => DB::table('users')->where('user_id', $listed->user_id)->update(['avatar' => 'b.jpg'])],
            'role' => [fn () => DB::table('users_roles')->where(['user_id' => $listed->user_id, 'role_type_id' => 3])->delete(),
                fn () => DB::table('users_roles')->insert(['user_id' => $listed->user_id, 'role_type_id' => 3])],
            'contract' => [fn () => DB::table('joining_contracts')->where('user_id', $listed->user_id)->update(['version' => '0']),
                fn () => DB::table('joining_contracts')->where('user_id', $listed->user_id)->update(['version' => '1'])],
        ];

        foreach ($breaks as $name => [$break, $restore]) {
            $break();
            $this->assertCount(0, $this->catalog(), $name);
            $restore();
            $this->assertCount(1, $this->catalog(), $name);
        }
    }

    public function test_order_by_mediations_regardless_of_roles()
    {
        $busy = $this->listedMediator(self::USER);
        $calm = $this->listedMediator(self::SECOND);
        $admin = $this->listedMediator(self::ADMIN, [2, 3, 4]);
        $owner = $this->listedMediator(self::ATTORNEY, [5, 3, 4]);
        $super = $this->listedMediator(self::MEDIATOR, [1, 3, 4]);

        $this->signedAgreements($busy, 3);
        $this->signedAgreements($calm, 1);
        $this->signedAgreements($admin, 1);
        $this->signedAgreements($super, 2);

        $rows = collect($this->catalog());
        $idOf = fn (User $user) => (int) DB::table('mediators')->where('user_id', $user->user_id)->value('id');
        $ids = $rows->pluck('id')->all();

        // Роли не дают преимущества: только число медиаций; равные (admin и calm) — в порядке дня
        $this->assertSame([3, 2, 1, 1, 0], $rows->pluck('mediations')->all());
        $this->assertSame([$idOf($busy), $idOf($super)], array_slice($ids, 0, 2));
        $this->assertEqualsCanonicalizing([$idOf($admin), $idOf($calm)], array_slice($ids, 2, 2));
        $this->assertSame($idOf($owner), $ids[4]);
    }

    // Средняя оценка в карточке — от трёх оценок (пункт 8.6); на порядок не влияет (пункт 8.5)
    public function test_rating_is_shown_from_three_ratings()
    {
        $rated = $this->listedMediator(self::USER);
        $few = $this->listedMediator(self::SECOND);
        $rater = $this->createUser(self::STRANGER);

        $this->signedAgreements($rated, 4);
        $this->signedAgreements($few, 2);

        foreach (DB::table('agreement_parties')->where('is_mediator', 1)->get() as $i => $party) {
            DB::table('mediator_ratings')->insert([
                'agreement_id' => $party->agreement_id, 'mediator_id' => $party->user_id, 'rater_id' => $rater->user_id,
                'stars' => [5, 5, 4, 2, 1, 1][$i], 'rated_at' => now(),
                // Исключённая оценка не считается
                'excluded_at' => $i === 3 ? now() : null,
            ]);
        }

        $rows = collect($this->catalog())->keyBy('name');

        $this->assertSame(['count' => 3, 'average' => 4.7], $rows['Тестов Айдар Серикович']['rating']);
        $this->assertNull($rows['Примерова Алия Маратовна']['rating']);
    }

    public function test_ties_are_shuffled_daily_and_stable_within_a_day()
    {
        $catalog = app(MediatorCatalog::class);
        $rows = collect(range(1, 20))->map(fn ($id) => (object) ['id' => $id, 'mediations' => $id === 7 ? 4 : 0]);
        $order = fn (string $day) => $catalog->order($rows->shuffle(), $day)->pluck('id')->all();

        $today = $order('2026-12-30');

        // В течение дня порядок один и тот же, медиации — всегда выше
        $this->assertSame($today, $order('2026-12-30'));
        $this->assertSame(7, $today[0]);

        // На следующий день равные переставлены, состав тот же
        $tomorrow = $order('2026-12-31');
        $this->assertNotSame($today, $tomorrow);
        $this->assertSame(7, $tomorrow[0]);
        $this->assertEqualsCanonicalizing($today, $tomorrow);
    }

    public function test_phone_is_given_only_for_listed_mediators()
    {
        $listed = $this->listedMediator(self::MEDIATOR, [3, 4], '+7 (701) 555-44-33');
        $id = DB::table('mediators')->where('user_id', $listed->user_id)->value('id');

        $this->asGuest()->getJson("/api/v1/catalog/mediators/$id/phone")->assertOk()
            ->assertJson(['phone' => '+7 (701) 555-44-33', 'digits' => '77015554433']);

        DB::table('mediators')->where('id', $id)->update(['catalog_visible' => false]);
        $this->getJson("/api/v1/catalog/mediators/$id/phone")->assertNotFound();
    }

    public function test_mediator_turns_consent_on_and_off_in_the_profile()
    {
        $user = $this->listedMediator(self::MEDIATOR);
        DB::table('mediators')->update(['catalog_visible' => false]);

        $this->loginAs(self::MEDIATOR)->getJson('/api/v1/cabinet/profile')
            ->assertJson(['catalog' => ['visible' => false, 'listed' => false, 'missing' => ['consent']]]);

        $this->postJson('/api/v1/cabinet/catalog', ['visible' => true])->assertOk()
            ->assertJson(['catalog' => ['visible' => true, 'listed' => true, 'missing' => []]]);
        $this->assertNotNull(DB::table('mediators')->value('catalog_consent_at'));
        $this->assertCount(1, $this->catalog());

        // Без фото и с отозванным согласием — подсказка, что именно не так
        DB::table('users')->where('user_id', $user->user_id)->update(['avatar' => null]);
        $this->loginAs(self::MEDIATOR)->postJson('/api/v1/cabinet/catalog', ['visible' => false])->assertOk()
            ->assertJson(['catalog' => ['visible' => false, 'listed' => false, 'missing' => ['consent', 'photo']]]);
        $this->assertNull(DB::table('mediators')->value('catalog_consent_at'));
        $this->assertCount(0, $this->catalog());

        // Не медиатору каталог не включить
        $this->createUser(self::STRANGER);
        $this->loginAs(self::STRANGER)->postJson('/api/v1/cabinet/catalog', ['visible' => true])->assertStatus(422);
        $this->getJson('/api/v1/cabinet/profile')->assertJson(['catalog' => null]);
    }

    public function test_invitation_goes_once_to_mediators_ready_except_consent()
    {
        $ready = $this->listedMediator(self::MEDIATOR);
        $noPhoto = $this->listedMediator(self::USER);
        $listed = $this->listedMediator(self::SECOND);
        DB::table('mediators')->whereIn('user_id', [$ready->user_id, $noPhoto->user_id])->update(['catalog_visible' => false]);
        DB::table('users')->where('user_id', $noPhoto->user_id)->update(['avatar' => null]);

        $invites = fn () => DB::table('user_notifications')->where('type', 'catalog_invite')->pluck('user_id')->map(fn ($id) => (int) $id)->all();

        // Только тот, у кого всё готово, кроме согласия: без фото и уже в каталоге — нет
        $this->artisan('catalog:invite')->expectsOutput('Invitations sent: 1')->assertExitCode(0);
        $this->assertSame([(int) $ready->user_id], $invites());

        // Повторно не приходит; второй получит, когда загрузит фото
        DB::table('users')->where('user_id', $noPhoto->user_id)->update(['avatar' => 'x.jpg']);
        $this->artisan('catalog:invite')->expectsOutput('Invitations sent: 1');
        $this->artisan('catalog:invite')->expectsOutput('Invitations sent: 0');
        $this->assertEqualsCanonicalizing([(int) $ready->user_id, (int) $noPhoto->user_id], $invites());

        // В колокольчике — без срока; согласие дано — приглашение прочитано
        $this->loginAs(self::MEDIATOR)->getJson('/api/v1/notifications?lang=ru')->assertOk()
            ->assertJson(['unread' => 1, 'items' => [['type' => 'catalog_invite', 'due' => null, 'read' => false]]]);
        $this->postJson('/api/v1/cabinet/catalog', ['visible' => true])->assertOk();
        $this->getJson('/api/v1/notifications?lang=ru')->assertJson(['unread' => 0]);
    }
}
