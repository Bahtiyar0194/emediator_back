<?php

namespace Tests\Feature;

use App\Support\BilingualText;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\DatabaseTestCase;
use Tests\Support\FakeSigex;

class JoiningContractTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['joining_contract' => [
            'enabled' => true,
            'version' => '1',
        ]]);
    }

    // Отправленная и одобренная заявка
    private function approved(): int
    {
        $user = $this->createUser(self::USER);
        $id = DB::table('mediator_applications')->insertGetId([
            'user_id' => $user->user_id,
            'status' => 'pending',
            'data' => Crypt::encryptString(json_encode([
                'phone' => '+7 (701) 555-44-33', 'email' => 'new@example.test', 'location_id' => 3, 'is_district' => false,
                'association_name_short' => 'ОО «Новое»', 'association_name_full' => 'Новый центр медиации',
                'cert_num' => '1001', 'cert_date' => '2025-02-03', 'registry_url' => null,
                'languages' => ['ru'], 'specializations' => ['family'], 'about' => null,
            ])),
            'submitted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->createUser(self::ADMIN, [1, 4]);
        $this->loginAs(self::ADMIN)->postJson("/api/v1/mediator_applications/$id/approve")->assertOk();

        return $id;
    }

    private function prepare(): string
    {
        return $this->postJson('/api/v1/joining_contract')->assertOk()->json('uuid');
    }

    private function signContract(string $uuid, array $signer)
    {
        return $this->postJson("/api/v1/joining_contract/$uuid/sign", ['signature' => FakeSigex::signature($signer)]);
    }

    private function isMediator(array $person): bool
    {
        return DB::table('users_roles')->where(['user_id' => $this->userId($person), 'role_type_id' => 3])->exists();
    }

    public function test_new_mediator_gets_the_role_only_after_signing()
    {
        $id = $this->approved();
        $this->assertFalse($this->isMediator(self::USER));
        $this->assertSame(0, DB::table('mediators')->count());

        $this->loginAs(self::USER)->getJson('/api/v1/cabinet/profile')->assertOk()
            ->assertJson(['mediator' => null, 'application' => ['status' => 'signing'], 'contract' => ['required' => true, 'signed' => null]]);

        $uuid = $this->prepare();
        $this->assertSame($uuid, $this->prepare()); // повторное открытие — тот же документ
        $original = $this->get("/api/v1/joining_contract/$uuid/file")->assertOk()->getContent();
        $this->assertStringStartsWith('%PDF', $original);
        $this->assertStringNotContainsString('1001', DB::table('joining_contracts')->value('data'));

        // Чужой ключ: ни подписи, ни роли
        $this->signContract($uuid, self::SECOND)->assertStatus(400)->assertJson(['sigex_error' => true]);
        $this->assertFalse($this->isMediator(self::USER));

        $this->signContract($uuid, self::USER)->assertOk();
        $this->signContract($uuid, self::USER)->assertOk(); // повтор ничего не меняет

        // В SIGEX ушёл ровно тот файл, который человек видел
        $document = end($this->sigex->documents);
        $this->assertSame($original, $document['data']);
        $this->assertSame([self::USER['iin']], $document['signers']);

        $this->assertTrue($this->isMediator(self::USER));
        $this->assertSame('1001', DB::table('mediators')->value('cert_num'));
        $this->assertSame(\App\Services\SignatureBalance::WELCOME, (int) DB::table('signature_transactions')->sum('amount'));

        $profile = $this->getJson('/api/v1/cabinet/profile')->assertJson([
            'application' => ['status' => 'approved'], 'contract' => ['required' => false, 'signed' => ['uuid' => $uuid, 'version' => '1']],
        ]);
        $this->assertStringStartsWith('2026-06-15', $profile->json('contract.signed.signed_at'));
        $this->postJson('/api/v1/joining_contract')->assertStatus(422);

        $this->assertNotSame($original, $this->get("/api/v1/joining_contract/$uuid/file")->assertOk()->getContent());
        $this->assertSame('CMS:' . $original, $this->get("/api/v1/joining_contract/$uuid/cms")->assertOk()->getContent());

        // Администратор видит договор, посторонний — нет
        $this->loginAs(self::ADMIN)->getJson('/api/v1/mediator_applications')
            ->assertJson(['contract_enabled' => true, 'applications' => [['id' => $id, 'contract' => ['uuid' => $uuid]]]]);
        $this->get("/api/v1/joining_contract/$uuid/file")->assertOk();
        $this->createUser(self::STRANGER);
        $this->loginAs(self::STRANGER)->get("/api/v1/joining_contract/$uuid/file")->assertNotFound();
        $this->getJson("/api/v1/joining_contract/$uuid/cms")->assertNotFound();
    }

    public function test_approved_application_can_be_withdrawn_or_declined_before_signing()
    {
        $id = $this->approved();
        $uuid = $this->loginAs(self::USER)->prepare();

        $this->loginAs(self::ADMIN)->postJson("/api/v1/mediator_applications/$id/decline", ['status' => 'returned', 'comment' => 'Номер'])->assertOk();
        $this->loginAs(self::USER)->signContract($uuid, self::USER)->assertStatus(422);
        $this->assertFalse($this->isMediator(self::USER));

        DB::table('mediator_applications')->update(['status' => 'signing']);
        $this->postJson('/api/v1/cabinet/application/withdraw')->assertOk();
        $this->assertNull($this->getJson('/api/v1/cabinet/profile')->json('contract'));
    }

    public function test_existing_mediator_signs_the_current_text()
    {
        $mediator = $this->createMediator();
        $this->loginAs(self::MEDIATOR)->getJson('/api/v1/cabinet/profile')->assertJson(['contract' => ['required' => true]]);
        $old = $this->prepare();

        // Данные изменились: прежний черновик подписать нельзя, готовится новый
        DB::table('mediators')->update(['cert_num' => '778']);
        $this->signContract($old, self::MEDIATOR)->assertStatus(422);
        $uuid = $this->prepare();
        $this->assertNotSame($old, $uuid);
        $this->signContract($old, self::MEDIATOR)->assertNotFound();
        $this->signContract($uuid, self::MEDIATOR)->assertOk();

        // Роль и стартовые подписи второй раз не выдаются
        $this->assertSame(3, (int) DB::table('signature_transactions')->where('user_id', $mediator->user_id)->sum('amount'));
        $this->getJson('/api/v1/cabinet/profile')->assertJson(['contract' => ['required' => false]]);

        // Новая редакция: подписать заново, прежний договор остаётся
        config(['joining_contract.version' => '2']);
        $this->getJson('/api/v1/cabinet/profile')->assertJson(['contract' => ['required' => true, 'signed' => ['uuid' => $uuid, 'version' => '1']]]);
        $this->signContract($this->prepare(), self::MEDIATOR)->assertOk();
        $this->assertSame(['1', '2'], DB::table('joining_contracts')->orderBy('id')->pluck('version')->all());
        $this->get("/api/v1/joining_contract/$uuid/file")->assertOk();
    }

    private function notificationTypes(): array
    {
        return DB::table('user_notifications')->where('user_id', $this->userId(self::MEDIATOR))->orderBy('id')->pluck('type')->all();
    }

    private function runNotices(string $time): void
    {
        Carbon::setTestNow($time);
        $this->artisan('joining-contract:notify')->assertExitCode(0);
    }

    public function test_existing_mediator_is_reminded_until_the_contract_is_signed()
    {
        $this->createMediator();
        $this->createUser(self::USER);

        $this->loginAs(self::MEDIATOR)->getJson('/api/v1/auth/me')->assertJson(['joining_contract' => null]);

        $this->runNotices('2026-06-15 12:00:00');
        $this->runNotices('2026-06-15 13:00:00');
        $this->runNotices('2026-07-07 12:00:00');
        $this->assertSame(['contract_notice'], $this->notificationTypes());
        $this->assertSame(1, DB::table('user_notifications')->count()); // не медиаторам — ничего

        $this->loginAs(self::MEDIATOR)->getJson('/api/v1/auth/me')->assertJson(['joining_contract' => ['due' => '2026-07-15', 'overdue' => false]]);
        $this->loginAs(self::MEDIATOR)->getJson('/api/v1/cabinet/profile')->assertJson(['contract_notice' => ['due' => '2026-07-15', 'overdue' => false]]);
        $this->getJson('/api/v1/notifications?lang=ru')->assertJson([
            'unread' => 1, 'items' => [['type' => 'contract_notice', 'uuid' => null, 'due' => '2026-07-15']],
        ]);

        $this->runNotices('2026-07-08 00:30:00');
        $this->runNotices('2026-07-13 23:00:00');
        $this->assertSame(['contract_notice', 'contract_reminder'], $this->notificationTypes());
        $this->runNotices('2026-07-14 09:00:00');
        $this->runNotices('2026-07-15 23:30:00'); // последний день — ещё не просрочено
        $this->assertSame(['contract_notice', 'contract_reminder', 'contract_reminder'], $this->notificationTypes());
        $this->runNotices('2026-07-16 00:30:00');
        $this->runNotices('2026-08-20 00:30:00');
        $this->assertSame(['contract_notice', 'contract_reminder', 'contract_reminder', 'contract_overdue'], $this->notificationTypes());

        $this->signContract($this->prepare(), self::MEDIATOR)->assertOk();
        $this->loginAs(self::MEDIATOR)->getJson('/api/v1/auth/me')->assertJson(['joining_contract' => null]);
        $this->getJson('/api/v1/notifications?lang=ru')->assertJson(['unread' => 0]);

        // Новая редакция — новый срок
        config(['joining_contract.version' => '2']);
        $this->runNotices('2026-08-21 12:00:00');
        $this->loginAs(self::MEDIATOR)->getJson('/api/v1/auth/me')->assertJson(['joining_contract' => ['due' => '2026-09-20', 'overdue' => false]]);
    }

    public function test_after_the_deadline_only_new_agreements_are_closed()
    {
        $id = $this->createMediator()->user_id;
        $this->createUser(self::USER);
        $this->runNotices('2026-06-15 12:00:00');

        $uuid = $this->loginAs(self::USER)->postJson('/api/v1/agreement/save', $this->form($id))->assertOk()->json('uuid');
        Carbon::setTestNow('2026-07-16 12:00:00');

        // Новое — нельзя: другому человеку без подробностей, самому медиатору — что сделать
        $this->postJson('/api/v1/agreement/save', $this->form($id))->assertStatus(422)
            ->assertJson(['mediator_id' => [__('agreement.mediator_on_hold')]]);
        $this->assertTrue($this->getJson('/api/v1/agreement/get_attributes?lang=ru')->assertOk()->json('mediators.0.on_hold'));
        $this->loginAs(self::MEDIATOR)->postJson('/api/v1/agreement/save', $this->form($id))->assertStatus(422)
            ->assertJson(['mediator_id' => [__('agreement.joining_contract_overdue')]]);

        // Начатое можно изменить и подписать
        $this->loginAs(self::USER)->postJson('/api/v1/agreement/save', ['uuid' => $uuid] + $this->form($id))->assertOk();

        foreach ([self::USER, self::SECOND, self::MEDIATOR] as $person) {
            $this->sign($uuid, 'agreement', $person)->assertOk();
        }

        $this->loginAs(self::MEDIATOR)->signContract($this->prepare(), self::MEDIATOR)->assertOk();
        $this->loginAs(self::USER)->postJson('/api/v1/agreement/save', $this->form($id))->assertOk();
    }

    public function test_unsigned_mediators_are_visible_to_the_super_admin()
    {
        $id = $this->createMediator()->user_id;
        $this->createUser(self::ADMIN, [2, 4]);
        $this->runNotices('2026-06-15 12:00:00');
        $found = fn (string $filter) => $this->postJson('/api/v1/users/get', ['lang' => 'ru', 'joining_contract' => $filter])->assertOk()->json('total');

        // Обычный администратор фильтра не видит, и на сервере он не действует
        $this->loginAs(self::ADMIN)->postJson('/api/v1/users/get_user_attributes', ['lang' => 'ru'])->assertJson(['joining_contract' => false]);
        $this->assertSame(2, $found('unsigned'));
        $this->assertNull($this->postJson("/api/v1/users/get/$id", ['lang' => 'ru'])->json('joining_contract'));

        DB::table('users_roles')->insert(['user_id' => $this->userId(self::ADMIN), 'role_type_id' => 1]);
        $this->postJson('/api/v1/users/get_user_attributes', ['lang' => 'ru'])->assertJson(['joining_contract' => true]);
        $this->assertSame([1, 0], [$found('unsigned'), $found('overdue')]);
        Carbon::setTestNow('2026-07-16 12:00:00');
        $this->assertSame([1, 1], [$found('unsigned'), $found('overdue')]);
        $this->postJson("/api/v1/users/get/$id", ['lang' => 'ru'])
            ->assertJson(['joining_contract' => ['required' => true, 'signed' => null, 'notice' => ['due' => '2026-07-15', 'overdue' => true]]]);
    }

    public function test_the_operator_does_not_sign_a_contract_with_themselves()
    {
        $this->createMediator();
        DB::table('operator_details')->update(['iin' => self::MEDIATOR['iin']]);
        $this->runNotices('2026-06-15 12:00:00');

        $this->assertSame([], $this->notificationTypes());
        $this->assertNull($this->loginAs(self::MEDIATOR)->getJson('/api/v1/cabinet/profile')->assertOk()->json('contract'));
    }

    public function test_nobody_is_notified_while_the_contract_is_off()
    {
        $this->createMediator();
        config(['joining_contract.enabled' => false]);
        $this->runNotices('2026-06-15 12:00:00');

        $this->assertSame(0, DB::table('user_notifications')->count());
        $this->loginAs(self::MEDIATOR)->getJson('/api/v1/auth/me')->assertJson(['joining_contract' => null]);
    }

    // Казахский и русский тексты — абзац напротив абзаца; разошлись по структуре — PDF не собирается
    public function test_both_texts_go_side_by_side()
    {
        $rows = BilingualText::rows('<h2>1. Бөлім</h2><p>1.1. Мәтін</p><ul><li>а</li><li>б</li></ul>', '<h2>1. Раздел</h2><p>1.1. Текст</p><ul><li>а</li><li>б</li></ul>');
        $this->assertSame([['<h2>1. Бөлім</h2><p>1.1. Мәтін</p>', '<h2>1. Раздел</h2><p>1.1. Текст</p>'], ['<ul><li>а</li></ul>', '<ul><li>а</li></ul>'], ['<ul><li>б</li></ul>', '<ul><li>б</li></ul>']], $rows);

        $this->expectException(\RuntimeException::class);
        BilingualText::rows('<p>1.1.</p><ul><li>а</li></ul>', '<p>1.1.</p><ul><li>а</li><li>б</li></ul>');
    }

    public function test_new_operator_details_need_a_new_draft()
    {
        $this->createMediator();
        $old = $this->loginAs(self::MEDIATOR)->prepare();

        DB::table('operator_details')->update(['legal_address_ru' => 'г. Тестоград, ул. Новая, 1']);
        $this->signContract($old, self::MEDIATOR)->assertStatus(422);
        $uuid = $this->prepare();
        $this->assertNotSame($old, $uuid);

        // Подписанный договор с прежними данными остаётся в силе
        $this->signContract($uuid, self::MEDIATOR)->assertOk();
        DB::table('operator_details')->update(['email' => 'new@example.test']);
        $this->getJson('/api/v1/cabinet/profile')->assertJson(['contract' => ['required' => false]]);
    }

    public function test_signing_in_the_egov_app()
    {
        $this->approved();
        $uuid = $this->loginAs(self::USER)->prepare();
        $original = $this->get("/api/v1/joining_contract/$uuid/file")->getContent();

        // Чужой договор через QR не подписать
        $this->createUser(self::STRANGER);
        $this->loginAs(self::STRANGER)->postJson('/api/v1/auth/get_qr', ['data' => $uuid, 'mode' => 'sign'])->assertForbidden();

        $qr = $this->loginAs(self::USER)->postJson('/api/v1/auth/get_qr', ['data' => $uuid, 'mode' => 'sign'])->assertOk()->json();
        Http::assertSent(function ($request) use ($qr) {
            return data_get($request->data(), 'whenDone.backUrl') === 'https://emediator.test/dashboard/profile?d=' . $qr['return_key'];
        });

        $url = $this->postJson('/api/v1/auth/send_qr', [
            'url' => $qr['signURL'], 'return_key' => $qr['return_key'], 'title' => ['nameRu' => 'Договор присоединения'],
        ])->assertOk()->json('url');
        $this->assertSame($original, base64_decode(end($this->sigex->qr)));

        $this->postJson('/api/v1/auth/sign_return', ['key' => $qr['return_key']])->assertJson(['mode' => 'joining', 'status' => 'pending']);

        $this->sigex->phoneSignature = FakeSigex::signature(self::USER);
        $this->asGuest()->postJson('/api/v1/auth/sign_qr', [
            'url' => $url, 'data' => $uuid, 'lang' => 'ru', 'mode' => 'sign', 'return_key' => $qr['return_key'],
        ])->assertOk()->assertJson(['signed' => true, 'mode' => 'joining', 'uuid' => $uuid]);

        $this->assertTrue($this->isMediator(self::USER));
        $this->loginAs(self::USER)->postJson('/api/v1/auth/sign_return', ['key' => $qr['return_key']])->assertJson(['status' => 'signed']);
    }

    public function test_without_operator_details_the_contract_is_off()
    {
        DB::table('operator_details')->update(['iin' => '']);
        $this->approved();

        $this->assertTrue($this->isMediator(self::USER));
        $this->assertNull($this->loginAs(self::USER)->getJson('/api/v1/cabinet/profile')->json('contract'));
        $this->postJson('/api/v1/joining_contract')->assertStatus(422);
    }
}
