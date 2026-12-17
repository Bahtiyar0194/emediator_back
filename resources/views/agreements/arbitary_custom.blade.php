
@extends('layouts.layout')

@section('document')
    @if(\App\Support\PointHtml::isFree($data))
        <div class="free-text">{!! \App\Support\PointHtml::forFreeText($data[0]->content) !!}</div>
    @else
    <ol style="padding-left: 0px">
        <x-point-item :points="$data" />
    </ol>
    @endif
@endsection
