<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Crypt;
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

    public function test_reports_orders_and_applications_are_only_for_the_super_admin()
    {
        $mediator = $this->createMediator();
        $closed = [
            ['get', 'reports/mediators'], ['get', 'billing/orders'], ['get', 'billing/orders/pending-count'],
            ['post', 'billing/orders/1/approve'], ['post', 'billing/orders/1/cancel'],
            ['get', 'billing/packages'], ['post', 'billing/packages'], ['post', 'billing/packages/1'], ['post', 'billing/packages/1/delete'],
            ['get', 'mediator_applications'], ['get', 'mediator_applications/pending-count'],
            ['get', 'mediator_applications/1/certificate'], ['post', 'mediator_applications/1/approve'], ['post', 'mediator_applications/1/decline'],
            ['get', "billing/user/$mediator->user_id"], ['post', 'billing/add'],
            ['post', 'users/update'],
        ];

        // Обычный администратор: страницы, подписи и правка пользователей закрыты, просмотр остался
        $this->createUser(self::ADMIN, [2, 4]);
        $this->loginAs(self::ADMIN);

        foreach ($closed as [$method, $path]) {
            $this->json($method, "/api/v1/$path")->assertStatus(403);
        }

        $this->postJson('/api/v1/users/get', ['lang' => 'ru'])->assertOk();
        $this->postJson("/api/v1/users/get/$mediator->user_id", ['lang' => 'ru'])->assertOk();

        DB::table('users_roles')->insert(['user_id' => $this->userId(self::ADMIN), 'role_type_id' => 1]);

        foreach (['reports/mediators', 'billing/orders', 'billing/packages', 'mediator_applications', "billing/user/$mediator->user_id"] as $path) {
            $this->getJson("/api/v1/$path")->assertOk();
        }
    }

    public function test_package_order_is_approved_once()
    {
        $mediator = $this->createMediator();
        $this->createUser(self::ADMIN, [1, 4]);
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
        $this->createUser(self::ADMIN, [1, 4]);

        $this->loginAs(self::ADMIN)->postJson('/api/v1/billing/add', [
            'user_id' => $mediator->user_id, 'type' => 'adjust', 'amount' => -4, 'comment' => 'Проверка', 'lang' => 'ru',
        ])->assertStatus(422)->assertJsonStructure(['amount']);
    }

    public function test_report_includes_the_signed_agreement()
    {
        $mediator = $this->createMediator();
        $this->createUser(self::ADMIN, [1, 4]);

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

    public function test_user_search_and_sort_by_email_and_phone()
    {
        $people = [
            [self::USER, 'Beta@example.test', '+7 (747) 123-4567'],
            [self::SECOND, 'alpha@example.test', '87011112233'],
            [self::STRANGER, null, null],
            [self::ADMIN, 'gamma@other.test', '+7 (701) 999-0000'],
        ];

        foreach ($people as [$person, $email, $phone]) {
            $this->createUser($person, $person === self::ADMIN ? [2, 4] : [4]);
            DB::table('users')->where('iin', $person['iin'])
                ->update(['data' => Crypt::encryptString(json_encode(['email' => $email, 'phone' => $phone]))]);
        }

        $this->loginAs(self::ADMIN);
        $get = fn (array $query, string $page = '') => $this->postJson("/api/v1/users/get$page", $query + ['lang' => 'ru'])->assertOk();
        $iins = fn ($response) => collect($response->json('data'))->pluck('iin')->all();

        $this->assertSame([self::USER['iin']], $iins($get(['email' => 'BETA@'])));
        $this->assertCount(2, $iins($get(['email' => 'example.test'])));
        $this->assertSame([self::USER['iin']], $iins($get(['phone' => '+7 (747) 123-456'])));
        $this->assertSame([self::SECOND['iin']], $iins($get(['phone' => '+7 (701) 111'])));
        $this->assertSame([], $iins($get(['phone' => '+7 (705)'])));
        $this->assertCount(4, $iins($get(['phone' => '+7 ('])));
        $this->assertSame([self::ADMIN['iin']], $iins($get(['phone' => '+7 (701)', 'roles' => [2]])));

        // Без почты — в конце при любом направлении
        $order = [self::SECOND['iin'], self::USER['iin'], self::ADMIN['iin']];
        $this->assertSame([...$order, self::STRANGER['iin']], $iins($get(['sort_key' => 'users.email'])));
        $this->assertSame([...array_reverse($order), self::STRANGER['iin']], $iins($get(['sort_key' => 'users.email', 'sort_direction' => 'desc'])));
        $this->assertSame([self::SECOND['iin'], self::ADMIN['iin'], self::USER['iin'], self::STRANGER['iin']], $iins($get(['sort_key' => 'users.phone'])));

        $second = $get(['sort_key' => 'users.email', 'per_page' => 3], '?page=2')->assertJson(['total' => 4, 'last_page' => 2, 'current_page' => 2]);
        $this->assertSame([self::STRANGER['iin']], $iins($second));
        $this->assertStringContainsString('/api/v1/users/get?page=1', $second->json('prev_page_url'));
    }

    public function test_user_filter_by_role()
    {
        $this->createMediator(); // роли 3 и 4
        $this->createUser(self::USER);
        $this->createUser(self::ADMIN, [2, 4]);
        $this->loginAs(self::ADMIN);

        $found = fn (array $roles) => collect($this->postJson('/api/v1/users/get', ['roles' => $roles, 'lang' => 'ru'])
            ->assertOk()->json('data'))->pluck('iin')->sort()->values()->all();

        $this->assertSame([self::MEDIATOR['iin']], $found([3]));
        $this->assertSame([self::MEDIATOR['iin'], self::ADMIN['iin']], $found([2, 3]));
        $this->assertCount(3, $found([3, 4])); // медиатор с обеими ролями — один раз
    }
}
