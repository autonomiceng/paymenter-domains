{{-- MIT, Copyright (c) 2026 Autonomic Engineering. --}}
<div role="status">
<x-filament::section>
    <div class="domains-panel-row" data-domains-row="notice"><div class="domains-panel-row-v">Domain prices are set in TLDs & pricing.@unless ($open) {{ $fix }}@endunless</div><div class="domains-panel-row-a">{!! $open !!}</div></div>
    @foreach ($status as $action => $available)
        <div class="domains-panel-row"><div class="domains-panel-row-k">{{ $action }}</div><div class="domains-panel-row-v">{{ \Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Value::state($available ? \Paymenter\Extensions\Servers\Domains\Presentation\State::ForSale : \Paymenter\Extensions\Servers\Domains\Presentation\State::NotForSale, \Paymenter\Extensions\Servers\Domains\Presentation\Reader::Staff, $action === 'Registration' && ! $available ? ($recovery ?? $fix) : null) }}</div></div>
    @endforeach
</x-filament::section>
</div>
