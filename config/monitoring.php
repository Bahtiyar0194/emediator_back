<?php

// Уведомления о сбоях (scripts/MONITORING.md). Пустые значения — уведомления выключены
return [

    // Бот @emediator_bot: он же присылает уведомления пользователям (config/telegram.php).
    // ALERT_TELEGRAM_TOKEN — прежнее имя, пока на сервере не переименовано
    'telegram_token' => env('TELEGRAM_TOKEN', env('ALERT_TELEGRAM_TOKEN')),
    'telegram_chat_id' => env('ALERT_TELEGRAM_CHAT_ID'),

    // Адрес проверки healthchecks.io: monitor:site отмечается здесь, пока сайт работает
    'ping_url' => env('MONITOR_PING_URL'),

    // Что проверять: главная сайта и API по публичным адресам
    'site_url' => env('MONITOR_SITE_URL', env('FRONTEND_URL', 'http://localhost:3000')),
    'api_url' => env('MONITOR_API_URL', env('APP_URL', 'http://localhost')),

    // Меньше свободного места на диске — сбой (бэкапу и PDF нужно место)
    'min_free_gb' => env('MONITOR_MIN_FREE_GB', 2),

];
