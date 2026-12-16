<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\DatabaseTestCase;

class AdminTest extends DatabaseTestCase
{
    public function test_admin_api_is_closed_for_others()
    {
        $mediator = $this->createMediator();
        $this->loginAs(self::MEDIATOR);

        $this->postJson('/api/v1/users/get')->assertStatus(403);
        $this->getJson('/api/v1/billing/orders')->assertStatus(403);
        $this->getJson('/api/v1/reports/mediators')->assertStatus(403);
        $this->postJson('/api/v1/billing/add', ['user_id' => $mediator->user_id, 'type' => 'grant', 'amount' => 100])->assertStatus(403);
    }

    public function test_package_order_is_approved_once()
    {
        $mediator = $this->createMediator();
        $this->createUser(self::ADMIN, [2, 4]);
        $package = DB::table('signature_packages')->orderBy('id')->first();

        $this->loginAs(self::MEDIATOR)->postJson('/api/v1/billing/order', ['package_id' => $package->id, 'lang' => 'ru'])->assertOk();
        $order = DB::table('signature_orders')->value('id');
        $this->getJson('/api/v1/billing/me')->assertOk()->assertJson(['payer' => true, 'balance' => 3, 'starter_only' => true]);

        $this->loginAs(self::ADMIN)->getJson('/api/v1/billing/orders/pending-count')->assertOk();
        $this->postJson("/api/v1/billing/orders/$order/approve", ['lang' => 'ru'])->assertOk();
        $this->postJson("/api/v1/billing/orders/$order/approve", ['lang' => 'ru'])->assertStatus(422);

        $this->getJson("/api/v1/billing/user/$mediator->user_id")->assertOk()
            ->assertJson(['balance' => 3 + $package->signatures]);
    }

    public function test_balance_cannot_become_negative()
    {
        $mediator = $this->createMediator();
        $this->createUser(self::ADMIN, [2, 4]);

        $this->loginAs(self::ADMIN)->postJson('/api/v1/billing/add', [
            'user_id' => $mediator->user_id, 'type' => 'adjust', 'amount' => -4, 'comment' => 'Проверка', 'lang' => 'ru',
        ])->assertStatus(422)->assertJsonStructure(['amount']);
    }

    public function test_report_includes_the_signed_agreement()
    {
        $mediator = $this->createMediator();
        $this->createUser(self::ADMIN, [2, 4]);

        $uuid = $this->loginAs(self::USER)
            ->postJson('/api/v1/agreement/save', $this->form($mediator->user_id))->assertOk()->json('uuid');

        foreach ([self::USER, self::SECOND, self::MEDIATOR] as $person) {
            $this->sign($uuid, 'agreement', $person)->assertOk();
        }

        $report = $this->loginAs(self::ADMIN)->getJson('/api/v1/reports/mediators?month=2026-06')->assertOk();
        $this->assertStringContainsString('Медиаторов', json_encode($report->json(), JSON_UNESCAPED_UNICODE));
    }

    public function test_user_search()
    {
        $this->createMediator();
        $this->createUser(self::ADMIN, [2, 4]);

        $response = $this->loginAs(self::ADMIN)
            ->postJson('/api/v1/users/get', ['user' => 'Медиаторов', 'lang' => 'ru'])->assertOk();
        $this->assertStringContainsString(self::MEDIATOR['iin'], $response->getContent());
        $this->assertStringNotContainsString(self::ADMIN['iin'], $response->getContent());
    }
}
