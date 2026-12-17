    @php
        // Подписи полей на языке документа (казахский — только для договора медиации)
        $labels = ($lang ?? 'ru') === 'kk'
            ? ['party' => 'Тарап', 'mediator' => 'Медиатор', 'name' => 'Т.А.Ә.', 'iin' => 'ЖСН', 'representative' => 'Тараптың өкілі', 'not_signed' => 'Қол қойылмаған']
            : ['party' => 'Сторона', 'mediator' => 'Медиатор', 'name' => 'Ф.И.О', 'iin' => 'ИИН', 'representative' => 'Представитель стороны', 'not_signed' => 'Не подписано'];

        // Подписи — рядами по четыре: в одной строке пятая и следующие уходили за край листа
        $perRow = min(4, count($parties));
        $emptyCells = $perRow ? ($perRow - count($parties) % $perRow) % $perRow : 0;
    @endphp
    @if($signed === true)
        <table class="bordered">
            <tbody>
                @foreach($parties as $k => $party)
                    @if($loop->index % $perRow === 0)
                    {{-- Ряд не разрывается между страницами: QR-код остаётся рядом с именем --}}
                    <tr style="page-break-inside: avoid">
                    @endif
                    <td style="padding: 10px; vertical-align: top; width: {{ 100 / $perRow }}%">
                        @if ($party->is_mediator === 0)
                            @if($doctype === 'contract')
                                <b>{{ $labels['party'] }}:</b>
                            @elseif($doctype === 'agreement')
                                {{-- По-казахски номер стоит перед словом: «1-Тарап» --}}
                                <b>@if(($lang ?? 'ru') === 'kk'){{$k + 1}}-{{ $labels['party'] }}@else{{ $labels['party'] }}-{{$k + 1}}@endif:</b>
                            @endif
                        @else
                            <b>{{ $labels['mediator'] }}:</b>
                        @endif
                        <br>
                        <br>
                        {{ $labels['name'] }}: <b>{{ $party->last_name }} {{ $party->first_name }} @if (isset($party->given_name)){{ $party->given_name }}@endif</b>
                        <br>
                        {{ $labels['iin'] }}: <b>{{ $party->iin }}</b>
                        <br>
                        <br>

                        @if(isset($party->data->attorney) && $party->data->attorney->includes === true && isset($party->data->attorney->person))
                        <b>{{ $labels['representative'] }}:</b>
                        <br>
                        {{ $labels['name'] }}: <b>{{ $party->data->attorney->person->last_name }} {{ $party->data->attorney->person->first_name }} @if (isset($party->data->attorney->person->given_name)){{ $party->data->attorney->person->given_name }}@endif</b>
                        <br>
                        {{ $labels['iin'] }}: <b>{{ $party->data->attorney->person->iin }}</b>
                        <br>
                        <br>
                        @endif

                        @if(isset($party->qr_text))
                            <img width="120" src="data:image/png;base64, {!! generateQr($party->qr_text, 500, 0) !!}">
                        @else
                            <b style="color: red">{{ $labels['not_signed'] }}</b>
                        @endif
                    </td>
                    @if($loop->last)
                        {{-- Неполный ряд — пустыми ячейками, иначе рамка таблицы рвётся --}}
                        @for($i = 0; $i < $emptyCells; $i++)
                            <td></td>
                        @endfor
                    @endif
                    @if($loop->last || $loop->iteration % $perRow === 0)
                    </tr>
                    @endif
                @endforeach
            </tbody>
        </table>
    @endif
    
    @if($document->status_type_id !== 11)
        <br>
        <br>
        <br>
        <table style="padding: 0px; margin: 0px">
            <tbody>
                <td>
                    <p>Бұл құжатқа E-Mediator жүйесі арқылы қол қойылды. Электрондық құжаттың түпнұсқасын көру үшін <a href="{{signedDocumentLink($document->uuid)}}"><u>мына сілтеме арқылы өтіңіз</u></a></p>
                    <p>Этот документ был подписан через систему E-Mediator. Для проверки подлинности документа <a href="{{signedDocumentLink($document->uuid)}}"><u>перейдите по данной ссылке</u></a></p>
                    <p>This document was signed through the E-Mediator system. To verify the authenticity of an electronic document, <a href="{{signedDocumentLink($document->uuid)}}"><u>click on the link</u></a></p>
                </td>
                <td style="padding-left: 20px">
                    <img width="120" src="data:image/png;base64, {!! generateQr(signedDocumentLink($document->uuid), 500, 0) !!}">
                </td>
            </tbody>
        </table>
    @endif