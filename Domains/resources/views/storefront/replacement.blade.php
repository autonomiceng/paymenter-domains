{{-- MIT, Copyright (c) 2026 Autonomic Engineering. Both a typed name and suggested endings use the same replacement form. --}}
@use('Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay')
@php
    $facts = $result['facts'];
    $term = $result['term'];
    $id = 'domains-replace-'.$result['domain'];
    $test = \Paymenter\Extensions\Servers\Domains\Storefront\Storefront::tagged($result, $testEnvironment ?? false);
    $current = isset($replace['compare']) && $replace['facts']->currency === $facts->currency ? $replace['compare'] : null;
@endphp
<li class="domains-replacement" data-domains-result data-domain="{{ $result['domain'] }}" data-state="available" @if ($tile ?? false) data-register-tile @endif>
    <span class="domains-mono">{{ $result['domain'] }}@if ($test)<span id="{{ $id }}-test">{{ \Paymenter\Extensions\Servers\Domains\Support\DemoData::label(false, true) }}</span>@endif</span>
    <div id="{{ $id }}-price" class="domains-replace-quote">
        <div class="domains-replace-price">
            @include('domains::storefront.saving', ['saving' => $facts->registrationSaving(), 'currency' => $facts->currency])
            @foreach ($facts->totals as $years => $total)
                <span data-replace-quote="{{ $years }}" data-cents="{{ $total }}" @if ($years !== $term) hidden @endif>
                    <strong @if ($term === $years) data-register-total @endif>{{ MoneyDisplay::charge($total, $facts->currency) }}</strong>
                    <span class="domains-sr">{{ \Paymenter\Extensions\Servers\Domains\Presentation\TermChoice::years($years) }}</span>
                    @if ($current !== null && $total !== $current)
                        <small>{{ $total > $current ? '+' : '−' }}{{ MoneyDisplay::charge(abs($total - $current), $facts->currency) }} today</small>
                    @endif
                </span>
            @endforeach
            <small data-replace-unavailable hidden>Unavailable</small>
        </div>
        @include('domains::storefront.renewal')
    </div>
    <form method="POST" action="{{ route('domains.domains.order') }}">
        @include('domains::partials.form-key', ['keys' => ['order' => $result['key']], 'action' => 'order'])
        <input type="hidden" name="replace" value="{{ $replace['id'] }}">
        <input type="hidden" name="domain" value="{{ $result['domain'] }}">
        <input type="hidden" name="action" value="register">
        <input type="hidden" name="term" value="{{ $term }}">
        <input type="hidden" name="quoted_total" value="{{ $facts->totals[$term] }}">
        <button type="submit" class="domains-btn domains-btn--secondary"
            aria-label="Replace {{ $replace['name'] ?? 'domain' }} with {{ $result['domain'] }}"
            aria-describedby="{{ $id }}-price{{ $test ? ' '.$id.'-test' : '' }}">Replace</button>
    </form>
</li>
