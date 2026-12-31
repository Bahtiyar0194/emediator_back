<?php

namespace Tests\Support;

use App\Services\TelegramBot;

// Бот без сети: запоминает запросы к Telegram, отвечает кодом $status
class FakeTelegramBot extends TelegramBot
{
    public $calls = [];

    public $status = 200;

    public function enabled(): bool
    {
        return true;
    }

    public function username(): string
    {
        return 'emediator_test_bot';
    }

    public function call(string $method, array $params): ?array
    {
        $this->calls[] = [$method, $params];

        return [$this->status, ['ok' => $this->status === 200]];
    }

    // Отправленные сообщения: [chat_id, текст, адрес кнопки]
    public function messages(): array
    {
        return array_values(array_map(fn ($call) => [
            $call[1]['chat_id'],
            $call[1]['text'],
            $call[1]['reply_markup']['inline_keyboard'][0][0]['url'] ?? null,
        ], array_filter($this->calls, fn ($call) => $call[0] === 'sendMessage')));
    }
}
