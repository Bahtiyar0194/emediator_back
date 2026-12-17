@extends('layouts.layout')
    @section('document')
    {{--
        Пункты договора редактируются пользователем (дерево {content, children}).
        Типовой текст — в mediation_contract_typical_points
        (database/seeders/MediationContractTypicalPointsSeeder.php).
        Суммы {prepayment} и {award} подставляет AgreementService::fill_contract_placeholders() —
        только в старых договорах; в новых медиатор пишет суммы прямо в тексте.
    --}}
    @if(\App\Support\PointHtml::isFree($points))
        <div class="free-text">{!! \App\Support\PointHtml::forFreeText($points[0]->content) !!}</div>
    @else
    <ol class="main-ol">
        <x-point-item :points="$points" />
    </ol>
    @endif
@endsection
