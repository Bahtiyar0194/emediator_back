<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Таблица подписей внизу документа: рядами по четыре, неполный ряд дополнен пустыми ячейками.
 */
class SignatureTableTest extends TestCase
{
    public static function counts(): array
    {
        // всего подписей (с медиатором), рядов, ячеек
        return [[2, 1, 2], [3, 1, 3], [4, 1, 4], [5, 2, 8], [8, 2, 8], [11, 3, 12]];
    }

    #[DataProvider('counts')]
    public function test_signatures_are_split_into_rows(int $signatures, int $rows, int $cells)
    {
        $parties = [];

        for ($i = 1; $i <= $signatures; $i++) {
            $parties[] = (object) [
                'is_mediator' => $i === $signatures ? 1 : 0,
                'last_name' => "Фамилия$i", 'first_name' => 'Имя', 'iin' => '900101300001', 'data' => null,
            ];
        }

        $html = view('layouts.parts.footer', [
            'signed' => true, 'doctype' => 'agreement', 'lang' => 'ru', 'parties' => $parties,
            'document' => (object) ['status_type_id' => 11],
        ])->render();

        $this->assertSame($rows, substr_count($html, '<tr'));
        $this->assertSame($rows, substr_count($html, '</tr>'));
        $this->assertSame($cells, substr_count($html, '<td'));
        $this->assertSame($signatures, substr_count($html, 'Фамилия'));
    }
}
