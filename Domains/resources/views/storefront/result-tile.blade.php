{{-- MIT, Copyright (c) 2026 Autonomic Engineering. The name under another TLD. An available one is a button that adds it, or puts it in
     the replaced line's place, for the term it shows. A registered one and one in the cart only say so. Until its check returns, the tile is
     an empty placeholder in its own place, so the grid never reorders. --}}
@use('Paymenter\Extensions\Servers\Domains\Presentation\TermChoice')
@php
    $facts = $result['facts'] ?? null;
    $term = (int) ($result['term'] ?? 0);
    $available = $result['status'] === 'available' && isset($facts->totals[$term], $result['key']);
    $said = ['taken' => ['Already registered', 'off'], 'in_cart' => ['In your cart', 'ok']][$result['status']] ?? null;
    $verb = ($replace ?? null) ? 'Replace' : 'Add to cart';
    // The button is named by its action, shown under the name; its price, term and Test tag are read after it.
    $id = 'domains-tile-'.str_replace('.', '-', $result['domain']);
    $test = \Paymenter\Extensions\Servers\Domains\Storefront\Storefront::tagged($result, $testEnvironment ?? false);
@endphp
<li class="domains-tile" data-domains-result data-register-tile @if (isset($result['term'])) data-term="{{ $result['term'] }}" @endif data-domain="{{ $result['domain'] }}" data-state="{{ $result['status'] }}" @unless ($available || $said) aria-hidden="true" @endunless>
@if ($available)
    @php($line = TermChoice::lines($facts)[$term])
    <form method="POST" action="{{ route('domains.domains.order') }}">
        @include('domains::partials.form-key', ['keys' => ['order' => $result['key']], 'action' => 'order'])
        @if ($replace ?? null)<input type="hidden" name="replace" value="{{ $replace['id'] }}">@endif
        <input type="hidden" name="domain" value="{{ $result['domain'] }}">
        <input type="hidden" name="action" value="register">
        <input type="hidden" name="term" value="{{ $term }}">
        <input type="hidden" name="quoted_total" value="{{ $line['cents'] }}">
        <button type="submit" class="domains-tile__box" aria-label="{{ $verb }}{{ ($replace ?? null) ? ' '.($replace['name'] ?? 'domain').' with ' : ', ' }}{{ $result['domain'] }}" aria-describedby="{{ $id }}-price{{ $test ? ' '.$id.'-test' : '' }}">
            <span class="domains-tile__name"><span>{{ $result['sld'] }}</span><wbr><span class="domains-tld">.{{ $result['tld'] }}</span>
                @if ($test)<span id="{{ $id }}-test">{{ \Paymenter\Extensions\Servers\Domains\Support\DemoData::label(false, true) }}</span>@endif</span>
            <span class="domains-tile__verb">{{ $verb }}</span>
            <span class="domains-tile__price" id="{{ $id }}-price">
                @include('domains::storefront.saving', ['saving' => $line['saving']])
                <strong>{{ $line['total'] }}</strong>
                <small>{{ TermChoice::years($term) }}</small>
                @include('domains::storefront.renewal', ['then' => $line['then']])
            </span>
        </button>
    </form>
@elseif ($said)
    <div class="domains-tile__box">
        <span class="domains-tile__name"><span>{{ $result['sld'] }}</span><wbr><span class="domains-tld">.{{ $result['tld'] }}</span></span>
        <span class="domains-badge domains-status domains-tone-{{ $said[1] }}">{{ $said[0] }}</span>
    </div>
@endif
</li>
