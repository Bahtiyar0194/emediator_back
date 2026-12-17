<?php

/**
 * Договор присоединения медиатора к платформе.
 *
 * Пока enabled = false или не заполнены данные оператора, договора на сайте нет:
 * одобрение заявки сразу даёт роль медиатора, как раньше.
 *
 * Текст — resources/views/joining_contract/ru.blade.php. После утверждения юристом любое
 * изменение текста — это новая редакция: увеличьте version, и медиаторы подпишут её заново.
 */
return [
    'enabled' => env('JOINING_CONTRACT_ENABLED', false),

    'version' => '1',

    // ИП, от имени которого заключается договор
    'operator' => [
        'name' => env('JOINING_OPERATOR_NAME'),
        'iin' => env('JOINING_OPERATOR_IIN'),
        'city' => env('JOINING_OPERATOR_CITY'),
        'address' => env('JOINING_OPERATOR_ADDRESS'),
        'contacts' => env('JOINING_OPERATOR_CONTACTS'),
    ],
];
