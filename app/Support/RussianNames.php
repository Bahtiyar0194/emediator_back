<?php

namespace App\Support;

/**
 * Пол по ИИН и родительный падеж ФИО для русских документов.
 *
 * Склонение — правилами, без словаря: казахские и русские фамилии на -ов/-ев/-ин, имена на согласную,
 * -а, -я, -ь, отчества на -ович/-овна. Отчества на -улы/-кызы и непривычные окончания не меняются.
 * Ошибиться правила могут, поэтому медиатор видит результат в профиле и может его исправить.
 */
class RussianNames
{
    const MALE = 'm';
    const FEMALE = 'f';

    // После этих букв пишется «и», а не «ы»: Никита → Никиты, Ольга → Ольги
    private const HUSHING = ['г', 'к', 'х', 'ж', 'ш', 'ч', 'щ'];

    /**
     * Пол по ИИН: седьмая цифра — век рождения и пол (1, 3, 5 — мужчина; 2, 4, 6 — женщина).
     * null — ИИН не похож на настоящий (иностранцы, ошибки ввода): тогда в документе остаётся «(-ая)».
     */
    public static function gender(?string $iin): ?string
    {
        if (!preg_match('/^\d{12}$/', (string) $iin)) {
            return null;
        }

        $digit = (int) $iin[6];

        if ($digit >= 1 && $digit <= 6) {
            return $digit % 2 === 1 ? self::MALE : self::FEMALE;
        }

        return null;
    }

    /**
     * Форма слова по полу: мужская, женская или обе через скобку, если пол неизвестен.
     */
    public static function byGender(?string $gender, string $male, string $female, string $unknown): string
    {
        return $gender === self::MALE ? $male : ($gender === self::FEMALE ? $female : $unknown);
    }

    /**
     * «Хабиева Мавлина Калимжановна» → «Хабиевой Мавлины Калимжановны».
     * Пол неизвестен — ФИО без изменений.
     */
    public static function genitive(?string $last, ?string $first, ?string $given, ?string $gender): string
    {
        $parts = [];

        foreach ([[$last, 'last'], [$first, 'first'], [$given, 'given']] as [$value, $kind]) {
            $value = trim((string) $value);

            if ($value === '') {
                continue;
            }

            $parts[] = $gender ? self::declinePart($value, $kind, $gender) : $value;
        }

        return implode(' ', $parts);
    }

    // Двойные фамилии и имена склоняем по частям: «Петрова-Водкина»
    private static function declinePart(string $value, string $kind, string $gender): string
    {
        $words = preg_split('/(\s+|-)/u', $value, -1, PREG_SPLIT_DELIM_CAPTURE);

        foreach ($words as $i => $word) {
            if ($word === '' || preg_match('/^(\s+|-)$/u', $word)) {
                continue;
            }

            $words[$i] = self::keepCase($word, self::declineWord(mb_strtolower($word), $kind, $gender));
        }

        return implode('', $words);
    }

    private static function declineWord(string $w, string $kind, string $gender): string
    {
        // Только кириллица, включая казахские буквы: латиницу и прочее не трогаем
        if (!preg_match('/^[а-яёәғқңөұүһі]+$/u', $w) || mb_strlen($w) < 2) {
            return $w;
        }

        if ($kind === 'given') {
            return self::patronymic($w, $gender);
        }

        return $kind === 'last' ? self::surname($w, $gender) : self::firstName($w, $gender);
    }

    private static function surname(string $w, string $gender): string
    {
        if ($gender === self::MALE) {
            if (self::endsWith($w, ['ов', 'ев', 'ёв', 'ин', 'ын'])) {
                return $w . 'а';
            }

            if (self::endsWith($w, ['ский', 'цкий', 'ской', 'цкой'])) {
                return mb_substr($w, 0, -2) . 'ого';
            }

            // Толстой → Толстого, Горький → Горького, Рыжий → Рыжего
            if (self::endsWith($w, ['ый', 'ий', 'ой'])) {
                $soft = self::endsWith($w, ['ий']) && in_array(mb_substr($w, -3, 1), ['ж', 'ш', 'ч', 'щ'], true);

                return mb_substr($w, 0, -2) . ($soft ? 'его' : 'ого');
            }

            // -их/-ых (Черных), гласные на конце (Шевченко, Ли) — не склоняются
            if (self::endsWith($w, ['их', 'ых']) || self::endsWithVowel($w)) {
                return $w;
            }

            if (self::endsWith($w, ['й'])) {
                return mb_substr($w, 0, -1) . 'я';
            }

            if (self::endsWith($w, ['ь'])) {
                return mb_substr($w, 0, -1) . 'я';
            }

            // Остальные мужские на согласную: Ким → Кима, Тен → Тена
            return $w . 'а';
        }

        if (self::endsWith($w, ['ова', 'ева', 'ёва', 'ина', 'ына'])) {
            return mb_substr($w, 0, -1) . 'ой';
        }

        if (self::endsWith($w, ['ская', 'цкая', 'ая'])) {
            return mb_substr($w, 0, -2) . 'ой';
        }

        // Женские на согласную (Ким) и прочие — не склоняются
        return $w;
    }

    private static function firstName(string $w, string $gender): string
    {
        if (self::endsWith($w, ['ия'])) {
            return mb_substr($w, 0, -1) . 'и';
        }

        if (self::endsWith($w, ['я'])) {
            return mb_substr($w, 0, -1) . 'и';
        }

        if (self::endsWith($w, ['а'])) {
            return mb_substr($w, 0, -1) . (in_array(mb_substr($w, -2, 1), self::HUSHING, true) ? 'и' : 'ы');
        }

        if ($gender === self::MALE) {
            if (self::endsWith($w, ['й', 'ь'])) {
                return mb_substr($w, 0, -1) . 'я';
            }

            // Марат → Марата, Нурлан → Нурлана; на гласную (Али, Мурзагали) — без изменений
            return self::endsWithVowel($w) ? $w : $w . 'а';
        }

        // Асель → Асели, Любовь → Любови; женские на согласную (Айгерим, Айжан) не склоняются
        if (self::endsWith($w, ['ь'])) {
            return mb_substr($w, 0, -1) . 'и';
        }

        return $w;
    }

    private static function patronymic(string $w, string $gender): string
    {
        if (self::endsWith($w, ['вич', 'ич']) && $gender === self::MALE) {
            return $w . 'а';
        }

        if (self::endsWith($w, ['вна', 'чна', 'ична'])) {
            return mb_substr($w, 0, -1) . 'ы';
        }

        // Казахские -улы/-кызы и прочее — без изменений
        return $w;
    }

    private static function endsWith(string $w, array $endings): bool
    {
        foreach ($endings as $ending) {
            if (mb_substr($w, -mb_strlen($ending)) === $ending) {
                return true;
            }
        }

        return false;
    }

    private static function endsWithVowel(string $w): bool
    {
        return in_array(mb_substr($w, -1), ['а', 'е', 'ё', 'и', 'о', 'у', 'ы', 'э', 'ю', 'я', 'ә', 'ө', 'ұ', 'ү', 'і'], true);
    }

    // Регистр как в исходном слове: ХАБИЕВА → ХАБИЕВОЙ, Хабиева → Хабиевой
    private static function keepCase(string $original, string $declined): string
    {
        if ($original === mb_strtoupper($original)) {
            return mb_strtoupper($declined);
        }

        if (mb_substr($original, 0, 1) === mb_strtoupper(mb_substr($original, 0, 1))) {
            return mb_strtoupper(mb_substr($declined, 0, 1)) . mb_substr($declined, 1);
        }

        return $declined;
    }
}
