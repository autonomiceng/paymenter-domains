{{-- MIT, Copyright (c) 2026 Autonomic Engineering. A suggested name: only an available one shows, and choosing it adds its shortest term.
     Until its check returns, the tile is an empty placeholder in its own place, so the grid never reorders. --}}
@use('Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay')
@use('Paymenter\Extensions\Servers\Domains\Presentation\TermChoice')
@php
    $facts = $result['facts'] ?? null;
    $term = (int) ($result['term'] ?? 0);
    $shown = $result['status'] === 'available' && isset($facts->totals[$term], $result['key']);
    $replace ??= null;
    $name = match (true) {
        $replace !== null => 'Use '.$result['domain'].($replace['name'] ? ' instead of '.$replace['name'] : ''),
        $instead ?? false => 'Add '.$result['domain'].' instead',
        default => 'Add to cart, '.$result['domain'],
    };
@endphp
<li class="domains-tile" data-domains-result data-register-tile data-domain="{{ $result['domain'] }}" data-state="{{ $result['status'] }}" @unless ($shown) aria-hidden="true" @endunless>
@if ($shown)
    <form method="POST" action="{{ route('domains.domains.order') }}">
        @include('domains::partials.form-key', ['keys' => ['order' => $result['key']], 'action' => 'order'])
        @if ($replace)<input type="hidden" name="replace" value="{{ $replace['id'] }}">@endif
        <input type="hidden" name="domain" value="{{ $result['domain'] }}">
        <input type="hidden" name="action" value="register">
        <input type="hidden" name="term" value="{{ $term }}">
        <input type="hidden" name="quoted_total" value="{{ $facts->totals[$term] }}">
        <button type="submit" class="domains-tile__add" aria-label="{{ $name }}">
            <span class="domains-tile__name"><span>{{ $result['sld'] }}</span><wbr><span class="domains-tld">.{{ $result['tld'] }}</span>
                {{ \Paymenter\Extensions\Servers\Domains\Support\DemoData::label(false, $result['testEnvironment'] ?? false) }}</span>
            <span class="domains-tile__price"><strong>{{ MoneyDisplay::charge($facts->totals[$term]) }}</strong>
                <small>{{ $term > 1 ? TermChoice::years($term).', ' : '' }}renews {{ MoneyDisplay::charge($facts->renewal) }}/yr</small></span>
        </button>
    </form>
@endif
</li>
