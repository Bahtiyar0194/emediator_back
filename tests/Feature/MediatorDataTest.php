<?php

namespace Tests\Feature;

use App\Services\AgreementService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Tests\DatabaseTestCase;

/**
 * Данные медиатора в документах не зависят от того, что стало с его записью позже
 */
class MediatorDataTest extends DatabaseTestCase
{
    private function createAgreement(): string
    {
        return $this->loginAs(self::USER)
            ->postJson('/api/v1/agreement/save', $this->form($this->userId(self::MEDIATOR)))
            ->assertOk()->json('uuid');
    }

    // Медиатор, с которым собирается PDF соглашения
    private function mediatorInPdf(callable $action)
    {
        $found = null;

        View::composer('agreements.debt_repayment', function ($view) use (&$found) {
            $found = collect($view->getData()['parties'])->firstWhere('is_mediator', 1);
        });

        $action();
        $this->assertNotNull($found, 'PDF соглашения не собирался');

        return $found;
    }

    // Администратор сохраняет карточку медиатора: с ролью медиатора или без неё
    private function saveCard(bool $isMediator, string $certNum = '777', int $status = 200): void
    {
        if (!$this->userId(self::ADMIN)) {
            $this->createUser(self::ADMIN, [1, 4]);
        }

        $this->loginAs(self::ADMIN)->postJson('/api/v1/users/update', [
            'lang' => 'ru',
            'user_id' => $this->userId(self::MEDIATOR),
            'first_name' => 'Бауыржан',
            'last_name' => 'Медиаторов',
            'data' => ['email' => 'mediator@example.test', 'phone' => '+7 (701) 000-00-04', 'location' => $this->location()],
            'new_roles' => [
                ['role_type_id' => 3, 'selected' => $isMediator],
                ['role_type_id' => 4, 'selected' => true],
            ],
            'mediator_is_selected' => $isMediator,
            'mediator' => [
                'association_name_short' => 'ОО «Тест»',
                'association_name_full' => 'Тестовый центр медиации',
                'cert_num' => $certNum,
                'cert_date' => '2024-01-15',
            ],
        ])->assertStatus($status);
    }

    private function record()
    {
        return DB::table('mediators')->where('user_id', $this->userId(self::MEDIATOR))->first();
    }

    public function test_new_certificate_does_not_change_a_created_agreement()
    {
        $this->createMediator();
        $uuid = $this->createAgreement();
        $this->saveCard(true, '888');

        $mediator = $this->mediatorInPdf(function () use ($uuid) {
            $this->sign($uuid, 'agreement', self::USER)->assertOk();
        });
        $this->assertSame('777', $mediator->mediator->cert_num);

        // В новом соглашении — новый сертификат
        $mediator = $this->mediatorInPdf(function () {
            $this->createAgreement();
        });
        $this->assertSame('888', $mediator->mediator->cert_num);
    }

    public function test_removed_mediator_finishes_agreements_but_gets_no_new_ones()
    {
        $this->createMediator();
        $uuid = $this->createAgreement();
        $id = $this->record()->id;

        $this->saveCard(false);
        $this->assertSame([$id, 2], [$this->record()->id, (int) $this->record()->status_type_id]);

        foreach ([self::USER, self::SECOND, self::MEDIATOR] as $person) {
            $this->sign($uuid, 'agreement', $person)->assertOk();
        }
        $this->assertSame(13, (int) DB::table('agreements')->where('uuid', $uuid)->value('status_type_id'));

        $this->loginAs(self::USER)
            ->postJson('/api/v1/agreement/save', $this->form($this->userId(self::MEDIATOR)))
            ->assertStatus(422)->assertJsonStructure(['mediator_id']);

        // В отчёте его соглашение остаётся
        $report = $this->loginAs(self::ADMIN)->getJson('/api/v1/reports/mediators?month=2026-06')->assertOk();
        $this->assertSame([false], array_column($report->json('mediators'), 'in_registry'));

        // Вернуть роль из карточки нельзя — только новой заявкой
        $this->saveCard(true, '888', 422);
        $this->assertSame([$id, 2, '777'], [$this->record()->id, (int) $this->record()->status_type_id, $this->record()->cert_num]);
        $this->assertFalse(DB::table('users_roles')->where('user_id', $this->userId(self::MEDIATOR))->where('role_type_id', 3)->exists());
    }

    public function test_removed_mediator_without_agreements_is_not_in_the_report()
    {
        $this->createMediator();
        $this->saveCard(false);

        $this->loginAs(self::ADMIN)->getJson('/api/v1/reports/mediators?month=2026-06')
            ->assertOk()->assertJsonCount(0, 'mediators');
    }

    // Блокировку, поставленную отдельно, сохранение карточки не снимает
    public function test_saving_the_card_does_not_unblock_a_mediator()
    {
        $this->createMediator();
        DB::table('mediators')->update(['status_type_id' => 2]);
        $this->saveCard(true);

        $this->assertSame(2, (int) $this->record()->status_type_id);
    }

    public function test_migration_fills_existing_agreements()
    {
        $this->createMediator();

        $same = $this->createAgreement();   // договор создан вместе с соглашением
        $older = $this->createAgreement();  // договор старше: соглашение правили после его подписания
        $ids = DB::table('agreements')->pluck('agreement_id', 'uuid');
        $contract = DB::table('mediation_contracts')->where('agreement_id', $ids[$older])->value('mediation_contract_id');
        DB::table('mediation_contract_parties')->where('mediation_contract_id', $contract)->update(['created_at' => '2026-01-01 00:00:00']);

        DB::table('agreement_parties')->where('is_mediator', 1)->update(['party_snapshot' => null]);
        DB::table('mediators')->update(['cert_num' => '888']);

        $this->runMigration();
        $this->assertSame('777', $this->storedCertificate($ids[$same]));
        $this->assertSame('888', $this->storedCertificate($ids[$older]));

        // Записи медиатора уже нет — данные из договора
        DB::table('agreement_parties')->where('is_mediator', 1)->update(['party_snapshot' => null]);
        DB::table('mediators')->delete();

        $this->runMigration();
        $this->assertSame('777', $this->storedCertificate($ids[$older]));
    }

    private function runMigration(): void
    {
        require_once database_path('migrations/2026_12_17_150000_add_mediator_snapshot_to_agreement_parties.php');
        (new \AddMediatorSnapshotToAgreementParties())->up();
    }

    private function storedCertificate($agreementId)
    {
        $party = DB::table('agreement_parties')->where('agreement_id', $agreementId)->where('is_mediator', 1)->first();
        $service = app(AgreementService::class);

        return $service->contract_party_mediator($service->apply_contract_party_snapshot($party))->cert_num;
    }
}
