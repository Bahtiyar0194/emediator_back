<?php

namespace Tests\Feature;

use Illuminate\Broadcasting\Broadcasters\Broadcaster;
use Illuminate\Support\Facades\Broadcast;
use Tests\DatabaseTestCase;

/**
 * Мгновенные уведомления через Reverb: сигнал в личный канал, подключение только к своему.
 */
class RealtimeNotificationTest extends DatabaseTestCase
{
    private function enableReverb(): void
    {
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
            'broadcasting.connections.reverb.app_id' => '1',
            'reverb.apps.apps.0.options' => ['host' => 'api.example.kz', 'port' => 443, 'scheme' => 'https'],
        ]);
    }

    // Каналы регистрируются у вещателя, выбранного при загрузке; в тестах он другой
    private function registerChannels(): void
    {
        require base_path('routes/channels.php');
    }

    private function create(): string
    {
        $mediator = $this->userId(self::MEDIATOR) ?: $this->createMediator()->user_id;

        return $this->loginAs(self::USER)
            ->postJson('/api/v1/agreement/save', $this->form($mediator))
            ->assertOk()->json('uuid');
    }

    public function test_without_reverb_the_bell_only_polls()
    {
        $this->create();

        $this->assertNull($this->loginAs(self::SECOND)->getJson('/api/v1/notifications')->assertOk()->json('realtime'));
        $this->postJson('/api/v1/notifications/socket_auth', ['socket_id' => '1.1', 'channel_name' => 'private-user.1'])->assertStatus(404);
    }

    public function test_new_notifications_signal_their_recipients()
    {
        $this->enableReverb();
        $sent = new \ArrayObject();

        Broadcast::extend('reverb', fn () => new class($sent) extends Broadcaster {
            public function __construct(private \ArrayObject $sent) {}
            public function auth($request) {}
            public function validAuthenticationResponse($request, $result) {}
            public function broadcast(array $channels, $event, array $payload = [])
            {
                $this->sent[] = [array_map('strval', $channels), $event, $payload];
            }
        });

        $this->create();

        // Сигнал без данных — тем, кому пришло уведомление, но не автору
        $this->assertCount(1, $sent);
        [$channels, $event, $payload] = $sent[0];
        $this->assertSame('notifications', $event);
        $this->assertSame([], $payload);
        $this->assertEqualsCanonicalizing([
            'private-user.' . $this->userId(self::SECOND),
            'private-user.' . $this->userId(self::MEDIATOR),
        ], $channels);
    }

    public function test_only_own_channel_can_be_joined()
    {
        $this->enableReverb();
        $this->registerChannels();
        $this->create();
        $own = $this->userId(self::SECOND);
        $other = $this->userId(self::MEDIATOR);

        $realtime = $this->loginAs(self::SECOND)->getJson('/api/v1/notifications')->assertOk()->json('realtime');
        $this->assertSame(['key' => 'test-key', 'host' => 'api.example.kz', 'port' => 443, 'tls' => true], $realtime);

        $auth = $this->postJson('/api/v1/notifications/socket_auth', ['socket_id' => '123.456', 'channel_name' => "private-user.$own"])
            ->assertOk()->json('auth');
        $this->assertSame('test-key:' . hash_hmac('sha256', "123.456:private-user.$own", 'test-secret'), $auth);

        $this->postJson('/api/v1/notifications/socket_auth', ['socket_id' => '123.456', 'channel_name' => "private-user.$other"])->assertStatus(403);
        $this->asGuest()->postJson('/api/v1/notifications/socket_auth', ['socket_id' => '123.456', 'channel_name' => "private-user.$own"])->assertStatus(401);
    }
}
