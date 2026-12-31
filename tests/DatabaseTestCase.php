<?php

namespace Tests;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Support\FakeSigex;

/**
 * Тесты с базой emediator_test (phpunit.xml): структура создаётся один раз за запуск,
 * каждый тест — в транзакции, которая откатывается. Люди вымышленные, SIGEX поддельный,
 * файлы документов — во временной папке.
 */
abstract class DatabaseTestCase extends TestCase
{
    const USER = ['iin' => '900101300001', 'last_name' => 'ТЕСТОВ', 'first_name' => 'АЙДАР', 'given_name' => 'СЕРИКОВИЧ'];
    const SECOND = ['iin' => '910202400002', 'last_name' => 'ПРИМЕРОВА', 'first_name' => 'АЛИЯ', 'given_name' => 'МАРАТОВНА'];
    const ATTORNEY = ['iin' => '920303300003', 'last_name' => 'ДОВЕРЕННЫЙ', 'first_name' => 'ОЛЖАС', 'given_name' => 'ЕРЛАНОВИЧ'];
    const MEDIATOR = ['iin' => '800404300004', 'last_name' => 'МЕДИАТОРОВ', 'first_name' => 'БАУЫРЖАН', 'given_name' => 'АСКАРОВИЧ'];
    const ADMIN = ['iin' => '810505300005', 'last_name' => 'АДМИНОВ', 'first_name' => 'ДАМИР', 'given_name' => 'КАНАТОВИЧ'];
    const STRANGER = ['iin' => '930606300006', 'last_name' => 'ПОСТОРОННИЙ', 'first_name' => 'НУРЛАН', 'given_name' => 'БОЛАТОВИЧ'];

    private static $migrated = false;

    /** @var FakeSigex */
    protected $sigex;

    protected $storage;

    protected function setUp(): void
    {
        parent::setUp();

        // Структура пересоздаётся с нуля: только в тестовой базе, иначе потеряются данные.
        // Сюда попадёт и закешированный конфиг (config:cache) — он не видит настройки phpunit.xml
        $database = DB::connection()->getDatabaseName();

        if (substr($database, -5) !== '_test') {
            $this->fail("Тесты запускаются только в базе *_test, а подключена «{$database}»");
        }

        if (!self::$migrated) {
            Artisan::call('migrate:fresh', ['--force' => true]);
            $this->loadDictionaries();
            self::$migrated = true;
        }

        DB::beginTransaction();
        Cache::flush();

        $this->storage = sys_get_temp_dir() . '/emediator-tests-' . getmypid();
        File::deleteDirectory($this->storage);
        $this->app->useStoragePath($this->storage);

        config([
            'logging.default' => 'null',
            'mail.default' => 'array',
            'app.frontend_url' => 'https://emediator.test',
            'constants.sigex_api' => FakeSigex::API,
            'monitoring.telegram_token' => null,
            'telegram.token' => null,
        ]);

        $this->sigex = FakeSigex::fake();
        Carbon::setTestNow('2026-06-15 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        File::deleteDirectory($this->storage);
        DB::disconnect();

        parent::tearDown();
    }

    private function loadDictionaries(): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS=0');

        foreach (json_decode(file_get_contents(__DIR__ . '/Fixtures/dictionaries.json'), true) as $table => $rows) {
            foreach (array_chunk($rows, 100) as $chunk) {
                DB::table($table)->insert($chunk);
            }
        }

        DB::statement('SET FOREIGN_KEY_CHECKS=1');
    }

    /* ---------- Люди ---------- */

    protected function createUser(array $person, array $roles = [4], ?string $email = null): User
    {
        $user = new User();
        $user->iin = $person['iin'];
        $user->first_name = mb_convert_case($person['first_name'], MB_CASE_TITLE);
        $user->last_name = mb_convert_case($person['last_name'], MB_CASE_TITLE);
        $user->given_name = mb_convert_case($person['given_name'], MB_CASE_TITLE);
        $user->lang_id = 2;
        $user->data = Crypt::encryptString(json_encode([
            'is_legal' => false,
            'phone' => '+7 (701) 000-00-04',
            'email' => $email,
            'location' => $this->location(),
        ]));
        $user->save();

        foreach ($roles as $role) {
            DB::table('users_roles')->insert(['user_id' => $user->user_id, 'role_type_id' => $role]);
        }

        return $user;
    }

    protected function createMediator(int $signatures = 3, ?string $email = 'mediator@example.test'): User
    {
        $user = $this->createUser(self::MEDIATOR, [3, 4], $email);

        DB::table('mediators')->insert([
            'user_id' => $user->user_id,
            'association_name_short' => 'ОО «Тест»',
            'association_name_full' => 'Тестовый центр медиации',
            'cert_num' => '777',
            'cert_date' => '2024-01-15',
            'status_type_id' => 1,
        ]);

        if ($signatures) {
            DB::table('signature_transactions')->insert([
                'user_id' => $user->user_id, 'type' => 'welcome', 'amount' => $signatures,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $user;
    }

    protected function location(): array
    {
        return ['id' => 3, 'is_district' => false, 'village' => null, 'street' => 'Тестовая', 'house' => '10', 'flat' => '5'];
    }

    // Войти настоящим входом через SIGEX; дальнейшие запросы — от этого человека
    protected function loginAs(array $person): self
    {
        $this->asGuest();

        $token = $this->postJson('/api/v1/auth/login', [
            'lang' => 'ru',
            'sigex' => ['nonce' => 'n', 'signature' => FakeSigex::signature($person), 'external' => true],
        ])->assertOk()->json('token');

        return $this->withToken($token);
    }

    // В приложении каждый запрос — с чистого листа, а в тесте вошедший пользователь запоминается
    protected function asGuest(): self
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        Cache::flush();

        return $this;
    }

    protected function userId(array $person): int
    {
        return (int) DB::table('users')->where('iin', $person['iin'])->value('user_id');
    }

    /* ---------- Документы ---------- */

    protected function party(array $person, string $phone, bool $inContract = true): array
    {
        return $person + ['data' => [
            'is_legal' => false,
            'phone' => $phone,
            'location' => $this->location(),
            'contract' => ['includes' => $inContract],
            'attorney' => ['includes' => false],
        ]];
    }

    protected function companyParty(array $person, string $phone): array
    {
        return array_replace_recursive($this->party($person, $phone), ['data' => [
            'is_legal' => true,
            'legal_form_id' => 1,
            'post_type_id' => 1,
            'bin' => '100140000001',
            'company_name' => 'Тест Компания',
            'company_location' => ['id' => 3, 'is_district' => false, 'village' => null, 'street' => 'Деловая', 'building' => '7', 'office' => '12'],
        ]]);
    }

    protected function withAttorney(array $party): array
    {
        $party['data']['attorney'] = [
            'includes' => true,
            'type_id' => 1,
            'num' => '55',
            'date' => '2026-01-10',
            'person' => self::ATTORNEY + ['data' => [
                'is_legal' => false, 'phone' => '+7 (701) 111-00-03', 'location' => $this->location(),
            ]],
        ];

        return $party;
    }

    protected function debtData(): array
    {
        return [
            'amount_of_debt' => '1 200 000',
            'basis_for_issuing_loan' => 'receipt',
            'receipt_date' => '2025-03-01',
            'repayment_start_date' => '2026-07-10',
            // Поле формы — строка: сложение месяцев обязано с ней работать
            'repayment_period' => '12',
            'bank_id' => 1,
            'iik' => 'KZ000000000000000000',
            'bik' => 'TESTKZKA',
        ];
    }

    protected function form(int $mediatorId, array $overrides = []): array
    {
        return array_replace([
            'lang' => 'ru',
            'step' => 4,
            'mediator_id' => $mediatorId,
            'agreement_type_id' => 6, // погашение долга
            'agreement_lang' => 'ru',
            'agreement_data' => $this->debtData(),
            'agreement_parties' => [
                $this->party(self::USER, '+7 (701) 111-22-33'),
                $this->party(self::SECOND, '+7 (702) 444-55-66'),
            ],
            'contract_lang' => 'ru',
            'contract_data' => [],
            'contract_points' => [
                ['content' => '<p>Вознаграждение медиатора — 50 000 тенге.</p>', 'children' => [
                    ['content' => '<p>Оплачивается до начала медиации.</p>', 'children' => []],
                ]],
            ],
        ], $overrides);
    }

    protected function sign(string $uuid, string $mode, array $person, ?array $signer = null)
    {
        $this->loginAs($person);

        return $this->postJson("/api/v1/agreement/sign/$uuid", [
            'mode' => $mode, 'lang' => 'ru', 'signature' => FakeSigex::signature($signer ?? $person),
        ]);
    }
}
