{{-- Adapted from Enom 444f31c search + client-script; MIT, Copyright (c) 2026 Autonomic Engineering. --}}
@use('Paymenter\Extensions\Servers\Domains\Presentation\TermChoice')
@if ($tile ?? false)
@include('domains::storefront.result-tile')
@else
{{-- The card a search answers with. `asked`: the typed name can't be registered and another name has the card, so it takes one small line. --}}
@php
    $state = $result['status'];
    $registration = !($result['transferPage'] ?? false);
    $replace ??= null;
    $instead ??= false;
    $asked ??= false;
    $current = $replace && $replace['name'] === $result['domain'];
    $orderable = !$asked && in_array($state, ['available', 'transferable'], true);
    $lines = match (true) {
        isset($result['paid']) => [$result['term'] => ['total' => $result['paid'], 'cents' => null, 'saving' => null, 'then' => TermChoice::renewal($result['facts'])]],
        $orderable && $state === 'available', $state === 'in_cart' && isset($result['facts']) => TermChoice::lines($result['facts']),
        $orderable => [$result['term'] => ['total' => $result['price'], 'cents' => $result['cents'] ?? null, 'saving' => null, 'then' => null]],
        default => [],
    };
    $formId = 'domains-order-'.$result['domain'];
    [$label, $tone] = match ($state) {
        'available' => ['Available', 'ok'], 'transferable' => $registration ? ['Taken', 'off'] : ['Can transfer', 'ok'],
        'transfer_quote' => ['By request', 'off'],
        'taken' => ['Taken', 'off'], 'transfer_refused' => ['Can’t transfer', $result['refusalTone'] ?? 'off'],
        'transfer_wait' => ['Wait to transfer', $result['refusalTone'] ?? 'warn'], 'transfer_unconfirmed' => ['Couldn’t check', 'off'],
        'premium' => ['Premium name', 'off'], 'held' => ['Not available', 'off'],
        'busy' => [$registration ? 'Try again in a moment' : '', 'warn'],
        'idle' => ['Checking', 'off'], 'in_cart' => ['In your cart', 'ok'], 'in_account' => ['In your account', 'ok'], default => ['Couldn’t check', $registration ? 'err' : 'warn'],
    };
    $statusClass = 'domains-badge domains-status domains-tone-'.$tone;
    if (!$registration && in_array($state, ['error', 'transfer_unconfirmed'], true)) { $statusClass = 'domains-result-label'; }
    if ($state === 'idle') { $statusClass = 'domains-checking'; }
@endphp
<li class="domains-result {{ $asked ? 'is-asked' : '' }}" data-domains-result data-domain="{{ $result['domain'] }}" data-state="{{ $state }}" @if ($result['locked'] ?? false) data-locked @endif @if ($state === 'idle' && isset($result['term'])) data-term="{{ $result['term'] }}" @endif>
    <div class="domains-result__what">
        <div class="domains-result__name"><span>{{ $result['sld'] }}</span><wbr><span class="domains-tld">.{{ $result['tld'] }}</span>
            @if (\Paymenter\Extensions\Servers\Domains\Storefront\Storefront::tagged($result, $testEnvironment ?? false))
                @if ($registration)
                    {{ \Paymenter\Extensions\Servers\Domains\Support\DemoData::label(false, true) }}
                @else
                    <span class="domains-badge domains-tone-off">Test</span>
                @endif
            @endif
        </div>
        <div class="domains-result__status">@if ($label !== '')<span class="{{ $statusClass }}">{{ $label }}</span>@endif</div>
        <p class="domains-result__note domains-small domains-muted">{{ $result['message'] ?? match (true) { $state === 'premium' => 'Not sold here', $state === 'busy' && !$registration => 'Couldn’t check whether this domain can be transferred. Try again shortly.', default => '' } }}@if ($result['register'] ?? false) <a class="domains-a" href="{{ route('domains.domains.search', ['name' => $result['domain']]) }}">Register this domain</a>@endif@if (($state === 'taken' && ($result['transferEnding'] ?? false)) || ($asked && $state === 'transferable')) Own it? <a class="domains-a" href="{{ route('domains.domains.transfer', ['name' => $result['sld'], 'tld' => $result['tld']]) }}">Transfer it here</a>@endif
@if ($result['support'] ?? false)@php($support = \Paymenter\Extensions\Servers\Domains\Presentation\Missing::supportUrl())@if ($support) <a class="domains-a" href="{{ $support }}">Contact support</a>@endif @endif</p>
    </div>
    <div class="domains-result__buy">
        <div class="domains-result__price">@if ($lines)@include('domains::storefront.term-price', ['term' => (int) $result['term'], 'id' => 'domains-term-'.$result['domain'].'-total',
            'lead' => $state === 'transferable' || ($result['action'] ?? null) === 'transfer' ? 'adds' : 'for', 'select' => $orderable ? ['id' => 'domains-term-'.$result['domain'], 'domain' => $result['domain'], 'form' => $formId] : null])@endif</div>
        <div class="domains-result__action">
            @if ($orderable)
                <form id="{{ $formId }}" method="POST" action="{{ route('domains.domains.order') }}">
                    @include('domains::partials.form-key', ['keys' => ['order' => $result['key']], 'action' => 'order'])
                    @if ($replace)<input type="hidden" name="replace" value="{{ $replace['id'] }}">@endif
                    <input type="hidden" name="domain" value="{{ $result['domain'] }}">
                    <input type="hidden" name="action" value="{{ $state === 'available' ? 'register' : 'transfer' }}">
                    @if (count($lines) === 1)<input type="hidden" name="term" value="{{ $result['term'] }}">@endif
                    <input type="hidden" name="quoted_total" value="{{ $lines[$result['term']]['cents'] }}">
                    @if ($replace)
                        <button type="submit" class="domains-btn domains-btn--primary" data-register-order aria-label="Replace {{ $replace['name'] ?? 'domain' }} with {{ $state === 'transferable' ? 'a transfer of ' : '' }}{{ $result['domain'] }}">Replace {{ $replace['name'] ?? 'domain' }}</button>
                    @elseif ($state === 'transferable')
                        <button type="submit" class="domains-btn domains-btn--primary" aria-label="Transfer {{ $result['domain'] }} to us">Transfer</button>
                    @elseif ($instead)
                        <button type="submit" class="domains-btn domains-btn--primary" data-register-order>Add {{ $result['domain'] }}</button>
                    @else
                        <button type="submit" class="domains-btn domains-btn--primary" data-register-order aria-label="Add to cart, {{ $result['domain'] }}">Add to cart</button>
                    @endif
                </form>
            @elseif ($state === 'transfer_quote')
                @include('domains::storefront.transfer-support', ['class' => 'domains-a domains-a--alone domains-tap'])
            @elseif ($state === 'in_account')
                <a class="domains-a domains-a--alone domains-tap" href="{{ $result['url'] }}">Go to domain</a>
            @elseif ($state === 'in_cart' && !$current)
                {{-- A host theme may offer what goes with the domain here, such as its hosting plans. --}}
                @if (view()->exists('components.domain-in-cart'))<x-dynamic-component component="domain-in-cart" :domain="$result['domain']" />@endif
                <a class="domains-a domains-a--alone domains-tap" href="{{ route('cart') }}">Go to cart</a>
            @elseif (in_array($state, ['error', 'busy', 'transfer_unconfirmed'], true))
                <button type="button" class="domains-btn domains-btn--secondary" data-domains-retry aria-label="Retry {{ $result['domain'] }}">Retry</button>
            @endif
        </div>
    </div>
</li>
@endif
