<?php

namespace Tests\Feature;

use App\Services\UserNotifier;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\DatabaseTestCase;

/**
 * Копии уведомлений на почту: договор присоединения и начисление подписей, переключатель в профиле.
 * Почта в тестах — транспорт array: письмо по-настоящему собирается, но никуда не уходит.
 */
class EmailNotificationsTest extends DatabaseTestCase
{
    private array $messages = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['mail.notifications' => true]);
        Event::listen(MessageSent::class, fn (MessageSent $event) => $this->messages[] = $event->message);
    }

    private function sent(): array
    {
        return $this->messages;
    }

    public function test_signatures_paid_and_contract_letters()
    {
        $mediator = $this->createMediator();
        $this->createUser(self::ADMIN, [1, 4]);

        $package = DB::table('signature_packages')->orderBy('id')->first();
        $this->loginAs(self::MEDIATOR)->postJson('/api/v1/billing/order', ['package_id' => $package->id, 'lang' => 'ru'])->assertOk();
        $order = DB::table('signature_orders')->orderByDesc('id')->value('id');
        $this->assertCount(0, $this->sent()); // заказ создан — медиатору не пишем

        $this->loginAs(self::ADMIN)->postJson("/api/v1/billing/orders/$order/approve", ['lang' => 'ru'])->assertOk();
        [$paid] = $this->sent();
        $this->assertSame('mediator@example.test', $paid->getTo()[0]->getAddress());
        $this->assertSame(__('telegram.types.order_paid.title', [], 'ru'), $paid->getSubject());
        $this->assertStringContainsString('https://emediator.test/dashboard?signatures=open', $paid->getHtmlBody());
        $this->assertStringContainsString('cid:', $paid->getHtmlBody()); // логотип вложен

        app(UserNotifier::class)->joiningContract($mediator->user_id, 'contract_overdue');
        $this->assertSame(__('telegram.types.contract_overdue.title', [], 'ru'), $this->sent()[1]->getSubject());

        // Другие типы на почту не идут
        app(UserNotifier::class)->catalogInvite($mediator->user_id);
        $this->assertCount(2, $this->sent());
    }

    public function test_profile_switch_and_server_setting()
    {
        $mediator = $this->createMediator();
        $this->createUser(self::USER, [4], 'user@example.test');

        $this->loginAs(self::MEDIATOR)->getJson('/api/v1/cabinet/profile')->assertJson(['email_notifications' => [
            'enabled' => true, 'email' => 'mediator@example.test', 'types' => ['turn', 'contract', 'signatures'],
        ]]);
        $this->loginAs(self::USER)->getJson('/api/v1/cabinet/profile')->assertJson(['email_notifications' => ['types' => ['signatures']]]);

        // Выключил в профиле — писем нет
        $this->loginAs(self::MEDIATOR)->postJson('/api/v1/cabinet/email_notifications', ['enabled' => false])->assertOk()
            ->assertJson(['email_notifications' => ['enabled' => false]]);
        app(UserNotifier::class)->joiningContract($mediator->user_id, 'contract_overdue');
        $this->assertCount(0, $this->sent());

        // Почта выключена на сервере — ни писем, ни переключателя
        DB::table('users')->update(['email_notifications' => true]);
        config(['mail.notifications' => false]);
        app(UserNotifier::class)->joiningContract($mediator->user_id, 'contract_overdue');
        $this->assertCount(0, $this->sent());
        $this->loginAs(self::MEDIATOR)->getJson('/api/v1/cabinet/profile')->assertJson(['email_notifications' => null]);
        $this->postJson('/api/v1/cabinet/email_notifications', ['enabled' => false])->assertStatus(422);
    }

    // Письмо медиатору о его очереди собирается из того же шаблона
    public function test_mediator_turn_letter_renders()
    {
        \Illuminate\Support\Facades\Mail::to('mediator@example.test')->send(new \App\Mail\MediatorSignTurn([
            'locale' => 'kk', 'reminder' => true, 'name' => 'Айдар', 'title' => 'Келісім',
            'created_at' => '02.01.2027', 'url' => 'https://emediator.test/dashboard?open=x', 'no_signatures' => true,
        ]));

        [$letter] = $this->sent();
        $this->assertSame(__('notifications.mediator_turn.subject_reminder', ['title' => 'Келісім'], 'kk'), $letter->getSubject());
        $this->assertStringContainsString(e(__('notifications.mediator_turn.no_signatures', [], 'kk')), $letter->getHtmlBody());
        $this->assertStringContainsString(e(__('notifications.mail.footer_settings', [], 'kk')), $letter->getHtmlBody());
    }
}
