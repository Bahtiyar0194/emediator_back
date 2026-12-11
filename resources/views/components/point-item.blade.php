@foreach($points as $point)
    <li>
        {{-- Первый абзац развёрнут — иначе номер пункта остаётся на отдельной строке --}}
        {!! preg_replace(
            '/<table[^>]*>/is',
            '<table class="bordered" style="margin-top: 10px">',
            \App\Support\PointHtml::forListItem($point->content)
        ) !!}

        @if(!empty($point->children))
            <ol>
                <x-point-item :points="$point->children" />
            </ol>
        @endif
    </li>
@endforeach