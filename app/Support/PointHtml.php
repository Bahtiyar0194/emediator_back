<?php

namespace App\Support;

use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * Очистка HTML пунктов соглашения и договора (текст из редактора TipTap).
 *
 * Пункты попадают в PDF как есть ({!! !!}), поэтому оставляем только разметку редактора:
 * абзацы, жирный/курсив/подчёркивание, списки, заголовки, таблицы, выравнивание и размер шрифта.
 * Картинки, ссылки, скрипты, стили, iframe и обработчики событий удаляются —
 * иначе при генерации PDF сервер мог бы обращаться по чужим адресам.
 */
class PointHtml
{
    // Теги, которые остаются (без атрибутов, кроме перечисленных ниже)
    private const ALLOWED_TAGS = [
        'p', 'br', 'strong', 'b', 'em', 'i', 'u', 's', 'span', 'sub', 'sup',
        'ul', 'ol', 'li', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote',
        'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'colgroup', 'col',
    ];

    // Теги, которые удаляются вместе с содержимым
    private const DROP_WITH_CONTENT = [
        'script', 'style', 'iframe', 'object', 'embed', 'svg', 'math', 'link', 'meta',
        'img', 'video', 'audio', 'source', 'picture', 'form', 'input', 'button', 'textarea',
        'select', 'template', 'noscript', 'frame', 'frameset', 'base',
    ];

    private const ALLOWED_ATTRIBUTES = ['style', 'colspan', 'rowspan', 'colwidth'];

    // CSS-свойства, которые даёт редактор
    private const ALLOWED_STYLES = ['text-align', 'font-size', 'color', 'background-color', 'width', 'min-width'];

    public static function clean($html)
    {
        $html = (string) $html;

        if (trim($html) === '') {
            return $html;
        }

        $document = new DOMDocument('1.0', 'UTF-8');

        $previous = libxml_use_internal_errors(true);
        $document->loadHTML(
            '<?xml encoding="UTF-8"><div id="point-root">' . $html . '</div>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $document->getElementById('point-root');

        if (!$root) {
            return htmlspecialchars(strip_tags($html), ENT_QUOTES, 'UTF-8');
        }

        self::cleanChildren($root);

        $result = '';
        foreach ($root->childNodes as $child) {
            $result .= $document->saveHTML($child);
        }

        return $result;
    }

    /**
     * Пункт для пункта списка в PDF: очищенный HTML, где первый абзац развёрнут.
     *
     * Номер пункта («1.») — это ::before у <li>. Если текст начинается с блочного <p>
     * (редактор всегда оборачивает текст в абзац, часто с style="text-align: …"),
     * абзац уходит на новую строку и номер остаётся один. Первый абзац снимаем
     * при любых атрибутах; его выравнивание не теряется — у пункта по умолчанию justify.
     * Остальные абзацы остаются блоками, как в редакторе.
     */
    public static function forListItem($html)
    {
        $html = self::clean($html);

        if (!preg_match('/^\s*<p[\s>]/i', $html)) {
            return $html;
        }

        $document = new DOMDocument('1.0', 'UTF-8');

        $previous = libxml_use_internal_errors(true);
        $document->loadHTML(
            '<?xml encoding="UTF-8"><div id="point-root">' . $html . '</div>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $document->getElementById('point-root');

        if (!$root) {
            return $html;
        }

        // Первый элемент, перед которым только пробелы
        $first = null;
        foreach ($root->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $first = $child;
                break;
            }
            if (trim($child->textContent) !== '') {
                return $html;
            }
        }

        if (!$first || strtolower($first->tagName) !== 'p') {
            return $html;
        }

        while ($first->firstChild) {
            $root->insertBefore($first->firstChild, $first);
        }
        $root->removeChild($first);

        $result = '';
        foreach ($root->childNodes as $child) {
            $result .= $document->saveHTML($child);
        }

        return trim($result);
    }

    // Пункты деревом: [{content, children: [...]}, ...] (массивы или объекты)
    public static function cleanPoints($points)
    {
        if (!is_array($points)) {
            return $points;
        }

        foreach ($points as $key => $point) {
            if (is_array($point)) {
                if (isset($point['content'])) {
                    $point['content'] = self::clean($point['content']);
                }
                if (isset($point['children'])) {
                    $point['children'] = self::cleanPoints($point['children']);
                }
            } elseif (is_object($point)) {
                if (isset($point->content)) {
                    $point->content = self::clean($point->content);
                }
                if (isset($point->children)) {
                    $point->children = self::cleanPoints($point->children);
                }
            }

            $points[$key] = $point;
        }

        return $points;
    }

    private static function cleanChildren(DOMNode $node)
    {
        // Снимок списка: дерево меняется по ходу
        $children = iterator_to_array($node->childNodes);

        foreach ($children as $child) {
            if ($child->nodeType === XML_COMMENT_NODE || $child->nodeType === XML_PI_NODE) {
                $node->removeChild($child);
                continue;
            }

            if (!$child instanceof DOMElement) {
                continue;
            }

            $tag = strtolower($child->tagName);

            if (in_array($tag, self::DROP_WITH_CONTENT, true)) {
                $node->removeChild($child);
                continue;
            }

            self::cleanChildren($child);

            if (!in_array($tag, self::ALLOWED_TAGS, true)) {
                // Незнакомый тег — убираем его, содержимое оставляем
                while ($child->firstChild) {
                    $node->insertBefore($child->firstChild, $child);
                }
                $node->removeChild($child);
                continue;
            }

            self::cleanAttributes($child);
        }
    }

    private static function cleanAttributes(DOMElement $element)
    {
        $names = [];
        foreach ($element->attributes as $attribute) {
            $names[] = $attribute->name;
        }

        foreach ($names as $name) {
            $lower = strtolower($name);

            if (!in_array($lower, self::ALLOWED_ATTRIBUTES, true)) {
                $element->removeAttribute($name);
                continue;
            }

            $value = $element->getAttribute($name);

            if ($lower === 'style') {
                $style = self::cleanStyle($value);
                $style === '' ? $element->removeAttribute($name) : $element->setAttribute($name, $style);
            } elseif (!preg_match('/^[0-9,\s]{1,40}$/', $value)) {
                // colspan / rowspan / colwidth — только числа
                $element->removeAttribute($name);
            }
        }
    }

    private static function cleanStyle($style)
    {
        $kept = [];

        foreach (explode(';', $style) as $declaration) {
            if (strpos($declaration, ':') === false) {
                continue;
            }

            [$property, $value] = array_map('trim', explode(':', $declaration, 2));
            $property = strtolower($property);

            if (!in_array($property, self::ALLOWED_STYLES, true)) {
                continue;
            }

            // Только простые значения: никаких url(), expression(), import и т. п.
            if (!preg_match('/^[#a-zA-Z0-9.%\s,()-]{1,60}$/', $value) || preg_match('/url|expression|import|javascript/i', $value)) {
                continue;
            }

            $kept[] = $property . ': ' . $value;
        }

        return implode('; ', $kept);
    }
}
