<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Проверить сайт, API с базой и место на диске и отметиться на healthchecks.io.
 * Отметка уходит, только если всё в порядке: нет отметок — healthchecks.io пишет в Telegram.
 * Так замечается и падение всего сервера, о котором он сам сообщить не может.
 */
class MonitorSite extends Command
{
    protected $signature = 'monitor:site';

    protected $description = 'Check the site, API and disk, then ping healthchecks.io';

    public function handle()
    {
        $problems = array_values(array_filter([
            $this->checkUrl('Сайт', config('monitoring.site_url'), '__nuxt'),
            $this->checkUrl('API', rtrim(config('monitoring.api_url'), '/') . '/api/v1/health', '"status":"ok"'),
            $this->checkDisk(),
        ]));

        foreach ($problems as $problem) {
            $this->error($problem);
        }

        if ($problems) {
            Log::warning('Site check failed', ['problems' => $problems]);
        } else {
            $this->info('Всё в порядке');
        }

        $this->ping($problems);

        // Всегда 0: проверка выполнена, о её итоге сообщает healthchecks.io. На ненулевой код
        // планировщик отвечает исключением, и каждый случайный сбой уходил бы в Telegram
        return 0;
    }

    private function checkUrl(string $name, string $url, string $expected): ?string
    {
        try {
            $response = Http::timeout(15)->get($url);
        } catch (\Throwable $e) {
            // Причина от cURL отличает сбой DNS («Resolving timed out») от сети и самого сайта
            $reason = preg_match('/cURL error \d+: [^(]+/', $e->getMessage(), $match) ? trim($match[0]) : class_basename($e);

            return "$name: нет ответа ($url) — $reason";
        }

        if (!$response->successful()) {
            return "$name: код {$response->status()} ($url)";
        }

        // Заглушка веб-сервера тоже отвечает 200
        return strpos($response->body(), $expected) === false ? "$name: неожиданный ответ ($url)" : null;
    }

    private function checkDisk(): ?string
    {
        $free = @disk_free_space(storage_path());

        if ($free === false) {
            return 'Диск: не удалось узнать свободное место';
        }

        $freeGb = $free / 1024 ** 3;

        return $freeGb < (float) config('monitoring.min_free_gb')
            ? 'Диск: свободно ' . number_format($freeGb, 1, ',', '') . ' ГБ'
            : null;
    }

    private function ping(array $problems): void
    {
        $url = rtrim((string) config('monitoring.ping_url'), '/');

        if ($url === '') {
            $this->line('MONITOR_PING_URL не задан — отметка не отправлена');
            return;
        }

        try {
            // /log — запись причины без отметки «всё хорошо»: тревогу поднимет пропуск отметок,
            // поэтому один случайный сбой проверки никого не будит
            // Только IPv4: по IPv6 сервер до hc-ping.com не достаёт, а PHP сам на IPv4 не переходит
            $http = Http::timeout(10)->withOptions(['force_ip_resolve' => 'v4']);
            $response = $problems
                ? $http->withBody(implode("\n", $problems), 'text/plain')->post($url . '/log')
                : $http->get($url);

            if (!$response->successful()) {
                $this->error('healthchecks.io ответил кодом ' . $response->status());
            }
        } catch (\Throwable $e) {
            $this->error('healthchecks.io недоступен');
        }
    }
}
