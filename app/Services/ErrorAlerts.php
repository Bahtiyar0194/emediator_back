<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Console\Exception\ExceptionInterface as ConsoleException;
use Symfony\Component\ErrorHandler\Error\FatalError;
use Throwable;

/**
 * Сообщения разработчику в Telegram о сбоях на сервере.
 *
 * Текст ошибки НЕ отправляется: в нём бывают персональные данные (QueryException содержит
 * значения запроса — ИИН, ФИО) и ссылки. Уходит только тип ошибки, место в коде и маршрут
 * без значений параметров; подробности — в логе на сервере.
 *
 * Сбой самих уведомлений ни на что не влияет: методы не бросают исключений.
 */
class ErrorAlerts
{
    const REPEAT_AFTER_SECONDS = 3600; // одинаковая ошибка — не чаще раза в час
    const MAX_PER_HOUR = 20;
    const TIMEOUT_SECONDS = 5;

    // Сообщения, ждущие окончания ответа: пользователь не должен ждать Telegram
    private $pending = [];

    private $responseSent = false;

    // Необработанная ошибка (App\Exceptions\Handler) или перехваченная в контроллере
    public function exception(Throwable $e, string $title = 'Ошибка на сервере'): void
    {
        try {
            // Опечатка в команде artisan — не сбой
            if (!$this->enabled() || $e instanceof ConsoleException) {
                return;
            }

            $details = [$this->describeType($e) . ', ' . $this->describePlace($e)];

            // Неудача задачи планировщика возникает внутри фреймворка: без имени команды
            // непонятно, какая из них не сработала. Параметры команды не отправляем
            if (preg_match('~^Scheduled command \[.*?artisan[\'"]?\s+([\w:-]+)~', $e->getMessage(), $match)) {
                $details[] = 'Задача: ' . $match[1];
            }

            $this->alert($title, $details, $e instanceof FatalError);
        } catch (Throwable $ignored) {
            // Уведомление не должно мешать обработке исходной ошибки
        }
    }

    /**
     * Сбой без исключения. $details — только технические сведения (код ответа, действие),
     * без данных сторон и ответов сторонних сервисов.
     */
    public function failure(string $title, array $details = []): void
    {
        try {
            if ($this->enabled()) {
                $this->alert($title, $details);
            }
        } catch (Throwable $ignored) {
        }
    }

    // Ответ пользователю отправлен: отправить накопленное, дальше — сразу
    public function flush(): void
    {
        $this->responseSent = true;

        foreach ($this->pending as $text) {
            $this->send($text);
        }

        $this->pending = [];
    }

    // Отправить сообщение сейчас, без ограничений. Возвращает, принял ли его Telegram
    public function send(string $text): bool
    {
        try {
            // Только IPv4: на сервере IPv6 до внешних сервисов не работает
            $response = Http::timeout(self::TIMEOUT_SECONDS)->withOptions(['force_ip_resolve' => 'v4'])->post(
                'https://api.telegram.org/bot' . config('monitoring.telegram_token') . '/sendMessage',
                [
                    'chat_id' => config('monitoring.telegram_chat_id'),
                    'text' => $text,
                    'disable_web_page_preview' => true,
                ]
            );

            if ($response->successful()) {
                return true;
            }

            $reason = 'HTTP ' . $response->status();
        } catch (Throwable $e) {
            // Текст ошибки не пишем: в нём адрес запроса с токеном бота
            $reason = class_basename($e);
        }

        try {
            Log::warning('Telegram alert not sent', ['reason' => $reason]);
        } catch (Throwable $ignored) {
        }

        return false;
    }

    public function enabled(): bool
    {
        return (bool) config('monitoring.telegram_token') && (bool) config('monitoring.telegram_chat_id');
    }

    private function alert(string $title, array $details, bool $fatal = false): void
    {
        if (!Cache::add('alerts:' . md5($title . '|' . implode('|', $details)), 1, self::REPEAT_AFTER_SECONDS)) {
            return;
        }

        $hour = 'alerts:hour:' . now()->format('YmdH');
        Cache::add($hour, 0, 7200);
        $count = (int) Cache::increment($hour);

        if ($count > self::MAX_PER_HOUR) {
            return;
        }

        $lines = array_merge(['🔴 ' . $title], $details, [$this->describeSource(), now()->format('d.m.Y H:i')]);

        if ($count === self::MAX_PER_HOUR) {
            $lines[] = 'Сообщений слишком много: до конца часа остальные — только в логе.';
        }

        $text = implode("\n", array_filter($lines));

        // После фатальной ошибки завершение запроса не выполняется — откладывать некуда
        if ($fatal || $this->responseSent || app()->runningInConsole()) {
            $this->send($text);
        } else {
            $this->pending[] = $text;
        }
    }

    private function describeType(Throwable $e): string
    {
        // У анонимных классов в имени — путь к файлу
        $type = explode('@', class_basename($e))[0];
        $code = (string) $e->getCode();

        // SQLSTATE и подобные короткие коды
        return $code !== '0' && preg_match('/^[A-Z0-9]{1,6}$/', $code) ? "$type ($code)" : $type;
    }

    // Место в коде приложения: ошибка базы возникает внутри vendor, а нужна строка, которая её вызвала
    private function describePlace(Throwable $e): string
    {
        $frames = array_merge([['file' => $e->getFile(), 'line' => $e->getLine()]], $e->getTrace());
        $app = str_replace('\\', '/', app_path()) . '/';

        foreach ($frames as $frame) {
            $file = str_replace('\\', '/', $frame['file'] ?? '');

            if (strpos($file, $app) === 0 && strpos($file, $app . 'Http/Middleware/') !== 0) {
                return 'app/' . substr($file, strlen($app)) . ':' . ($frame['line'] ?? '?');
            }
        }

        return basename($e->getFile()) . ':' . $e->getLine();
    }

    // Маршрут — шаблоном ({uuid}, {iin}): сами значения не отправляем. Команда — без аргументов
    private function describeSource(): string
    {
        if (app()->runningInConsole()) {
            return 'artisan ' . ($_SERVER['argv'][1] ?? '');
        }

        $route = request()->route();

        return $route ? request()->method() . ' /' . ltrim($route->uri(), '/') : '';
    }
}
