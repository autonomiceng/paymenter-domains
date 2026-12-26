{{-- MIT, Copyright (c) 2026 Autonomic Engineering. The name under another TLD: a card for one the customer can buy or has in the cart. Only
     its button adds it, or puts it in the replaced line's place, for the years chosen beside it. A registered one takes no card: it holds
     what the line under the cards says about it (storefront.registered). Until its check returns, the card is an empty placeholder. --}}
@use('Paymenter\Extensions\Servers\Domains\Presentation\TermChoice')
@php
    $facts = $result['facts'] ?? null;
    $term = (int) ($result['term'] ?? 0);
    $inCart = $result['status'] === 'in_cart';
    $available = $result['status'] === 'available' && isset($facts->totals[$term], $result['key']);
    $lines = match (true) {
        isset($result['paid']) => [$term => TermChoice::paid($result['paid'], $facts)],
        $available, $inCart && isset($facts->totals[$term]) => TermChoice::lines($facts),
        default => [],
    };
    $verb = ($replace ?? null) ? 'Replace' : 'Add to cart';
    $order = 'domains-order-'.$result['domain'];
    $price = 'domains-term-'.$result['domain'].'-total';
    // The button is named by its action; its price, years and Test tag are read after it.
    $tag = 'domains-tile-'.str_replace('.', '-', $result['domain']).'-test';
    $test = \Paymenter\Extensions\Servers\Domains\Storefront\Storefront::tagged($result, $testEnvironment ?? false);
@endphp
<li class="domains-tile" data-domains-result data-register-tile @if (isset($result['term'])) data-term="{{ $result['term'] }}" @endif data-domain="{{ $result['domain'] }}" data-state="{{ $result['status'] }}" @if ($result['status'] === 'taken' || ($spare ?? false)) hidden @elseif (!$available && !$inCart) aria-hidden="true" @endif>
@if ($available || $inCart)
    <div class="domains-tile__box">
        <div class="domains-tile__name"><span>{{ $result['sld'] }}</span><wbr><span class="domains-tld">.{{ $result['tld'] }}</span>
            @if ($test)<span id="{{ $tag }}">{{ \Paymenter\Extensions\Servers\Domains\Support\DemoData::label(false, true) }}</span>@endif</div>
        <div class="domains-tile__foot">
            <div class="domains-tile__price">@if ($lines)@include('domains::storefront.term-price', ['id' => $price, 'lead' => ($result['action'] ?? null) === 'transfer' ? 'adds' : '',
                'select' => $available ? ['id' => 'domains-term-'.$result['domain'], 'domain' => $result['domain'], 'form' => $order] : null])@endif</div>
            @if ($available)
                <form id="{{ $order }}" method="POST" action="{{ route('domains.domains.order') }}">
                    @include('domains::storefront.order-fields')
                    <button type="submit" class="domains-tile__add" aria-label="{{ $verb }}{{ ($replace ?? null) ? ' '.($replace['name'] ?? 'domain').' with ' : ', ' }}{{ $result['domain'] }}" aria-describedby="{{ $price }}{{ $test ? ' '.$tag : '' }}">{{ $verb }}</button>
                </form>
            @else
                <div class="domains-tile__in">
                    <span class="domains-badge domains-status domains-tone-ok">In cart</span>
                    @unless ($replace ?? null)
                        <form method="POST" action="{{ route('domains.domains.remove') }}" data-register-remove>
                            @csrf
                            <input type="hidden" name="domain" value="{{ $result['domain'] }}">
                            <button type="submit" class="domains-tile__remove" aria-label="Remove {{ $result['domain'] }} from the cart">Remove</button>
                        </form>
                    @endunless
                </div>
            @endif
        </div>
    </div>
@elseif ($result['status'] === 'taken')
    <span data-registered-one>{{ $result['domain'] }} is already registered.@if (isset($result['transfer'])) @include('domains::storefront.yours')@endif</span>
    @if (isset($result['transfer']))<a class="domains-a" href="{{ route('domains.domains.transfer', ['name' => $result['sld'], 'tld' => $result['tld']]) }}" data-registered-link>.{{ $result['tld'] }}</a>@endif
@endif
</li>
