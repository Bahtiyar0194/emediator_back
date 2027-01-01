<?php

namespace Tests\Unit;

use App\Support\KazakhNames;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// Ілік септік ФИО медиатора для казахской шапки: «… қатысуымен»
class KazakhNamesTest extends TestCase
{
    public static function names(): array
    {
        return [
            // После гласных и м, н, ң — -ның/-нің
            ['Мұқан', 'Тынышбай', 'Қасымұлы', 'Мұқан Тынышбай Қасымұлының'],
            ['Сейітова', 'Айгүл', 'Қасымқызы', 'Сейітова Айгүл Қасымқызының'],
            ['Ким', 'Айгерим', null, 'Ким Айгеримнің'],
            ['Омаров', 'Ержан', null, 'Омаров Ержанның'],
            ['Хабиева', 'Мавлина', 'Калимжановна', 'Хабиева Мавлина Калимжановнаның'],
            // После л, р, й, у, и, ж, з — -дың/-дің
            ['Мұқан', 'Тынышбай', null, 'Мұқан Тынышбайдың'],
            ['Мұқан', 'Тынышбай', ' ', 'Мұқан Тынышбайдың'],
            ['Мұқан', 'Тынышбай', '—', 'Мұқан Тынышбайдың'],
            ['Ахметова', 'Гүлнар', null, 'Ахметова Гүлнардың'],
            ['Сапарова', 'Әсел', null, 'Сапарова Әселдің'],
            ['Уәлиев', 'Әли', null, 'Уәлиев Әлидің'],
            // После остальных согласных — -тың/-тің
            ['Сейітов', 'Серік', null, 'Сейітов Серіктің'],
            ['Бекова', 'Қайрат', null, 'Бекова Қайраттың'],
            ['Хабиев', 'Марат', 'Калимжанович', 'Хабиев Марат Калимжановичтің'],
            // Заглавными — окончание тоже заглавными
            ['ТЕСТОВ', 'АЙДАР', 'СЕРИКОВИЧ', 'ТЕСТОВ АЙДАР СЕРИКОВИЧТІҢ'],
        ];
    }

    #[DataProvider('names')]
    public function test_genitive(?string $last, ?string $first, ?string $given, string $expected)
    {
        $this->assertSame($expected, KazakhNames::genitive($last, $first, $given));
    }

    public function test_empty_name()
    {
        $this->assertSame('', KazakhNames::genitive(null, ' ', null));
    }
}
