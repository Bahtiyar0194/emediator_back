<?php

namespace Tests\Feature;

use App\Services\TelegramBot;
use App\Services\TelegramNotifier;
use App\Services\UserNotifier;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\DatabaseTestCase;
use Tests\Support\FakeTelegramBot;

/**
 * Уведомления в Telegram: подключение через бота и копии уведомлений колокольчика.
 */
class TelegramTest extends DatabaseTestCase
{
    const SECRET = 'test-webhook-secret-123';

    private FakeTelegramBot $bot;

    protected function setUp(): void
    {
        parent::setUp();

        config(['telegram.webhook_secret' => self::SECRET]);
        $this->bot = new FakeTelegramBot();
        $this->app->instance(TelegramBot::class, $this->bot);
        $this->app->forgetInstance(TelegramNotifier::class);
    }

    private function webhook(array $update, ?string $secret = self::SECRET)
    {
        return $this->postJson('/api/v1/telegram/webhook', $update, $secret ? ['X-Telegram-Bot-Api-Secret-Token' => $secret] : []);
    }

    private function message(int $chatId, string $text): array
    {
        return ['update_id' => 1, 'message' => [
            'message_id' => 1, 'text' => $text,
            'chat' => ['id' => $chatId, 'type' => 'private'],
            'from' => ['id' => $chatId, 'language_code' => 'ru'],
        ]];
    }

    private function connect(array $person, int $chatId, string $lang = 'ru'): void
    {
        DB::table('telegram_links')->insert([
            'user_id' => $this->userId($person), 'chat_id' => $chatId, 'lang' => $lang,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function to(int $chatId): array
    {
        return array_values(array_filter($this->bot->messages(), fn ($m) => $m[0] === $chatId));
    }

    public function test_connecting_through_the_bot()
    {
        $this->createUser(self::USER);
        $this->loginAs(self::USER);

        $this->getJson('/api/v1/cabinet/telegram?lang=ru')->assertOk()
            ->assertJson(['telegram' => ['linked' => false, 'muted' => [], 'groups' => ['documents']]]);

        $url = $this->postJson('/api/v1/cabinet/telegram/link', ['lang' => 'kk'])->assertOk()->json('url');
        $this->assertMatchesRegularExpression('~^https://t\.me/emediator_test_bot\?start=[A-Za-z0-9]{32}$~', $url);
        $code = substr($url, strpos($url, '=') + 1);

        // Без секрета или с чужим — не наш Telegram. Вебхук — без входа (asGuest очистил бы кеш с кодом)
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->webhook($this->message(555, "/start $code"), null)->assertStatus(403);
        $this->webhook($this->message(555, "/start $code"), 'wrong-secret-0000000')->assertStatus(403);
        $this->assertSame(0, DB::table('telegram_links')->count());

        // Ответ — на языке сайта, с которого подключали
        $this->webhook($this->message(555, "/start $code"))->assertOk()
            ->assertJson(['method' => 'sendMessage', 'chat_id' => 555, 'text' => __('telegram.bot.linked', [], 'kk')]);
        $this->assertSame('kk', DB::table('telegram_links')->where('chat_id', 555)->value('lang'));

        // Код одноразовый
        $this->webhook($this->message(777, "/start $code"))->assertJson(['text' => __('telegram.bot.link_expired', [], 'ru')]);
        $this->assertSame(1, DB::table('telegram_links')->count());

        $this->assertStringStartsWith(__('telegram.menu_text.help', [], 'kk'), $this->webhook($this->message(555, 'привет'))->json('text'));
        $this->webhook($this->message(555, '/stop'))->assertJson(['text' => __('telegram.bot.stopped', [], 'kk')]);
        $this->assertSame(0, DB::table('telegram_links')->count());
        $this->webhook($this->message(555, 'привет'))->assertJson(['text' => __('telegram.bot.help', [], 'ru')]);
    }

    // Один чат — один аккаунт: подключили второй аккаунт — первый отключён, бот говорит об этом
    public function test_one_chat_serves_one_account()
    {
        $this->createUser(self::USER);
        $this->createUser(self::SECOND);

        $code = function (array $person) {
            $url = $this->loginAs($person)->postJson('/api/v1/cabinet/telegram/link', ['lang' => 'ru'])->assertOk()->json('url');
            $this->app['auth']->forgetGuards();
            $this->flushHeaders();

            return substr($url, strpos($url, '=') + 1);
        };

        $this->webhook($this->message(555, '/start ' . $code(self::USER)))->assertJson(['text' => __('telegram.bot.linked', [], 'ru')]);

        // Тот же аккаунт подключили заново — ничего не отключалось
        $this->webhook($this->message(555, '/start ' . $code(self::USER)))->assertJson(['text' => __('telegram.bot.linked', [], 'ru')]);

        $this->webhook($this->message(555, '/start ' . $code(self::SECOND)))->assertJson(['text' => __('telegram.bot.linked_moved', [], 'ru')]);
        $this->assertSame([$this->userId(self::SECOND)], DB::table('telegram_links')->where('chat_id', 555)->pluck('user_id')->map('intval')->all());

        $this->loginAs(self::USER)->getJson('/api/v1/cabinet/telegram?lang=ru')->assertJson(['telegram' => ['linked' => false]]);
        $this->loginAs(self::SECOND)->getJson('/api/v1/cabinet/telegram?lang=ru')->assertJson(['telegram' => ['linked' => true]]);
    }

    public function test_profile_shows_the_connected_account()
    {
        $this->createUser(self::USER);
        $account = fn () => $this->loginAs(self::USER)->getJson('/api/v1/cabinet/telegram?lang=ru')->assertOk()->json('telegram.account');

        $url = $this->loginAs(self::USER)->postJson('/api/v1/cabinet/telegram/link', ['lang' => 'ru'])->json('url');
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        $start = $this->message(555, '/start ' . substr($url, strpos($url, '=') + 1));
        $start['message']['from'] += ['first_name' => 'Айдар', 'last_name' => 'Тестов', 'username' => 'aidar_t'];
        $this->webhook($start)->assertOk();
        $this->assertSame(['name' => 'Айдар Тестов', 'username' => 'aidar_t'], $account());

        // Сменил @username в Telegram — в профиле новое, как только он напишет боту или нажмёт кнопку
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $hello = $this->message(555, '/help');
        $hello['message']['from'] += ['first_name' => 'Айдар', 'username' => 'aidar_new'];
        $this->webhook($hello)->assertOk();
        $this->assertSame(['name' => 'Айдар', 'username' => 'aidar_new'], $account());

        // Подключён до появления этих полей — имя один раз спрашиваем у Telegram
        DB::table('telegram_links')->update(['tg_name' => null, 'tg_username' => null]);
        $this->bot->chat = ['id' => 555, 'type' => 'private', 'first_name' => 'Айдар', 'last_name' => 'Т.'];
        $this->assertSame(['name' => 'Айдар Т.', 'username' => null], $account());

        // Telegram не ответил — не спрашиваем на каждом открытии профиля
        DB::table('telegram_links')->update(['tg_name' => null, 'tg_username' => null]);
        Cache::flush();
        $this->bot->chat = null;
        $this->loginAs(self::USER);
        $this->assertNull($this->getJson('/api/v1/cabinet/telegram?lang=ru')->json('telegram.account'));
        $this->assertNull($this->getJson('/api/v1/cabinet/telegram?lang=ru')->json('telegram.account'));
        $this->assertCount(2, array_filter($this->bot->calls, fn ($c) => $c[0] === 'getChat'));
    }

    public function test_document_notices_name_parties_by_surname_and_initials()
    {
        $mediator = $this->createMediator();
        $this->createUser(self::USER);
        $this->createUser(self::SECOND);
        $this->connect(self::SECOND, 2002);
        $this->connect(self::MEDIATOR, 3003, 'kk');

        $uuid = $this->loginAs(self::USER)
            ->postJson('/api/v1/agreement/save', $this->form($mediator->user_id))->assertOk()->json('uuid');

        [$message] = $this->to(2002);
        $this->assertStringContainsString(__('telegram.types.created.title', [], 'ru'), $message[1]);
        $this->assertStringContainsString('Тестов А. С., Примерова А. М.', $message[1]);
        $this->assertSame("https://emediator.test/dashboard?open=$uuid", $message[2]);

        // Ни полных имён, ни ИИН, ни медиатора среди сторон
        foreach (['АЙДАР', 'Айдар', 'АЛИЯ', 'Алия', self::USER['iin'], 'Медиаторов'] as $secret) {
            $this->assertStringNotContainsString($secret, $message[1]);
        }

        $this->assertStringContainsString('Тараптар: Тестов А. С., Примерова А. М.', $this->to(3003)[0][1]);

        // Медиатору — его очередь, когда подписали все стороны
        $this->sign($uuid, 'contract', self::USER)->assertOk();
        $this->sign($uuid, 'contract', self::SECOND)->assertOk();
        $last = $this->to(3003)[count($this->to(3003)) - 1];
        $this->assertStringContainsString(__('telegram.types.your_turn.title', [], 'kk'), $last[1]);
        $this->assertStringContainsString(__('telegram.document.contract', [], 'kk'), $last[1]);

        // Автор не подключал Telegram — ему ничего
        $this->assertCount(0, array_filter($this->bot->messages(), fn ($m) => !in_array($m[0], [2002, 3003], true)));
    }

    public function test_muted_groups_and_blocked_bot()
    {
        $mediator = $this->createMediator();
        $this->createUser(self::USER);
        $this->createUser(self::SECOND);
        $this->connect(self::SECOND, 2002);

        $this->loginAs(self::SECOND)->postJson('/api/v1/cabinet/telegram/settings', ['muted' => ['documents', 'unknown']])
            ->assertOk()->assertJson(['telegram' => ['linked' => true, 'muted' => ['documents']]]);

        $this->loginAs(self::USER)->postJson('/api/v1/agreement/save', $this->form($mediator->user_id))->assertOk();
        $this->assertSame([], $this->to(2002));
        $this->assertSame(1, DB::table('user_notifications')->where('user_id', $this->userId(self::SECOND))->count());

        // Человек заблокировал бота: Telegram отвечает 403 — связь удаляется
        $this->loginAs(self::SECOND)->postJson('/api/v1/cabinet/telegram/settings', ['muted' => []])->assertOk();
        $this->bot->status = 403;
        $this->loginAs(self::USER)->postJson('/api/v1/agreement/save', $this->form($mediator->user_id))->assertOk();
        $this->assertCount(1, $this->to(2002));
        $this->assertSame(0, DB::table('telegram_links')->count());
    }

    public function test_unlink_from_the_profile_says_goodbye()
    {
        $this->createUser(self::USER);
        $this->connect(self::USER, 1001);

        $this->loginAs(self::USER)->postJson('/api/v1/cabinet/telegram/unlink', ['lang' => 'ru'])
            ->assertOk()->assertJson(['telegram' => ['linked' => false]]);

        $this->assertSame([[1001, __('telegram.bot.unlinked', [], 'ru'), null]], $this->bot->messages());
    }

    public function test_application_and_order_notices()
    {
        $mediator = $this->createMediator();
        $admin = $this->createUser(self::ADMIN, [1, 4]);
        $this->connect(self::MEDIATOR, 3003);
        $this->connect(self::ADMIN, 5005);

        // Решение по заявке — заявителю, в колокольчик и в Telegram
        $id = DB::table('mediator_applications')->insertGetId([
            'user_id' => $mediator->user_id, 'status' => 'pending', 'data' => encrypt('{}'),
            'submitted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->loginAs(self::ADMIN)->postJson("/api/v1/mediator_applications/$id/decline", ['status' => 'returned', 'comment' => 'Нужен скан', 'lang' => 'ru'])->assertOk();

        $this->assertSame('application_returned', DB::table('user_notifications')->where('user_id', $mediator->user_id)->value('type'));
        [$returned] = $this->to(3003);
        $this->assertStringContainsString(__('telegram.types.application_returned.title', [], 'ru'), $returned[1]);
        $this->assertStringNotContainsString('Нужен скан', $returned[1]);
        $this->assertSame('https://emediator.test/dashboard/profile', $returned[2]);

        // Новая заявка — команде, без имени заявителя
        app(UserNotifier::class)->applicationNew($mediator->user_id);
        $this->assertSame(['application_new'], DB::table('user_notifications')->where('user_id', $admin->user_id)->pluck('type')->all());
        $this->assertStringNotContainsString('Медиаторов', $this->to(5005)[0][1]);
        $this->assertSame('https://emediator.test/dashboard/applications', $this->to(5005)[0][2]);

        // Заказ: администраторам — «ждёт оплаты», медиатору — «оплата подтверждена» или «отменён»
        $package = DB::table('signature_packages')->orderBy('id')->first();
        $this->loginAs(self::MEDIATOR)->postJson('/api/v1/billing/order', ['package_id' => $package->id, 'lang' => 'ru'])->assertOk();
        $order = DB::table('signature_orders')->orderByDesc('id')->value('id');
        $this->assertStringContainsString(__('telegram.types.order_new.title', [], 'ru'), $this->to(5005)[1][1]);

        $this->loginAs(self::ADMIN)->postJson("/api/v1/billing/orders/$order/approve", ['lang' => 'ru'])->assertOk();
        $paid = $this->to(3003)[1];
        $this->assertStringContainsString(__('telegram.types.order_paid.title', [], 'ru'), $paid[1]);
        $this->assertSame('https://emediator.test/dashboard?signatures=open', $paid[2]);

        // Свой заказ медиатор отменил сам — ему не пишем
        $this->loginAs(self::MEDIATOR)->postJson('/api/v1/billing/order', ['package_id' => $package->id, 'lang' => 'ru'])->assertOk();
        $own = DB::table('signature_orders')->orderByDesc('id')->value('id');
        $this->postJson("/api/v1/billing/order/$own/cancel", ['lang' => 'ru'])->assertOk();
        $this->assertCount(2, $this->to(3003));

        $this->postJson('/api/v1/billing/order', ['package_id' => $package->id, 'lang' => 'ru'])->assertOk();
        $other = DB::table('signature_orders')->orderByDesc('id')->value('id');
        $this->loginAs(self::ADMIN)->postJson("/api/v1/billing/orders/$other/cancel", ['lang' => 'ru'])->assertOk();
        $this->assertStringContainsString(__('telegram.types.order_cancelled.title', [], 'ru'), $this->to(3003)[2][1]);
    }

    private function press(int $chatId, string $data): \Illuminate\Testing\TestResponse
    {
        return $this->webhook(['update_id' => 2, 'callback_query' => [
            'id' => 'q1', 'data' => $data, 'from' => ['id' => $chatId],
            'message' => ['message_id' => 77, 'chat' => ['id' => $chatId, 'type' => 'private']],
        ]]);
    }

    public function test_menu_commands()
    {
        $mediator = $this->createMediator();
        $this->createUser(self::USER);
        $this->createUser(self::SECOND);
        $this->connect(self::SECOND, 2002);
        $this->connect(self::MEDIATOR, 3003);

        $uuid = $this->loginAs(self::USER)
            ->postJson('/api/v1/agreement/save', $this->form($mediator->user_id))->assertOk()->json('uuid');
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        // Стороне — и соглашение, и договор; медиатору пока ничего: он подписывает последним
        $sign = $this->webhook($this->message(2002, '/sign'))->assertOk();
        $this->assertStringContainsString(__('telegram.menu_text.sign_title', ['count' => 2], 'ru'), $sign->json('text'));
        $this->assertStringContainsString('Стороны: Тестов А. С., Примерова А. М.', $sign->json('text'));
        $this->assertSame("https://emediator.test/dashboard?open=$uuid", $sign->json('reply_markup.inline_keyboard.0.0.url'));
        $this->assertSame(__('telegram.menu_text.sign_none', [], 'ru'), $this->webhook($this->message(3003, '/sign'))->json('text'));

        $this->sign($uuid, 'contract', self::USER)->assertOk();
        $this->sign($uuid, 'contract', self::SECOND)->assertOk();
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->assertStringContainsString(__('telegram.menu_text.sign_title', ['count' => 1], 'ru'), $this->webhook($this->message(2002, '/sign'))->json('text'));
        $this->assertStringContainsString(__('telegram.document.contract', [], 'ru'), $this->webhook($this->message(3003, '/sign'))->json('text'));

        // Пакет подписей — медиатору; стороне подписание бесплатно
        $this->assertStringStartsWith(__('telegram.menu_text.balance', ['balance' => 3, 'open' => 1], 'ru'), $this->webhook($this->message(3003, '/balance'))->json('text'));
        $this->assertSame(__('telegram.menu_text.balance_free', [], 'ru'), $this->webhook($this->message(2002, '/balance'))->json('text'));

        $this->assertSame('https://emediator.test/dashboard', $this->webhook($this->message(2002, '/cabinet@emediator_bot'))->json('reply_markup.inline_keyboard.0.0.url'));

        // Не подключённому чату команды не отвечают ничем, кроме подсказки
        $this->assertSame(__('telegram.bot.help', [], 'ru'), $this->webhook($this->message(9009, '/sign'))->json('text'));
    }

    public function test_settings_and_language_buttons()
    {
        $this->createMediator();
        $this->connect(self::MEDIATOR, 3003);

        $settings = $this->webhook($this->message(3003, '/settings'))->assertOk();
        $this->assertSame(['g:documents', 'g:mediator', 'g:payments'], array_column(array_merge(...$settings->json('reply_markup.inline_keyboard')), 'callback_data'));
        $this->assertSame('✅ ' . __('telegram.groups.documents', [], 'ru'), $settings->json('reply_markup.inline_keyboard.0.0.text'));

        $this->press(3003, 'g:documents')->assertOk()
            ->assertJson(['method' => 'editMessageReplyMarkup', 'chat_id' => 3003, 'message_id' => 77])
            ->assertJsonPath('reply_markup.inline_keyboard.0.0.text', '⬜ ' . __('telegram.groups.documents', [], 'ru'));
        $this->assertSame('["documents"]', DB::table('telegram_links')->value('muted'));
        $this->assertSame(['answerCallbackQuery', ['callback_query_id' => 'q1']], $this->bot->calls[0]);

        // Группа администраторов медиатору не положена; чужой чат — без последствий
        $this->press(3003, 'g:team')->assertOk()->assertExactJson(['ok' => true]);
        $this->press(4004, 'g:documents')->assertOk()->assertExactJson(['ok' => true]);
        $this->press(3003, 'g:documents');
        $this->assertNull(DB::table('telegram_links')->value('muted'));

        $this->press(3003, 'l:kk')->assertJson(['method' => 'editMessageText', 'text' => __('telegram.menu_text.lang_done', [], 'kk')]);
        $this->assertSame('kk', DB::table('telegram_links')->value('lang'));
    }

    public function test_webhook_command_registers_address_and_menu()
    {
        config(['telegram.token' => 'x', 'telegram.username' => 'emediator_test_bot', 'monitoring.api_url' => 'https://api.emediator.test/']);

        $this->artisan('telegram:webhook')->assertExitCode(0);

        [$method, $params] = $this->bot->calls[0];
        $this->assertSame('setWebhook', $method);
        $this->assertSame('https://api.emediator.test/api/v1/telegram/webhook', $params['url']);
        $this->assertSame(['message', 'callback_query', 'my_chat_member'], $params['allowed_updates']);

        $menus = array_values(array_filter($this->bot->calls, fn ($call) => $call[0] === 'setMyCommands'));
        $this->assertSame(['cabinet', 'sign', 'balance', 'settings', 'lang', 'help', 'stop'], array_column($menus[0][1]['commands'], 'command'));
        $this->assertSame('Открыть кабинет', $menus[0][1]['commands'][0]['description']);
        $this->assertSame('kk', $menus[1][1]['language_code']);
    }

    public function test_short_name()
    {
        $this->assertSame('Тестов А. С.', TelegramNotifier::shortName('ТЕСТОВ', 'АЙДАР', 'СЕРИКОВИЧ'));
        $this->assertSame('Петрова-Водкина Ә.', TelegramNotifier::shortName(' петрова-водкина ', 'әсел', null));
        $this->assertSame('Smith J.', TelegramNotifier::shortName('SMITH', 'JOHN', ''));
    }
}
