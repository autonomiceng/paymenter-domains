{{-- Adapted from Enom 444f31c search + client-script; MIT, Copyright (c) 2026 Autonomic Engineering. --}}
@php
    $state = $result['status'];
    $registration = !($result['transferPage'] ?? false);
    $replace ??= null;
    $instead ??= false;
    $current = $replace && $replace['name'] === $result['domain'];
    $orderable = in_array($state, ['available', 'transferable'], true);
    $choices = $registration && $state === 'available' && !$replace ? $result['facts']->years() : [];
    $formId = 'domains-order-'.$result['domain'];
    [$label, $tone] = match ($state) {
        'available' => ['Available', 'ok'], 'transferable' => $registration ? ['Taken', 'muted'] : ['Can transfer', 'ok'],
        'taken' => ['Taken', 'muted'], 'transfer_refused' => ['Can’t transfer', $result['refusalTone'] ?? 'muted'],
        'transfer_wait' => ['Wait to transfer', $result['refusalTone'] ?? 'warn'], 'transfer_unconfirmed' => ['Couldn’t check', 'muted'],
        'premium' => ['Premium name', 'muted'], 'held' => ['Not available', 'muted'],
        'busy' => ['Try again in a moment', 'warn'],
        'idle' => ['Checking', 'muted'], 'in_cart' => ['In your cart', 'ok'], default => ['Couldn’t check', $registration ? 'bad' : 'warn'],
    };
    $statusClass = 'domains-badge domains-status domains-tone-'.$tone;
    if (!$registration && in_array($state, ['error', 'transfer_unconfirmed'], true)) { $statusClass = 'domains-result-label'; }
    if ($state === 'idle') { $statusClass = 'domains-checking'; }
@endphp
<li class="domains-result {{ ($first ?? false) ? 'is-first' : '' }}" data-domains-result data-domain="{{ $result['domain'] }}" data-state="{{ $state }}">
    <div class="domains-result__name"><span>{{ $result['sld'] }}</span><wbr><span class="domains-tld">.{{ $result['tld'] }}</span>
        @if ($result['testEnvironment'] ?? false)
            @if ($registration)
                {{ \Paymenter\Extensions\Servers\Domains\Support\DemoData::label(false, true) }}
            @else
                <span class="domains-badge domains-tone-muted">Test</span>
            @endif
        @endif
    </div>
    <div class="domains-result__status"><span class="{{ $statusClass }}">{{ $label }}</span></div>
    @if ($registration && ($orderable || ($current && isset($result['price']))))
        @include('domains::partials.registration-terms')
    @else
        <div class="domains-result__price">{{ $state === 'premium' ? 'Not sold here' : '' }}</div>
    @endif
    <div class="domains-result__action">
        @if ($orderable)
            <form id="{{ $formId }}" method="POST" action="{{ route('domains.domains.order') }}">
                @include('domains::partials.form-key', ['keys' => ['order' => $result['key']], 'action' => 'order'])
                @if ($replace)<input type="hidden" name="replace" value="{{ $replace['id'] }}">@endif
                <input type="hidden" name="domain" value="{{ $result['domain'] }}">
                <input type="hidden" name="action" value="{{ $state === 'available' ? 'register' : 'transfer' }}">
                @if (count($choices) <= 1)<input type="hidden" name="term" value="{{ $result['term'] }}">@endif
                @if (!$registration)
                    <dl class="domains-term-rows">
                        <div><dt>Years</dt><dd>{{ \Paymenter\Extensions\Servers\Domains\Presentation\TermChoice::years((int) $result['term']) }}</dd></div>
                        <div><dt>Total</dt><dd class="domains-result__price"><strong>{{ $result['price'] }}</strong></dd></div>
                        <div><dt>Annual renewal</dt><dd>{{ $result['renew'] }}/yr</dd></div>
                    </dl>
                @endif
                @if ($replace)
                    <button type="submit" class="domains-btn domains-btn--secondary" aria-label="Use {{ $result['domain'] }}{{ $replace['name'] ? ' instead of '.$replace['name'] : '' }}">Use this domain</button>
                @elseif ($state === 'transferable')
                    <button type="submit" class="domains-btn domains-btn--secondary" aria-label="Transfer {{ $result['domain'] }} to us">Transfer</button>
                @elseif ($instead)
                    <button type="submit" class="domains-btn domains-btn--secondary">Add {{ $result['domain'] }} instead</button>
                @else
                    <button type="submit" class="domains-btn domains-btn--secondary" data-register-order aria-label="Add to cart, {{ $result['domain'] }}">Add to cart</button>
                @endif
            </form>
        @elseif ($state === 'in_cart' && !$current)
            <a class="domains-a domains-tap" href="{{ route('cart') }}">Go to cart</a>
        @elseif (in_array($state, ['error', 'busy', 'transfer_unconfirmed'], true))
            <button type="button" class="domains-btn domains-btn--secondary" data-domains-retry aria-label="Retry {{ $result['domain'] }}">Retry</button>
        @endif
    </div>
    <p class="domains-result__note domains-small domains-muted">{{ $result['message'] ?? '' }}@if ($result['register'] ?? false) <a class="domains-a" href="{{ route('domains.domains.search', ['name' => $result['domain']]) }}">Register this domain</a>@endif@if ($state === 'taken' && ($result['transferEnding'] ?? false)) Own it? <a class="domains-a" href="{{ route('domains.domains.transfer', ['name' => $result['sld'], 'tld' => $result['tld']]) }}">Transfer it here</a>@endif
        @if ($result['support'] ?? false)@php($support = \Paymenter\Extensions\Servers\Domains\Presentation\Missing::supportUrl())@if ($support) <a class="domains-a" href="{{ $support }}">Contact support</a>@endif @endif</p>
</li>
