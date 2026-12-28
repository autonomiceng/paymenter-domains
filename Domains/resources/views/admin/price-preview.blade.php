{{-- MIT, Copyright (c) 2026 Autonomic Engineering. --}}
@if ($annual)
    @include('domains::admin.price-table', ['bands'=>[['rows'=>$annual]], 'caption'=>'One-year prices'])
@endif
@if ($longer)
    <details class="domains-price-terms">
        <summary>2 to 10 years @if ($changes) · {{ $changes }} {{ $changes === 1 ? 'price changes' : 'prices change' }} @endif</summary>
        @foreach ($longer as $action=>$items)
            @include('domains::admin.price-table', ['bands'=>[['rows'=>$items]], 'caption'=>$action, 'termLabel'=>$action, 'compare'=>$changes>0])
        @endforeach
    </details>
@endif
