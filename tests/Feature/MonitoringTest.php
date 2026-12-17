<?php

namespace Tests\Feature;

use App\Services\ErrorAlerts;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

// База не используется, все внешние запросы поддельные
class MonitoringTest extends TestCase
{
    const IIN = '990101300123';
    const TOKEN = '123:SECRET';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config([
            'monitoring.telegram_token' => self::TOKEN,
            'monitoring.telegram_chat_id' => '42',
            'monitoring.ping_url' => 'https://hc-ping.com/uuid',
            'monitoring.site_url' => 'https://site.test',
            'monitoring.api_url' => 'https://api.test',
            'monitoring.min_free_gb' => 0,
        ]);

        // phpunit — консоль; проверяем поведение веб-запроса
        $flag = new \ReflectionProperty($this->app, 'isRunningInConsole');
        $flag->setAccessible(true);
        $flag->setValue($this->app, false);

        Route::get('/boom/{iin}', function () {
            throw new QueryException('mysql', 'select * from users where iin = ?', [self::IIN], new \PDOException('Column ' . self::IIN));
        });
    }

    private function messages(): array
    {
        return Http::recorded(function ($request) {
            return strpos($request->url(), 'api.telegram.org') !== false;
        })->map(function ($pair) {
            return $pair[0]['text'];
        })->values()->all();
    }

    public function test_server_error_is_reported_once_without_personal_data()
    {
        Http::fake();

        $this->get('/boom/' . self::IIN)->assertStatus(500);
        $this->get('/boom/' . self::IIN)->assertStatus(500);

        $messages = $this->messages();
        $this->assertCount(1, $messages);
        $this->assertStringNotContainsString(self::IIN, $messages[0]);
        $this->assertStringContainsString('QueryException, ', $messages[0]);
        $this->assertStringContainsString('GET /boom/{iin}', $messages[0]);
    }

    public function test_failed_scheduled_task_is_named_without_arguments()
    {
        Http::fake();
        $alerts = $this->app->make(ErrorAlerts::class);

        foreach (["'/usr/bin/php8.2' 'artisan' notifications:mediator-reminders --user=secret", '"C:\\php\\php.exe" "artisan" sanctum:prune-expired'] as $command) {
            $alerts->exception(new \Exception("Scheduled command [$command] failed with exit code [1]."));
        }

        $alerts->flush();
        $messages = $this->messages();
        $this->assertCount(2, $messages);
        $this->assertStringContainsString("Задача: notifications:mediator-reminders\n", $messages[0]);
        $this->assertStringNotContainsString('secret', $messages[0]);
        $this->assertStringContainsString('Задача: sanctum:prune-expired', $messages[1]);
    }

    public function test_message_is_sent_after_the_response()
    {
        Http::fake();
        $alerts = $this->app->make(ErrorAlerts::class);

        $alerts->failure('Проверка');
        $this->assertCount(0, $this->messages());

        $alerts->flush();
        $this->assertCount(1, $this->messages());

        // Ошибка в задаче после ответа уходит сразу: второго flush не будет
        $alerts->failure('После ответа');
        $this->assertCount(2, $this->messages());
    }

    public function test_hourly_limit()
    {
        Http::fake();
        $alerts = $this->app->make(ErrorAlerts::class);

        for ($i = 0; $i < 30; $i++) {
            $alerts->failure('Сбой', ["номер $i"]);
        }
        $alerts->flush();

        $messages = $this->messages();
        $this->assertCount(ErrorAlerts::MAX_PER_HOUR, $messages);
        $this->assertStringContainsString('до конца часа', end($messages));
    }

    public function test_user_mistakes_are_not_reported()
    {
        Http::fake();
        Route::get('/denied', function () {
            abort(403);
        });
        Route::get('/invalid', function () {
            request()->validate(['name' => 'required']);
        });

        $this->getJson('/no-such-page')->assertStatus(404);
        $this->getJson('/denied')->assertStatus(403);
        $this->getJson('/invalid')->assertStatus(422);
        $this->getJson('/api/v1/auth/me')->assertStatus(401);

        $this->assertCount(0, $this->messages());
    }

    public function test_nothing_is_sent_without_settings()
    {
        config(['monitoring.telegram_token' => null]);
        Http::fake();

        $this->get('/boom/1')->assertStatus(500);

        Http::assertNothingSent();
    }

    public function test_telegram_failure_is_harmless_and_does_not_leak_the_token()
    {
        Http::fake(function ($request) {
            throw new ConnectionException('cURL error 28 for ' . $request->url());
        });
        $log = Log::spy();

        $this->get('/boom/1')->assertStatus(500);

        $log->shouldHaveReceived('warning')->once()->withArgs(function ($message, $context) {
            return strpos($message . json_encode($context), self::TOKEN) === false;
        });
    }

    public function test_sigex_outage_is_reported_but_unsigned_qr_is_not()
    {
        Http::fake(function ($request) {
            if (strpos($request->url(), 'api.telegram.org') !== false) {
                return Http::response(['ok' => true]);
            }

            throw new ConnectionException('timeout');
        });

        $method = new \ReflectionMethod(\App\Http\Controllers\AuthController::class, 'sigexUnavailable');
        $method->setAccessible(true);

        foreach (['send_qr', 'sign_qr'] as $waiting) {
            $method->invoke($this->app->make(\App\Http\Controllers\AuthController::class), $waiting, new ConnectionException('timeout'));
        }

        $this->app->make(ErrorAlerts::class)->flush();
        $this->assertCount(0, $this->messages());

        $this->postJson('/api/v1/auth/get_token')->assertStatus(502);

        $messages = $this->messages();
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('SIGEX не работает', $messages[0]);
        $this->assertStringContainsString('get_token, нет соединения', $messages[0]);
    }

    public function test_site_check_pings_only_when_everything_works()
    {
        Http::fake([
            'site.test*' => Http::response('<div id="__nuxt"></div>'),
            'api.test/api/v1/health' => Http::response(['status' => 'ok']),
            'hc-ping.com/*' => Http::response('OK'),
        ]);

        $this->artisan('monitor:site')->assertExitCode(0);

        Http::assertSent(function ($request) {
            return $request->url() === 'https://hc-ping.com/uuid';
        });
    }

    public function test_site_check_tells_why_there_is_no_answer()
    {
        Http::fake([
            'site.test*' => function () {
                throw new ConnectionException('cURL error 28: Resolving timed out after 15000 milliseconds (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://site.test');
            },
            'api.test/*' => Http::response('{"status":"ok"}'),
            'hc-ping.com/*' => Http::response('OK'),
        ]);

        $this->artisan('monitor:site')
            ->expectsOutput('Сайт: нет ответа (https://site.test) — cURL error 28: Resolving timed out after 15000 milliseconds')
            ->assertExitCode(0);
    }

    public function test_site_check_reports_the_reason_instead_of_a_ping()
    {
        config(['monitoring.min_free_gb' => 1000000]);
        Http::fake([
            'site.test*' => Http::response('', 502),
            'api.test/*' => Http::response('<h1>Welcome to nginx</h1>'),
            'hc-ping.com/*' => Http::response('OK'),
        ]);

        // Код 0: иначе планировщик сообщал бы в Telegram о каждом случайном сбое
        $this->artisan('monitor:site')->assertExitCode(0);

        Http::assertNotSent(function ($request) {
            return $request->url() === 'https://hc-ping.com/uuid';
        });
        Http::assertSent(function ($request) {
            return $request->url() === 'https://hc-ping.com/uuid/log'
                && strpos($request->body(), 'Сайт: код 502') !== false
                && strpos($request->body(), 'API: неожиданный ответ') !== false
                && strpos($request->body(), 'Диск: свободно') !== false;
        });
    }
}
