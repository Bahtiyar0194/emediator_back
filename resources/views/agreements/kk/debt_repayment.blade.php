@extends('layouts.mediation.agreement')

{{-- Казахская версия agreements/debt_repayment.blade.php --}}
@section('agreement_content')
@php
    $debtAmount = (int) str_replace(' ', '', $data->amount_of_debt);
    $monthlyAmount = $debtAmount / $data->repayment_period;
    $repaymentEnd = addMonths($data->repayment_start_date, $data->repayment_period);
@endphp
<li>
    @if ($data->basis_for_issuing_loan == 'receipt')
        <b>{{ formatDate($data->receipt_date, 'd.m.Y') }} ж.</b> қолхатқа
    @elseif($data->basis_for_issuing_loan == 'contract')
        <b>{{ formatDate($data->contract_date, 'd.m.Y') }} ж. №{{ $data->contract_num }}</b> қарыз шартына
    @endif сәйкес 1-Тараптың 2-Тарап алдындағы берешегі <b>{{ number_format($debtAmount, 0, '.', ' ') }}
        ({{ numStr($debtAmount, 'kk') }}) теңге</b> құрайды.
</li>
<li>
    Тараптар медиация рәсімінде өздері ұсынған ақпараттың толық және дұрыс болғанын растайды. Егер Тараптардың бірі
    қасақана дұрыс емес мәліметтер көрсетсе, онда осы Тарап ұсынылған дұрыс емес ақпарат бойынша туындаған салдар үшін
    толық жауапты болады.
</li>
<li>
    1-Тарап осы келісімнің 1-тармағында көрсетілген 2-Тарап алдындағы берешекті мынадай тәртіппен өтеуге міндеттенеді:
    <b>{{ formatDate($data->repayment_start_date, 'Y') }} жылғы
    {{ monthFromAblative($data->repayment_start_date, 'Y-m-d', 'kk') }} бастап
    {{ formatDate($repaymentEnd, 'd.m.Y') }} ж. дейін ай сайын әр айдың
    {{ formatDate($data->repayment_start_date, 'd') }}-күні
    {{ number_format($monthlyAmount, 0, '.', ' ') }} ({{ numStr($monthlyAmount, 'kk') }}) теңге сомасында
    2-Тарапқа тиесілі деректемелер бойынша қолма-қол ақшасыз аудару арқылы: ЖСК: {{ $data->iik }},
    БСК: {{ $data->bik }}, {{ getBankName($data->bank_id, 1) }}</b>.
</li>
<li>1-Тарап осы Келісімнің 3-тармағында көрсетілген өз міндеттемелерін белгіленген мерзімде орындамаған немесе ішінара
    орындамаған жағдайда, 2-Тарап сотқа тиісті өтініш беру арқылы берешектің бүкіл сомасын өндіріп алу жолымен
    мәжбүрлеп орындату үшін 2-Тарапқа атқару парағы беріледі.</li>
@endsection
