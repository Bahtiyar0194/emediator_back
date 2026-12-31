<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Запросы к Telegram Bot API от бота уведомлений (config/telegram.php).
 * Методы не бросают исключений: сбой Telegram не должен мешать работе сайта.
 */
class TelegramBot
{
    const TIMEOUT_SECONDS = 5;

    // Без секрета вебхук не принимает «Старт» — подключиться было бы нельзя
    public function enabled(): bool
    {
        return (bool) config('telegram.token') && (bool) $this->username() && (bool) config('telegram.webhook_secret');
    }

    public function username(): string
    {
        return ltrim((string) config('telegram.username'), '@');
    }

    /**
     * Вызвать метод API. Возвращает [код ответа, тело] или null, если Telegram недоступен.
     */
    public function call(string $method, array $params): ?array
    {
        try {
            // Только IPv4: на сервере IPv6 до внешних сервисов не работает
            $response = Http::timeout(self::TIMEOUT_SECONDS)->withOptions(['force_ip_resolve' => 'v4'])
                ->post('https://api.telegram.org/bot' . config('telegram.token') . '/' . $method, $params);

            return [$response->status(), $response->json() ?? []];
        } catch (Throwable $e) {
            // Текст ошибки не пишем: в нём адрес запроса с токеном бота
            Log::warning('Telegram request failed', ['method' => $method, 'reason' => class_basename($e)]);

            return null;
        }
    }

    /**
     * Сообщение в чат. $button — ['text' => ..., 'url' => ...] или null.
     * Возвращает код ответа (0 — Telegram недоступен).
     */
    public function send($chatId, string $text, ?array $button = null): int
    {
        $params = ['chat_id' => $chatId, 'text' => $text, 'link_preview_options' => ['is_disabled' => true]];

        if ($button) {
            $params['reply_markup'] = ['inline_keyboard' => [[$button]]];
        }

        $result = $this->call('sendMessage', $params);

        if ($result && $result[0] !== 200 && $result[0] !== 403) {
            Log::warning('Telegram message not sent', ['status' => $result[0], 'description' => $result[1]['description'] ?? null]);
        }

        return $result[0] ?? 0;
    }
}
