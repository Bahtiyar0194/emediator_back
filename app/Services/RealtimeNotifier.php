<?php

namespace App\Services;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Мгновенные уведомления через свой сервер Reverb (WebSocket).
 *
 * В канал пользователя уходит только сигнал «есть новое» без данных: колокольчик,
 * получив его, сам запрашивает список (как при опросе). Сигнал шлётся после ответа
 * пользователю. Reverb не настроен или недоступен — ничего не ломается: колокольчик
 * продолжает опрашивать сервер, ошибка пишется в лог.
 */
class RealtimeNotifier
{
    const EVENT = 'notifications';

    private $pending = [];
    private $responseSent = false;

    public static function channel(int $userId): string
    {
        return 'user.' . $userId;
    }

    public function enabled(): bool
    {
        return config('broadcasting.default') === 'reverb' && config('broadcasting.connections.reverb.key');
    }

    // Куда подключаться браузеру; null — только опрос
    public function client(): ?array
    {
        if (!$this->enabled()) {
            return null;
        }

        $options = config('reverb.apps.apps.0.options');

        return [
            'key' => config('broadcasting.connections.reverb.key'),
            'host' => $options['host'] ?? null,
            'port' => (int) ($options['port'] ?? 443),
            'tls' => ($options['scheme'] ?? 'https') === 'https',
        ];
    }

    public function notify(array $userIds): void
    {
        if (!$this->enabled()) {
            return;
        }

        array_push($this->pending, ...array_map('intval', $userIds));

        if ($this->responseSent || app()->runningInConsole()) {
            $this->flush();
        }
    }

    public function flush(): void
    {
        $this->responseSent = true;
        $userIds = array_values(array_unique(array_filter($this->pending)));
        $this->pending = [];

        // Reverb принимает до 100 каналов за раз
        foreach (array_chunk($userIds, 100) as $chunk) {
            try {
                Broadcast::connection('reverb')->broadcast(
                    array_map(fn ($id) => new PrivateChannel(self::channel($id)), $chunk),
                    self::EVENT,
                    []
                );
            } catch (Throwable $e) {
                Log::warning('Realtime notification failed: ' . class_basename($e));
                return;
            }
        }
    }
}
