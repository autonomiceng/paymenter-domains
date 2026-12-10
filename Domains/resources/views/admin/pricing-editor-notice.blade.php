{{-- MIT, Copyright (c) 2026 Autonomic Engineering. --}}
@php
    $canEditPrices = \Paymenter\Extensions\Servers\Domains\Admin\Support\PricingEditorNotice::canEditPrices();
    $fix = $canEditPrices
        ? 'To fix it, open this TLD in TLDs & pricing, open Edit prices and save.'
        : 'Ask a staff member who can edit domain pricing to open this TLD in TLDs & pricing, open Edit prices and save.';
    $help = 'A price change here is not saved. '.$fix;
@endphp
<div role="status">
<x-filament::section>
    <div class="fi-prose">
        <p>{{ \Paymenter\Extensions\Servers\Domains\Admin\Support\HelpHint::beside('<strong>Domain prices are set in TLDs & pricing</strong>', $help, 'About price changes') }}</p>
        @if ($status)
            <p>@foreach ($status as $action => $available)@unless ($loop->first)<br>@endunless<strong>{{ $action }}: {{ $available ? 'For sale' : 'Not for sale' }}</strong>@endforeach</p>
            @if (! ($status['Registration'] ?? true))
                <p>{{ $recovery ?? $fix }}</p>
            @endif
        @endif
    </div>
</x-filament::section>
</div>
