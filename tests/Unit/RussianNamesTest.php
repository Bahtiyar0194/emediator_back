<?php

namespace Tests\Unit;

use App\Support\RussianNames;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// Склонение Ф.И.О. медиатора для русской шапки: «с участием медиатора …»
class RussianNamesTest extends TestCase
{
    public function test_gender_from_iin()
    {
        $this->assertSame(RussianNames::MALE, RussianNames::gender('950101300123'));
        $this->assertSame(RussianNames::FEMALE, RussianNames::gender('950101400123'));
        $this->assertSame(RussianNames::MALE, RussianNames::gender('050101500123'));
        $this->assertSame(RussianNames::FEMALE, RussianNames::gender('050101600123'));
        $this->assertNull(RussianNames::gender('950101000123'));
        $this->assertNull(RussianNames::gender('12345'));
        $this->assertNull(RussianNames::gender(null));
    }

    public static function names(): array
    {
        return [
            ['Хабиева', 'Мавлина', 'Калимжановна', 'f', 'Хабиевой Мавлины Калимжановны'],
            ['Хабиев', 'Марат', 'Калимжанович', 'm', 'Хабиева Марата Калимжановича'],
            ['ТЕСТОВ', 'АЙДАР', 'СЕРИКОВИЧ', 'm', 'ТЕСТОВА АЙДАРА СЕРИКОВИЧА'],
            ['Ким', 'Айгерим', null, 'f', 'Ким Айгерим'],
            ['Ким', 'Владимир', 'Ильич', 'm', 'Кима Владимира Ильича'],
            ['Сапарова', 'Асель', 'Нурланқызы', 'f', 'Сапаровой Асели Нурланқызы'],
            ['Нұрланов', 'Ерғали', 'Серікұлы', 'm', 'Нұрланова Ерғали Серікұлы'],
            ['Шевченко', 'Мария', 'Петровна', 'f', 'Шевченко Марии Петровны'],
            ['Толстой', 'Алексей', 'Николаевич', 'm', 'Толстого Алексея Николаевича'],
            ['Петрова-Водкина', 'Ольга', 'Ильинична', 'f', 'Петровой-Водкиной Ольги Ильиничны'],
            ['Жуковская', 'Гульнур', 'Ахметовна', 'f', 'Жуковской Гульнур Ахметовны'],
            ['Черных', 'Никита', 'Игоревич', 'm', 'Черных Никиты Игоревича'],
            ['Ли', 'Айжан', null, 'f', 'Ли Айжан'],
            // Пол неизвестен — оставляем как есть, медиатор поправит сам
            ['Хабиева', 'Мавлина', 'Калимжановна', null, 'Хабиева Мавлина Калимжановна'],
        ];
    }

    #[DataProvider('names')]
    public function test_genitive(string $last, string $first, ?string $given, ?string $gender, string $expected)
    {
        $this->assertSame($expected, RussianNames::genitive($last, $first, $given, $gender));
    }

    public function test_association_name_without_repeated_prefix()
    {
        $this->assertSame('«Центр медиации «TATULAS»»', associationName('Общественное объединение «Центр медиации «TATULAS»»'));
        $this->assertSame('"Центр медиации Келісім"', associationName('ОО Центр медиации Келісім'));
        $this->assertSame('«Бітім»', associationName('Қоғамдық бірлестік «Бітім»'));
        $this->assertSame('"Медиатор"', associationName('Медиатор'));
    }
}
