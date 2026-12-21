<?php

namespace Tests\Feature;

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
        $this->assertSame(3, (int) DB::table('signature_transactions')->sum('amount'));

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
