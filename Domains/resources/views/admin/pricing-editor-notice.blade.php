{{-- MIT, Copyright (c) 2026 Autonomic Engineering. --}}
<div role="status">
<x-filament::section>
    <div class="fi-prose">
        <p>{{ \Paymenter\Extensions\Servers\Domains\Admin\Support\HelpHint::beside('<strong>Domain prices are set in TLDs & pricing</strong>', 'A price change here is not saved. '.$fix, 'About price changes') }}</p>
        @if ($status)
            <p>@foreach ($status as $action => $available)@unless ($loop->first)<br>@endunless<strong>{{ $action }}: {{ $available ? 'For sale' : 'Not for sale' }}</strong>@endforeach</p>
            @if (! ($status['Registration'] ?? true))
                <p>{{ $recovery ?? $fix }}</p>
            @endif
        @endif
    </div>
</x-filament::section>
</div>
