@extends('layouts.layout')
    @section('document')
    {{--
        Пункты договора редактируются пользователем (дерево {content, children}).
        Типовой текст — в mediation_contract_typical_points
        (database/seeders/MediationContractTypicalPointsSeeder.php).
        Суммы {prepayment} и {award} подставляет AgreementService::fill_contract_placeholders().
    --}}
    <ol class="main-ol">
        <x-point-item :points="$points" />
    </ol>
@endsection
