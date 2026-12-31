<?php

namespace Tests\Feature;

use App\Services\UserNotifier;
use Illuminate\Support\Facades\DB;
use Tests\DatabaseTestCase;
use Tests\Support\FakeSigex;

/**
 * Уведомления в кабинете («колокольчик»).
 */
class NotificationTest extends DatabaseTestCase
{
    private function create(array $overrides = []): string
    {
        $mediator = $this->userId(self::MEDIATOR) ?: $this->createMediator()->user_id;

        return $this->loginAs(self::USER)
            ->postJson('/api/v1/agreement/save', $this->form($mediator, $overrides))
            ->assertOk()->json('uuid');
    }

    // Уведомления человека: [тип, документ] от новых к старым
    private function of(array $person): array
    {
        return DB::table('user_notifications')
            ->where('user_id', $this->userId($person))
            ->orderByDesc('id')
            ->get(['type', 'document'])
            ->map(fn ($row) => [$row->type, $row->document])
            ->all();
    }

    public function test_creating_and_editing_notify_everyone_but_the_author()
    {
        $uuid = $this->create();

        $this->assertSame([], $this->of(self::USER));
        $this->assertSame([['created', null]], $this->of(self::SECOND));
        $this->assertSame([['created', null]], $this->of(self::MEDIATOR));

        $this->loginAs(self::USER)->postJson('/api/v1/agreement/save', $this->form($this->userId(self::MEDIATOR), ['uuid' => $uuid]))->assertOk();

        $this->assertSame([['updated', null], ['created', null]], $this->of(self::SECOND));
        $this->assertSame([], $this->of(self::USER));

        $response = $this->loginAs(self::SECOND)->getJson('/api/v1/notifications?lang=ru')->assertOk();

        $this->assertSame(2, $response->json('unread'));
        $this->assertSame(['updated', 'created'], array_column($response->json('items'), 'type'));
        $this->assertSame($uuid, $response->json('items.0.uuid'));
        $this->assertSame('Тестов Айдар', $response->json('items.0.actor'));
        $this->assertNotEmpty($response->json('items.0.title'));
        $this->assertFalse($response->json('items.0.read'));
    }

    public function test_signatures_notify_the_others_and_the_mediator_gets_his_turn()
    {
        $uuid = $this->create();
        DB::table('user_notifications')->delete();

        $this->sign($uuid, 'contract', self::USER)->assertOk();
        $this->assertSame([['signed', 'contract']], $this->of(self::SECOND));
        $this->assertSame([['signed', 'contract']], $this->of(self::MEDIATOR));
        $this->assertSame([], $this->of(self::USER));

        // Подписали все стороны — медиатору «ваша очередь», а не просто «новая подпись»
        $this->sign($uuid, 'contract', self::SECOND)->assertOk();
        $this->assertSame(['your_turn', 'contract'], $this->of(self::MEDIATOR)[0]);
        $this->assertSame(['signed', 'contract'], $this->of(self::USER)[0]);

        // Подпись медиатора завершает документ — остальным «подписан всеми»
        $this->sign($uuid, 'contract', self::MEDIATOR)->assertOk();
        $this->assertSame(['completed', 'contract'], $this->of(self::USER)[0]);
        $this->assertSame(['completed', 'contract'], $this->of(self::SECOND)[0]);
        $this->assertCount(2, $this->of(self::MEDIATOR));

        // Отказ в подписи (медиатор раньше сторон) ничего не создаёт
        $before = DB::table('user_notifications')->count();
        $this->sign($uuid, 'agreement', self::MEDIATOR)->assertStatus(409);
        $this->assertSame($before, DB::table('user_notifications')->count());
    }

    public function test_representative_and_egov_signatures_name_the_signer()
    {
        $uuid = $this->create(['agreement_parties' => [
            $this->withAttorney($this->party(self::USER, '+7 (701) 111-22-33')),
            $this->party(self::SECOND, '+7 (702) 444-55-66'),
        ]]);
        DB::table('user_notifications')->delete();

        // Представитель подписал за сторону: сторона тоже получает уведомление, а он — нет
        $this->sign($uuid, 'agreement', self::ATTORNEY)->assertOk();
        $this->assertSame([], $this->of(self::ATTORNEY));
        $this->assertSame([['signed', 'agreement']], $this->of(self::USER));
        $this->assertSame($this->userId(self::ATTORNEY), (int) DB::table('user_notifications')->value('actor_id'));

        // Подпись из приложения eGov приходит без входа — подписант известен по подписи
        DB::table('user_notifications')->delete();
        $this->loginAs(self::SECOND);
        $qr = $this->postJson('/api/v1/auth/get_qr', ['data' => $uuid, 'mode' => 'sign'])->assertOk();
        $this->postJson('/api/v1/auth/send_qr', ['url' => $qr->json('signURL'), 'return_key' => $qr->json('return_key'), 'title' => ['nameRu' => 'Соглашение']])->assertOk();
        $this->asGuest();
        $this->sigex->phoneSignature = FakeSigex::signature(self::SECOND);
        $this->postJson('/api/v1/auth/sign_qr', ['url' => $qr->json('signURL'), 'data' => $uuid, 'lang' => 'ru', 'mode' => 'sign', 'return_key' => $qr->json('return_key')])
            ->assertOk()->assertJson(['signed' => true]);

        $this->assertSame([], $this->of(self::SECOND));
        $this->assertSame([['your_turn', 'agreement']], $this->of(self::MEDIATOR));
        $this->assertSame($this->userId(self::SECOND), (int) DB::table('user_notifications')->value('actor_id'));
    }

    public function test_menu_counters()
    {
        $uuid = $this->create();
        $menu = fn (array $person) => $this->loginAs($person)->getJson('/api/v1/notifications?lang=ru')->assertOk()->json('menu');

        // Стороне — одно дело (договор и соглашение считаются вместе); медиатору пока ничего: он подписывает последним
        $this->assertSame(['sign' => 1, 'profile' => false, 'orders' => null, 'applications' => null], $menu(self::SECOND));
        $this->assertSame(0, $menu(self::MEDIATOR)['sign']);

        $this->sign($uuid, 'contract', self::USER)->assertOk();
        $this->sign($uuid, 'contract', self::SECOND)->assertOk();
        $this->assertSame(1, $menu(self::SECOND)['sign']);
        $this->assertSame(1, $menu(self::MEDIATOR)['sign']);

        // Заявку вернули на доработку — точка у профиля
        DB::table('mediator_applications')->insert([
            'user_id' => $this->userId(self::SECOND), 'status' => 'returned', 'data' => encrypt('{}'),
            'submitted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertTrue($menu(self::SECOND)['profile']);

        // Владельцу и главному администратору — ещё заказы и заявки на проверке
        $this->createUser(self::ADMIN, [1, 4]);
        DB::table('mediator_applications')->where('user_id', $this->userId(self::SECOND))->update(['status' => 'pending']);
        $this->assertSame(['orders' => 0, 'applications' => 1], array_intersect_key($menu(self::ADMIN), ['orders' => 0, 'applications' => 0]));
    }

    public function test_reading_notifications()
    {
        $first = $this->create();
        $second = $this->create();
        $secondId = DB::table('agreements')->where('uuid', $second)->value('agreement_id');
        $this->assertSame(2, DB::table('user_notifications')->where('user_id', $this->userId(self::SECOND))->count());

        // Открыл документ — его уведомления прочитаны, остальные нет
        $this->loginAs(self::SECOND)->postJson("/api/v1/agreement/get/$first", ['lang' => 'ru'])->assertOk();
        $this->assertSame(1, $this->getJson('/api/v1/notifications')->json('unread'));

        // Чужое уведомление не отметить
        $mine = DB::table('user_notifications')->where('user_id', $this->userId(self::SECOND))->where('agreement_id', $secondId)->value('id');
        $this->loginAs(self::MEDIATOR)->postJson("/api/v1/notifications/$mine/read")->assertOk();
        $this->assertSame(1, $this->loginAs(self::SECOND)->getJson('/api/v1/notifications')->json('unread'));

        $this->postJson("/api/v1/notifications/$mine/read")->assertOk();
        $this->assertSame(0, $this->getJson('/api/v1/notifications')->json('unread'));

        // «Прочитать все» — только свои
        $this->loginAs(self::MEDIATOR)->postJson('/api/v1/notifications/read_all')->assertOk();
        $this->assertSame(0, DB::table('user_notifications')->where('user_id', $this->userId(self::MEDIATOR))->whereNull('read_at')->count());

        $this->asGuest()->getJson('/api/v1/notifications')->assertStatus(401);
    }

    // Лимит 60 запросов в минуту — у каждого свой, а не общий на адрес (офис за одним IP)
    public function test_request_limit_is_per_user()
    {
        $second = $this->createUser(self::SECOND)->createToken('test')->plainTextToken;
        $this->createUser(self::USER);
        $this->loginAs(self::USER);

        for ($i = 0; $i < 60; $i++) {
            $this->getJson('/api/v1/notifications')->assertOk();
        }

        $this->getJson('/api/v1/notifications')->assertStatus(429);

        // Другой человек с того же адреса; без нового входа — тот очистил бы счётчики
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->withToken($second)->getJson('/api/v1/notifications')->assertOk();
    }

    public function test_old_notifications_are_removed()
    {
        $this->create();
        DB::table('user_notifications')->limit(1)->update(['created_at' => now()->subDays(91)]);

        $this->assertSame(1, app(UserNotifier::class)->prune());
        $this->assertSame(1, DB::table('user_notifications')->count());
    }
}
