{{-- MIT, Copyright (c) 2026 Autonomic Engineering. --}}
@if ($annual)
    @include('domains::admin.price-table', ['bands'=>[['rows'=>$annual]], 'caption'=>'One-year prices'])
@endif
@if ($longer)
    <details class="domains-price-terms">
        <summary>{{ \Paymenter\Extensions\Servers\Domains\Admin\Actions\SettingsActions::years(array_values($years)) }}
            @if ($changes) · {{ $changes }} {{ $changes === 1 ? 'change' : 'changes' }} @endif
            @if ($losses) · <span class="domains-price-loss">{{ $losses }} {{ $losses === 1 ? 'loss' : 'losses' }}</span> @endif
        </summary>
        @foreach ($longer as $action=>$items)
            @include('domains::admin.price-table', ['bands'=>[['rows'=>$items]], 'caption'=>$action, 'termLabel'=>$action, 'compare'=>$changes>0])
        @endforeach
    </details>
@endif
