<?php

namespace App\Support;

use DOMDocument;
use DOMElement;
use RuntimeException;

/**
 * Два текста одного документа в две колонки: строка таблицы — абзац на одном языке и тот же
 * абзац на другом. Страница переносится между строками, длинный абзац не разрывается
 * (DomPDF не умеет делить строку таблицы), поэтому строка — абзац, а не раздел.
 *
 * Тексты должны совпадать по структуре: те же элементы в том же порядке, у списков — то же
 * число пунктов. Иначе абзацы разъедутся, и это ошибка шаблона, а не повод собрать PDF.
 */
class BilingualText
{
    /** @return array<int, array{0: string, 1: string}> строки: [левая колонка, правая колонка] */
    public static function rows(string $left, string $right): array
    {
        $a = self::blocks($left);
        $b = self::blocks($right);

        if (array_column($a, 'kind') !== array_column($b, 'kind')) {
            throw new RuntimeException('Тексты документа не совпадают по структуре');
        }

        $rows = [];
        $glue = false;

        foreach ($a as $i => $block) {
            // Заголовок раздела и вводная фраза списка не отрываются от следующего абзаца
            if ($glue) {
                $rows[count($rows) - 1][0] .= $block['html'];
                $rows[count($rows) - 1][1] .= $b[$i]['html'];
            } else {
                $rows[] = [$block['html'], $b[$i]['html']];
            }

            $glue = $block['glue'];
        }

        return $rows;
    }

    /** Абзацы верхнего уровня; список — по пункту */
    private static function blocks(string $html): array
    {
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?><div id="root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();

        $blocks = [];

        foreach ($dom->getElementById('root')->childNodes as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }

            if ($node->tagName === 'ul') {
                foreach ($node->getElementsByTagName('li') as $li) {
                    $blocks[] = ['kind' => 'li', 'glue' => false, 'html' => '<ul><li>' . self::inner($dom, $li) . '</li></ul>'];
                }

                continue;
            }

            $class = ' ' . $node->getAttribute('class') . ' ';

            $blocks[] = [
                'kind' => $node->tagName . trim($class),
                'glue' => $node->tagName === 'h1' || $node->tagName === 'h2' || str_contains($class, ' lead ') || str_contains($class, ' subtitle '),
                'html' => $dom->saveHTML($node),
            ];
        }

        return $blocks;
    }

    private static function inner(DOMDocument $dom, DOMElement $node): string
    {
        $html = '';

        foreach ($node->childNodes as $child) {
            $html .= $dom->saveHTML($child);
        }

        return $html;
    }
}
