# Уведомления о сбоях E-Mediator

| Что случилось | Кто пишет в Telegram |
|---|---|
| Не создалась или не отправилась резервная копия | healthchecks.io |
| Упал сервер, планировщик, сайт, API или база, истёк сертификат, мало места на диске | healthchecks.io |
| Ошибка 500, сбой подписания, SIGEX не отвечает, ошибка в задаче по расписанию | свой бот |

Текст ошибок бот **не отправляет**: в нём бывают ИИН и ФИО. В сообщении — тип ошибки, место
в коде и маршрут; подробности — в `storage/logs/laravel.log`. Одинаковая ошибка приходит
не чаще раза в час, всего — до 20 сообщений в час.

## 1. healthchecks.io

Integrations → Telegram — подключить свой чат. Затем две проверки (Add Check):

| Имя | Schedule | Period / Cron | Grace Time |
|---|---|---|---|
| `backup` | Cron, часовой пояс UTC | `30 21 * * *` | 2 часа |
| `site` | Simple | 5 минут | 10 минут |

У обеих должна быть включена интеграция Telegram. Адрес проверки (`https://hc-ping.com/…`) —
секрет: зная его, можно отметиться вместо сервера.

## 2. Бот

1. @BotFather → `/newbot` → получить токен.
2. Открыть своего бота, нажать «Start» и написать ему что-нибудь: первым он писать не может.
3. Узнать `chat_id` на сервере. Строки выполнять по одной; токен не виден на экране
   и не попадает в историю команд:

```bash
read -rsp 'Токен: ' T; echo "длина: ${#T}"      # около 46; 0 — не вставился
curl -sS -m 10 "https://api.telegram.org/bot$T/getMe"; echo        # ok:true — токен верный
curl -sS -m 10 "https://api.telegram.org/bot$T/getUpdates"; echo   # число после "chat":{"id":
unset T
```

`"result":[]` — бот сообщений не получил: написать ему ещё раз и повторить `getUpdates`.

Тот же бот присылает уведомления медиаторам и сторонам (`config/telegram.php`), и у него
включён вебхук — тогда `getUpdates` отвечает ошибкой 409. Чтобы снова узнать `chat_id`:
`sudo -u www-data php artisan telegram:webhook --delete`, затем `getUpdates`, затем
`sudo -u www-data php artisan telegram:webhook` — уведомления снова заработают.

## 3. Настройки на сервере

Бэкап — в `/etc/emediator-backup.conf`:

```
HEALTHCHECK_URL=https://hc-ping.com/<адрес проверки backup>
```

Приложение — в `/var/www/emediator_back/.env`:

```
TELEGRAM_TOKEN=<токен>
ALERT_TELEGRAM_CHAT_ID=<chat_id>
MONITOR_PING_URL=https://hc-ping.com/<адрес проверки site>
MONITOR_SITE_URL=https://emediator.kz
MONITOR_API_URL=https://api.emediator.kz
MONITOR_MIN_FREE_GB=2
```

```bash
cd /var/www/emediator_back
sudo -u www-data php artisan config:cache
sudo -u www-data php artisan route:cache
```

## 4. Проверка

```bash
sudo -u www-data php artisan alerts:test      # сообщение от бота
sudo -u www-data php artisan monitor:site     # «Всё в порядке», проверка site — зелёная
bash /var/www/emediator_back/scripts/backup.sh    # от root; проверка backup — зелёная
```

Настоящая тревога: очистить `MONITOR_PING_URL`, выполнить `config:cache` и подождать 15–20 минут.
После сообщения вернуть адрес и снова выполнить `config:cache`.

Если `site` покраснела, причина — в событиях проверки на healthchecks.io или по команде
`monitor:site`. Если там пусто, не работает сам сервер или планировщик
(`/etc/cron.d/emediator-schedule`).
