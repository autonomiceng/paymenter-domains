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
    // The button is named by its action, shown under the name; its price, term and Test tag are read after it.
    $id = 'domains-tile-'.str_replace('.', '-', $result['domain']);
    $test = \Paymenter\Extensions\Servers\Domains\Services\Storefront::tagged($result, $testEnvironment ?? false);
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
        <button type="submit" class="domains-tile__add" aria-label="{{ $name }}" aria-describedby="{{ $id }}-price{{ $test ? ' '.$id.'-test' : '' }}">
            <span class="domains-tile__name"><span>{{ $result['sld'] }}</span><wbr><span class="domains-tld">.{{ $result['tld'] }}</span>
                @if ($test)<span id="{{ $id }}-test">{{ \Paymenter\Extensions\Servers\Domains\Support\DemoData::label(false, true) }}</span>@endif</span>
            <span class="domains-tile__verb">{{ $replace || ($instead ?? false) ? $name : 'Add to cart' }}</span>
            <span class="domains-tile__price" id="{{ $id }}-price">
                <span>@include('domains::storefront.saving', ['saving' => $facts->registrationSaving(), 'currency' => $facts->currency])
                    <strong>{{ MoneyDisplay::charge($facts->totals[$term], $facts->currency) }}</strong></span>
                <small>{{ TermChoice::years($term) }}</small>
            </span>
        </button>
    </form>
@endif
</li>
