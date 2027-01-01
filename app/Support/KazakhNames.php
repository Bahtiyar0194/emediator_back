<?php

namespace App\Support;

/**
 * Ілік септік (родительный падеж) для казахской шапки документа:
 * «Мұқан Тынышбай Қасымұлы қатысуымен» → «Мұқан Тынышбай Қасымұлының қатысуымен».
 *
 * Окончание ставится только к последнему слову. Выбор — по последней букве:
 * гласная и м, н, ң — -ның/-нің; л, р, й, у, и, ж, з — -дың/-дің; остальные согласные — -тың/-тің.
 * Твёрдый или мягкий вариант — по последней гласной слова.
 */
class KazakhNames
{
    private const BACK = ['а', 'о', 'ұ', 'ы', 'я', 'ё'];
    private const FRONT = ['ә', 'ө', 'ү', 'і', 'е', 'э', 'и'];
    private const AFTER_N = ['а', 'ә', 'е', 'э', 'о', 'ө', 'ұ', 'ү', 'ы', 'і', 'я', 'ё', 'ю', 'м', 'н', 'ң'];
    private const AFTER_D = ['л', 'р', 'й', 'у', 'и', 'ж', 'з'];

    public static function genitive(?string $last, ?string $first, ?string $given): string
    {
        // Нет отчества (пусто или прочерк) — окончание получает имя
        $words = array_values(array_filter(array_map(fn ($v) => trim((string) $v), [$last, $first, $given]), fn ($v) => preg_match('/\p{L}/u', $v)));

        if (!$words) {
            return '';
        }

        $words[] = self::withSuffix(array_pop($words));

        return implode(' ', $words);
    }

    public static function withSuffix(string $word): string
    {
        $lower = mb_strtolower($word);
        $letters = array_values(array_filter(mb_str_split($lower), fn ($ch) => $ch !== 'ь' && $ch !== 'ъ'));

        if (!$letters) {
            return $word;
        }

        $end = end($letters);
        $suffix = in_array($end, self::AFTER_N, true) ? 'н' : (in_array($end, self::AFTER_D, true) ? 'д' : 'т');
        $suffix .= self::isFront($letters) ? 'ің' : 'ың';

        // ТЕСТОВ → ТЕСТОВТЫҢ
        return $word . ($word === mb_strtoupper($word) && mb_strlen($word) > 1 ? mb_strtoupper($suffix) : $suffix);
    }

    // Мягкий вариант — если последняя гласная передняя (у, ю — по предыдущей гласной)
    private static function isFront(array $letters): bool
    {
        for ($i = count($letters) - 1; $i >= 0; $i--) {
            if (in_array($letters[$i], self::FRONT, true)) {
                return true;
            }
            if (in_array($letters[$i], self::BACK, true)) {
                return false;
            }
        }

        return false;
    }
}
