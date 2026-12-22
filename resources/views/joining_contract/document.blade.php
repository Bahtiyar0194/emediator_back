{{-- Договор присоединения медиатора: казахский (слева) и русский (справа) тексты в две колонки, абзац напротив абзаца.
     Медиатор подписывает PDF целиком. Строки собирает App\Support\BilingualText из text_kk и text_ru.
     ЧЕРНОВИК: текст не утверждён юристом, казахский перевод не проверен.
     После утверждения любое изменение любого из текстов — новая редакция: version в config/joining_contract.php --}}
<!DOCTYPE html>
<html lang="ru">
    <head>
        <meta charset="UTF-8">
        <style>
            @page { margin: 15mm 12mm 18mm 20mm; }
            body { font-family: "Roboto", sans-serif; font-size: 11px; line-height: 14px; }
            .columns { width: 100%; border-collapse: collapse; table-layout: fixed; }
            .columns tr { page-break-inside: avoid; }
            /* По ширине в узкой колонке — большие пробелы между словами */
            .columns td { width: 50%; vertical-align: top; padding: 0 9px 0 0; text-align: left; }
            .columns td + td { padding: 0 0 0 9px; border-left: 1px solid #ccc; }
            h1 { font-size: 16px; margin: 0 0 6px; text-align: center; }
            h2 { font-size: 12px; line-height: 15px; margin: 12px 0 5px; text-align: left; }
            p { margin: 0 0 6px; }
            ul { margin: 0 0 4px; padding-left: 16px; }
            .strong { font-weight: bold; }
            .nowrap { white-space: nowrap; }
            .subtitle { font-weight: bold; text-align: center; }
            .place { margin-bottom: 8px; }
            .side { border: 1px solid #000; padding: 7px 8px 1px; margin-bottom: 6px; text-align: left; }
            .side p { margin-bottom: 4px; }
            .edition { color: #666; font-size: 10px; text-align: center; }
        </style>
    </head>

    <body>
        <table class="columns">
            @foreach ($rows as [$kk, $ru])
                <tr>
                    <td lang="kk">{!! $kk !!}</td>
                    <td>{!! $ru !!}</td>
                </tr>
            @endforeach
        </table>
    </body>
</html>
