<?php

// Уведомления для медиаторов и сторон (App\Services\TelegramNotifier).
// Бот тот же, что пишет о сбоях (@emediator_bot, config/monitoring.php): сообщения о сбоях
// уходят только в чат ALERT_TELEGRAM_CHAT_ID, остальным — их уведомления.
// Пока не заданы имя бота и секрет вебхука, функция выключена: в профиле нет блока Telegram
return [

    'token' => env('TELEGRAM_TOKEN', env('ALERT_TELEGRAM_TOKEN')),

    // Имя бота без @ — для ссылки t.me/<имя>?start=...
    'username' => env('TELEGRAM_BOT_USERNAME'),

    // Секрет вебхука: Telegram присылает его в заголовке, чужие запросы отклоняются.
    // Только латиница, цифры, _ и -, до 256 символов
    'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET'),

];
