<?php

namespace Tests\Feature;

use App\Mail\MediatorSignTurn;
use App\Support\DocumentFiles;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Tests\DatabaseTestCase;
use Tests\Support\FakeSigex;

class AgreementTest extends DatabaseTestCase
{
    const STATUS_NEW = 11;
    const STATUS_PARTLY = 12;
    const STATUS_SIGNED = 13;

    private function create(array $overrides = []): string
    {
        $mediator = $this->userId(self::MEDIATOR) ?: $this->createMediator()->user_id;

        return $this->loginAs(self::USER)
            ->postJson('/api/v1/agreement/save', $this->form($mediator, $overrides))
            ->assertOk()->json('uuid');
    }

    private function agreement(string $uuid)
    {
        return DB::table('agreements')->where('uuid', $uuid)->first();
    }

    private function contract(string $uuid)
    {
        return DB::table('mediation_contracts')->where('agreement_id', $this->agreement($uuid)->agreement_id)->first();
    }

    private function balance(): int
    {
        return (int) DB::table('signature_transactions')->where('user_id', $this->userId(self::MEDIATOR))->sum('amount');
    }

    public function test_steps_of_the_form_save_nothing()
    {
        $mediator = $this->createMediator();
        $this->loginAs(self::USER);

        foreach ([1, 2, 3] as $step) {
            $response = $this->postJson('/api/v1/agreement/save', $this->form($mediator->user_id, ['step' => $step]))->assertOk();

            if ($step === 2) {
                foreach (['preview', 'contract_preview'] as $key) {
                    $this->assertStringContainsString('ТЕСТОВ', mb_strtoupper($response->json("$key.ru")));
                    $this->assertStringContainsString('Медиаторов', $response->json("$key.kk"));
                }
            }
        }

        $this->assertSame(0, DB::table('agreements')->count());
    }

    public function test_saved_agreement_is_encrypted_in_the_database_and_on_disk()
    {
        $uuid = $this->create();
        $row = $this->agreement($uuid);

        $this->assertSame(self::STATUS_NEW, (int) $row->status_type_id);
        $this->assertStringNotContainsString('1 200 000', $row->data);
        $this->assertSame(3, DB::table('agreement_parties')->where('agreement_id', $row->agreement_id)->count());
        $this->assertSame(3, DB::table('mediation_contract_parties')->count());

        foreach ([['agreement', $uuid], ['contract', $this->contract($uuid)->uuid]] as [$type, $id]) {
            foreach (['original', 'signed'] as $version) {
                $this->assertStringStartsWith('%PDF', DocumentFiles::get($type, $version, $id));
                $this->assertStringNotContainsString('%PDF', File::get(DocumentFiles::path($type, $version, $id)));
            }
        }

        $this->postJson("/api/v1/agreement/get/$uuid", ['lang' => 'ru'])->assertOk()->assertJson([
            'agreement' => ['data' => ['amount_of_debt' => '1 200 000'], 'parties' => [
                ['last_name' => 'Тестов', 'data' => ['phone' => '+7 (701) 111-22-33']],
            ]],
            'contract' => ['data' => ['lang' => 'ru']],
        ]);
    }

    public function test_form_validation()
    {
        $mediator = $this->createMediator();
        $this->loginAs(self::USER);
        $party = $this->party(self::USER, '+7 (701) 111-22-33');

        $cases = [
            'agreement_parties' => ['agreement_parties' => [$party]],
            'agreement_parties.1.iin' => ['agreement_parties' => [$party, $party]],
            'contract_points' => ['contract_points' => [['content' => '<p> </p>', 'children' => []]]],
            'agreement_data.iik' => ['agreement_data' => array_diff_key($this->debtData(), ['iik' => 1])],
            'mediator_id' => ['mediator_id' => 999999],
            'agreement_type_id' => ['agreement_type_id' => 5], // тип без формы
        ];

        foreach ($cases as $field => $overrides) {
            $response = $this->postJson('/api/v1/agreement/save', $this->form($mediator->user_id, $overrides))->assertStatus(422);
            $this->assertArrayHasKey($field, $response->json());
        }

        $this->assertSame(0, DB::table('agreements')->count());
    }

    public function test_only_the_initiator_edits_and_signatures_are_reset()
    {
        $uuid = $this->create();
        $oldContract = $this->contract($uuid)->uuid;
        $form = $this->form($this->userId(self::MEDIATOR), [
            'uuid' => $uuid,
            'agreement_data' => ['amount_of_debt' => '900 000'] + $this->debtData(),
        ]);

        $this->loginAs(self::SECOND)->postJson('/api/v1/agreement/save', $form)->assertStatus(403);
        $this->sign($uuid, 'agreement', self::USER)->assertOk();
        $this->assertSame(self::STATUS_PARTLY, (int) $this->agreement($uuid)->status_type_id);

        $this->loginAs(self::USER)->postJson('/api/v1/agreement/save', $form)->assertOk();

        $this->assertSame(self::STATUS_NEW, (int) $this->agreement($uuid)->status_type_id);
        $this->assertNull($this->agreement($uuid)->sigex_document_id);
        $this->assertSame(0, DB::table('agreement_parties')->whereNotNull('sigex_sign_id')->count());
        $this->assertFalse(DocumentFiles::exists('contract', 'original', $oldContract));
    }

    // Договор, который уже подписали, при правке соглашения остаётся прежним
    public function test_signed_contract_survives_editing()
    {
        $uuid = $this->create();
        $contract = $this->contract($uuid);
        $this->sign($uuid, 'contract', self::USER)->assertOk();
        $original = DocumentFiles::get('contract', 'original', $contract->uuid);

        $this->loginAs(self::USER)
            ->postJson('/api/v1/agreement/save', $this->form($this->userId(self::MEDIATOR), ['uuid' => $uuid]))->assertOk();

        $this->assertSame($contract->uuid, $this->contract($uuid)->uuid);
        $this->assertSame($original, DocumentFiles::get('contract', 'original', $contract->uuid));
        $this->assertSame(1, DB::table('mediation_contract_parties')->whereNotNull('sigex_sign_id')->count());
    }

    public function test_mediator_email_can_be_turned_off()
    {
        Mail::fake();
        config(['mail.notifications' => false]);
        $uuid = $this->create();

        $this->sign($uuid, 'contract', self::USER)->assertOk();
        $this->sign($uuid, 'contract', self::SECOND)->assertOk();

        Mail::assertNothingSent();
        $this->assertSame(0, DB::table('mediator_notifications')->count());
    }

    public function test_mediator_turns_email_off_in_profile()
    {
        Mail::fake();
        config(['mail.notifications' => true]);
        $uuid = $this->create();

        $this->loginAs(self::MEDIATOR)->postJson('/api/v1/cabinet/email_notifications', ['enabled' => false])->assertOk();
        $this->sign($uuid, 'contract', self::USER)->assertOk();
        $this->sign($uuid, 'contract', self::SECOND)->assertOk();
        Mail::assertNothingSent();
    }

    public function test_full_signing_cycle()
    {
        Mail::fake();
        config(['mail.notifications' => true]);
        $uuid = $this->create();
        $contract = $this->contract($uuid);
        $letters = 0;

        foreach (['contract' => $contract->uuid, 'agreement' => $uuid] as $mode => $fileId) {
            $original = DocumentFiles::get($mode, 'original', $fileId);
            $unsigned = DocumentFiles::get($mode, 'signed', $fileId);

            // Медиатор — последним
            $this->sign($uuid, $mode, self::MEDIATOR)->assertStatus(409)->assertJson(['code' => 4572]);
            $this->sign($uuid, $mode, self::USER)->assertOk();
            Mail::assertSent(MediatorSignTurn::class, $letters);

            // Подошла очередь медиатора — письмо
            $this->sign($uuid, $mode, self::SECOND)->assertOk();
            Mail::assertSent(MediatorSignTurn::class, ++$letters);
            $this->sign($uuid, $mode, self::MEDIATOR)->assertOk();

            // В SIGEX ушёл ровно оригинал, и после подписей он не изменился
            $sigexDocument = end($this->sigex->documents);
            $this->assertTrue($original === $sigexDocument['data']);
            $this->assertCount(3, $sigexDocument['signatures']);
            $this->assertTrue($original === DocumentFiles::get($mode, 'original', $fileId));
            $this->assertFalse($unsigned === DocumentFiles::get($mode, 'signed', $fileId));
        }

        $this->assertSame(self::STATUS_SIGNED, (int) $this->agreement($uuid)->status_type_id);
        $this->assertSame(self::STATUS_SIGNED, (int) $this->contract($uuid)->status_type_id);
        $this->assertSame(0, DB::table('agreement_parties')->whereNull('signed_at')->count());

        // Одно соглашение — одна подпись из пакета; договор бесплатный
        $this->assertSame(2, $this->balance());

        // Подписанное всеми не редактируется
        $this->loginAs(self::USER)
            ->postJson('/api/v1/agreement/save', $this->form($this->userId(self::MEDIATOR), ['uuid' => $uuid]))
            ->assertStatus(403);

        $cms = $this->get("/api/v1/agreement/cms/agreement/$uuid")->assertOk();
        $this->assertTrue('CMS:' . DocumentFiles::get('agreement', 'original', $uuid) === $cms->getContent());
    }

    public function test_signature_time_is_stored_in_kazakhstan_time()
    {
        $uuid = $this->create();
        $this->sign($uuid, 'agreement', self::USER)->assertOk();

        $expected = now()->copy()->setTimezone('Asia/Almaty')->format('Y-m-d H:i:s');
        $this->assertSame($expected, DB::table('agreement_parties')->whereNotNull('signed_at')->value('signed_at'));
    }

    public function test_mediator_without_signatures_cannot_finish_the_agreement()
    {
        $this->createMediator(0);
        $uuid = $this->create();

        $this->sign($uuid, 'agreement', self::USER)->assertOk();
        $this->sign($uuid, 'agreement', self::SECOND)->assertOk();
        $this->sign($uuid, 'agreement', self::MEDIATOR)->assertStatus(409)->assertJson(['code' => 'no_signatures']);

        $this->assertSame(self::STATUS_PARTLY, (int) $this->agreement($uuid)->status_type_id);
    }

    public function test_who_may_sign()
    {
        $uuid = $this->create();

        $this->sign($uuid, 'agreement', self::STRANGER)->assertStatus(403);

        // Вошёл один, подписал ключом постороннего: SIGEX отклоняет, ничего не меняется
        $this->sign($uuid, 'agreement', self::USER, self::STRANGER)->assertStatus(400)
            ->assertJson(['sigex_error' => true, 'message' => 'Signer is not allowed']);

        $this->assertSame(self::STATUS_NEW, (int) $this->agreement($uuid)->status_type_id);
        $this->assertNull($this->agreement($uuid)->sigex_document_id);
    }

    public function test_representative_signs_for_the_party()
    {
        $uuid = $this->create(['agreement_parties' => [
            $this->withAttorney($this->party(self::USER, '+7 (701) 111-22-33')),
            $this->companyParty(self::SECOND, '+7 (702) 444-55-66'),
        ]]);

        // Ждут подписи представителя, а не самой стороны: и в карточке, и в метке строки, и в меню
        $mine = fn (array $person) => $this->loginAs($person)->postJson('/api/v1/agreement/get')->assertOk()->json('summary.awaiting_my_signature');
        $this->assertSame(0, $mine(self::USER));
        $this->assertSame(1, $mine(self::ATTORNEY));
        $this->assertSame(0, $this->loginAs(self::USER)->getJson('/api/v1/notifications?lang=ru')->json('menu.sign'));
        $this->assertSame(1, $this->loginAs(self::ATTORNEY)->getJson('/api/v1/notifications?lang=ru')->json('menu.sign'));

        $this->sign($uuid, 'agreement', self::ATTORNEY)->assertOk();

        $this->assertSame([self::USER['iin']], DB::table('agreement_parties')
            ->join('users', 'users.user_id', '=', 'agreement_parties.user_id')
            ->whereNotNull('sigex_sign_id')->pluck('iin')->all());
    }

    public function test_signing_in_the_egov_app()
    {
        $uuid = $this->create();

        $qr = $this->postJson('/api/v1/auth/get_qr', ['data' => $uuid, 'mode' => 'sign'])->assertOk();
        $key = $qr->json('return_key');

        $this->postJson('/api/v1/auth/send_qr', ['url' => $qr->json('signURL'), 'return_key' => $key, 'title' => ['nameRu' => 'Соглашение']])->assertOk();
        $this->assertTrue(DocumentFiles::get('agreement', 'original', $uuid) === base64_decode($this->sigex->qr[$qr->json('signURL')]));
        $this->postJson('/api/v1/auth/sign_return', ['key' => $key])->assertOk()->assertJson(['status' => 'pending', 'uuid' => $uuid]);

        // Подпись сохраняет сервер, даже если вкладка со входом уже закрыта
        $this->asGuest();
        $this->sigex->phoneSignature = FakeSigex::signature(self::USER);
        $this->postJson('/api/v1/auth/sign_qr', ['url' => $qr->json('signURL'), 'data' => $uuid, 'lang' => 'ru', 'mode' => 'sign', 'return_key' => $key])
            ->assertOk()->assertJson(['signed' => true, 'mode' => 'agreement']);

        $this->assertSame(self::STATUS_PARTLY, (int) $this->agreement($uuid)->status_type_id);
        $this->loginAs(self::USER)->postJson('/api/v1/auth/sign_return', ['key' => $key])->assertOk()->assertJson(['status' => 'signed']);

        // Чужой документ в QR не превратить
        $this->loginAs(self::STRANGER)->postJson('/api/v1/auth/get_qr', ['data' => $uuid, 'mode' => 'sign'])->assertStatus(403);
    }

    public function test_list_shows_only_own_agreements()
    {
        $uuid = $this->create();

        $this->assertStringContainsString($uuid, $this->loginAs(self::SECOND)->postJson('/api/v1/agreement/get')->assertOk()->getContent());
        $this->assertStringNotContainsString($uuid, $this->loginAs(self::STRANGER)->postJson('/api/v1/agreement/get')->assertOk()->getContent());
        $this->postJson("/api/v1/agreement/get/$uuid", ['lang' => 'ru'])->assertStatus(403);
        $this->asGuest()->postJson('/api/v1/agreement/get')->assertStatus(401);
    }

    public function test_custom_text_is_cleaned_and_can_be_saved_as_a_template()
    {
        $uuid = $this->create([
            'agreement_type_id' => 27,
            'points' => [['content' => '<p>Текст<script>alert(1)</script></p>', 'children' => []]],
            'custom_template' => ['save' => true, 'name' => 'мой шаблон'],
        ]);

        $points = $this->postJson("/api/v1/agreement/get/$uuid", ['lang' => 'ru'])->assertOk()->json('agreement.points');
        $this->assertStringContainsString('Текст', $points[0]['content']);
        $this->assertStringNotContainsString('script', $points[0]['content']);

        $templates = $this->getJson('/api/v1/agreement/get_my_templates')->assertOk()->json();
        $this->assertStringContainsString('Мой Шаблон', json_encode($templates, JSON_UNESCAPED_UNICODE));
    }
}
