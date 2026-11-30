{{-- MIT, Copyright (c) 2026 Autonomic Engineering. --}}
<p class="domains-endings" aria-label="First-year prices">
    @foreach ($endings as $ending)
        @if ($ending['price'] !== null)
            @php($renewal = $ending['renew'] ?? null)
            <span><b class="domains-mono">.{{ $ending['tld'] }}</b>
                @if ($ending['price'] === $renewal)
                    {{ $renewal }} every year
                @else
                    {{ $ending['price'] }} first year{{ $renewal ? ', then '.$renewal.' every year' : '' }}
                @endif
            </span>
        @endif
    @endforeach
</p>
