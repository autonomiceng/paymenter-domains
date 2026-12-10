{{-- MIT, Copyright (c) 2026 Autonomic Engineering. --}}
@if (isset($row['transfer']))
    {{ $row['transfer'] }}
@elseif ($row['transfersOn'] ?? false)
    @if (\Illuminate\Support\Facades\Route::has('domains.domains.transfer'))
        <a class="domains-a" href="{{ route('domains.domains.transfer', ['tld' => $row['tld']]) }}">By request</a>
    @else
        By request
    @endif
@else
    <span data-not-for-sale><span aria-hidden="true">—</span><span class="domains-sr">Not offered</span></span>
@endif
