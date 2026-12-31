{{--
    Шапка документа на казахском языке: договор медиации и медиативное соглашение.
    Структура повторяет русскую шапку в header.blade.php; справочники (адреса,
    правовые формы, должности) берутся на казахском (lang_id = 1).
    Стороны нумеруются в казахском порядке: «1-Тарап», «2-Тарап».
--}}
@php
    $kkLangId = $lang_id ?? 1;
    $kkDate = $document->updated_at;
@endphp

@if($doctype === 'contract')
    <p style="text-align: center;"><b>МЕДИАЦИЯ РӘСІМІН ЖҮРГІЗУ ТУРАЛЫ<br>ШАРТ</b></p>
@else
    <p style="text-align: center;"><b>МЕДИАЦИЯ РӘСІМІН ЖҮРГІЗУ НӘТИЖЕЛЕРІ БОЙЫНША<br>КЕЛІСІМ</b></p>
@endif

<table width="100%" style="margin-bottom: 20px">
    <tr>
        @if(isset($parties[count($parties) - 1]->data->location->id))
        <td align="left"><b>{{ getLocation($parties[count($parties) - 1]->data->location->id, $kkLangId) }}</b></td>
        @endif
        <td align="right">
            <b>{{ $kkDate->format('Y') }} жылғы «{{ $kkDate->format('d') }}» {{ $kkDate->copy()->locale('kk')->translatedFormat('F') }}</b>
        </td>
    </tr>
</table>

<div style="margin-bottom: 0px">

    @foreach($parties as $key => $party)
        <p style="text-indent: 22px">
            @if ($party->is_mediator === 0)
                @if ($party->data->is_legal === true)
                    <b>{{ getShortLegalForm($party->data->legal_form_id, $kkLangId) }} "{{ $party->data->company_name }}"</b>, БСН:
                    <b>{{ $party->data->bin }}</b>, мекенжайы:
                    <b>{{ getFullLocation($party->data->company_location->id, $kkLangId) }}, @if($party->data->company_location->is_district === true && isset($party->data->company_location->village)) {{ $party->data->company_location->village }} к., @endif {{ $party->data->company_location->street }} к./ш.а., {{ $party->data->company_location->building }} ғимарат@if (isset($party->data->company_location->cabinet)), {{ $party->data->company_location->cabinet }} кабинет@endif</b>, атынан
                    <span style="text-transform: lowercase">{{ getOrganizationPost($party->data->post_type_id, $kkLangId) }}</span>
                @endif
                <b>{{ $party->last_name }} {{ $party->first_name }} @if (isset($party->given_name)){{ $party->given_name }}@endif</b>, ЖСН: <b>{{ $party->iin }}</b>,
                мекенжайы бойынша тұратын: <b>{{ getFullLocation($party->data->location->id, $kkLangId) }}, @if($party->data->location->is_district === true && isset($party->data->location->village)) {{ $party->data->location->village }} к., @endif
                {{ $party->data->location->street }} к./ш.а., {{ $party->data->location->house }} үй@if(isset($party->data->location->flat)), {{ $party->data->location->flat }} пәтер@endif</b>, @if(isset($party->data->attorney) && $party->data->attorney->includes === true && isset($party->data->attorney->person)) сондай-ақ оның мүддесін <b>{{ formatDate($party->data->attorney->date, 'd.m.Y') }} ж.</b> берілген № <b>{{ $party->data->attorney->num }}</b> сенімхат негізінде білдіретін <b>{{ $party->data->attorney->person->last_name }} {{ $party->data->attorney->person->first_name }} @if (isset($party->data->attorney->person->given_name)){{ $party->data->attorney->person->given_name }}@endif</b>, ЖСН: <b>{{ $party->data->attorney->person->iin }}</b>,
                мекенжайы бойынша тұратын: <b>{{ getFullLocation($party->data->attorney->person->data->location->id, $kkLangId) }}, @if($party->data->attorney->person->data->location->is_district === true && isset($party->data->attorney->person->data->location->village)) {{ $party->data->attorney->person->data->location->village }} к., @endif
                {{ $party->data->attorney->person->data->location->street }} к./ш.а., {{ $party->data->attorney->person->data->location->house }} үй@if(isset($party->data->attorney->person->data->location->flat)), {{ $party->data->attorney->person->data->location->flat }} пәтер@endif</b>, @endif бұдан әрі <b>"@if(count($parties) > 2){{$key + 1}}-@endifТарап"</b> деп аталатын @if($key > 0) екінші тараптан, @if($key === (count($parties) - 2))бірлесіп <b>"Тараптар"</b> деп аталатын,@else және @endif @else бір тараптан және @endif<br>
            @else
                @if($doctype === 'contract')
                    {{-- При одной стороне предыдущая фраза уже заканчивается на «және» --}}
                    @if(count($parties) > 2)сондай-ақ @endif<b>{{ associationName($party->mediator->association_name_full) }}</b> қоғамдық бірлестігінің кәсіби медиаторы <b>{{ $party->last_name }} {{ $party->first_name }} @if(isset($party->given_name)){{ $party->given_name }}@endif</b>, бұдан әрі <b>"Медиатор"</b> деп аталатын, <b>{{ formatDate($party->mediator->cert_date, 'd.m.Y') }} ж. № {{ $party->mediator->cert_num }}</b> Сертификат негізінде әрекет ететін, кәсіби медиаторлар тізіліміне енгізілген, төмендегілер туралы осы Шартты жасасты:
                @else
                    <b>{{ associationName($party->mediator->association_name_full) }}</b> қоғамдық бірлестігінің <b>{{ formatDate($party->mediator->cert_date, 'd.m.Y') }} ж. № {{ $party->mediator->cert_num }}</b> Сертификат негізінде әрекет ететін кәсіби медиаторы <b>{{ $party->last_name }} {{ $party->first_name }} @if(isset($party->given_name)){{ $party->given_name }}@endif</b> қатысуымен, төмендегілер туралы осы Келісімді жасасты:
                @endif
            @endif
        </p>
    @endforeach
</div>
