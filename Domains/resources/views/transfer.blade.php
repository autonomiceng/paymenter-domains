{{-- Enom 444f31c transfer view; MIT, Copyright (c) 2026 Autonomic Engineering. --}}
@use('Paymenter\Extensions\Servers\Domains\Storefront\Storefront')
@use('Paymenter\Extensions\Servers\Domains\Support\DemoData')
@component('layouts.app', ['title' => ($online ?? $endings) ? 'Transfer - Get a domain' : 'Transfer a domain', 'sidebar' => auth()->check(), 'spa' => false])
<div class="container mt-14"><div class="domains">
@include('domains::partials.styles')
@include('domains::partials.test-banner', ['test' => $testEnvironment])
@php
    $online ??= $endings;
    $rows ??= $endings;
    $quote ??= false;
    $desk = \Paymenter\Extensions\Servers\Domains\Presentation\Missing::supportUrl();
@endphp
@if ($online)
    @include('domains::partials.store-head', ['title' => 'Get a domain', 'tabs' => 'transfer'])
@else
    @include('domains::partials.store-head', ['title' => 'Transfer a domain'])
@endif
@include('domains::partials.notices', ['fieldKeys' => ['domain'], 'summary' => false])
@if (!$online || $quote)
<div class="domains-notice domains-transfer-request" role="status">
    <span class="domains-notice__mark domains-status domains-tone-off" aria-hidden="true"></span>
    <div class="domains-notice__tx">
        @if (!$online && $error)
            <p>{{ $error }}</p>
            @if ($desk)<a class="domains-a domains-a--alone domains-tap" href="{{ $desk }}">Contact support</a>@endif
        @elseif ($quote && $desk)
            <p><strong>{{ $sld !== null ? $sld.'.'.$preferred : 'Transfers by request' }}</strong></p>
            <p>{{ \Paymenter\Extensions\Servers\Domains\Presentation\TransferWay::QUOTE_NOTE }}</p>
            @include('domains::storefront.transfer-support', ['class' => 'domains-btn domains-btn--primary'])
        @else
            <p>Transfers aren’t available right now.</p>
        @endif
        @if (!$online && collect($rows)->contains(fn ($row) => (bool) $row['terms']))
            <p><a class="domains-a domains-a--alone domains-tap" href="{{ route('domains.domains.search') }}">Register a new domain instead</a></p>
        @endif
    </div>
</div>
@endif
@if ($online)
@php($selected = collect($endings)->firstWhere('tld', $preferred))
<form method="GET" action="{{ route('domains.domains.transfer') }}" role="search">
<div class="domains-searchbar">
<label for="domains-transfer-name" class="domains-sr">Domain name</label>
<input id="domains-transfer-name" name="name" type="text" value="{{ $error ? $name : ($sld ?? $name) }}" placeholder="yourbusiness" autocomplete="off" autocapitalize="none" spellcheck="false" maxlength="253" required data-missing="Enter a domain name." pattern=".*\S.*" @if ($error) aria-invalid="true" aria-describedby="domains-transfer-error" @endif>
<label for="domains-transfer-tld" class="domains-sr">TLD</label>
<select id="domains-transfer-tld" name="tld" class="domains-input" aria-describedby="domains-transfer-price">
    @foreach ($endings as $ending)
        <option value="{{ $ending['tld'] }}" data-transfer="{{ $ending['transfer'] ?? 'By request' }}"
            @if (Storefront::tagged($ending, $testEnvironment)) data-test @endif
            @selected($ending['tld'] === $preferred)>.{{ $ending['tld'] }}</option>
    @endforeach
</select>
<button type="submit" class="domains-btn {{ $quote || $results ? 'domains-btn--secondary' : 'domains-btn--primary' }}">Check</button></div>
@if ($error)<p id="domains-transfer-error" class="domains-error" role="alert">{{ $error }}</p>@endif
<div class="domains-endings domains-row">
    <output for="domains-transfer-tld" id="domains-transfer-price">
        <bdi class="domains-mono">.{{ $preferred }}</bdi>
        @if ($testEnvironment === 'some')
            <span data-test-tag @if (!Storefront::tagged($selected, $testEnvironment)) hidden @endif>{{ DemoData::label(false, true) }}</span>
        @endif
        transfer <b class="domains-num">{{ $selected['transfer'] ?? 'By request' }}</b>
    </output>
</div>
</form>
@if ($results)
<ul class="domains-results domains-register-results" data-mode="transfer" data-support-url="{{ $desk }}" data-domains-results="{{ route('domains.domains.check') }}" data-request-key="{{ $checkKey }}">
    @foreach ($results as $result)
        @include('domains::partials.result', ['result' => [...$result, 'transferPage' => true]])
    @endforeach
</ul>
@endif
<script>
(() => {
    const picker = document.getElementById('domains-transfer-tld');
    const name = document.getElementById('domains-transfer-name');
    const results = document.querySelector('[data-mode="transfer"]');
    const price = document.getElementById('domains-transfer-price');
    const tag = price.querySelector('[data-test-tag]');
    const update = () => {
        const option = picker.selectedOptions[0];
        // A transfer offer applies only to the name that was checked, including after Back.
        if (results) results.hidden = !option.defaultSelected || name.value.trim().toLowerCase() !== name.defaultValue;
        price.querySelector('bdi').textContent = '.' + option.value;
        price.querySelector('b').textContent = option.dataset.transfer;
        if (tag) tag.hidden = !option.hasAttribute('data-test');
    };
    name.addEventListener('input', update);
    picker.addEventListener('change', update);
    window.addEventListener('pageshow', update);
})();
</script>
<div class="domains-sheet" data-piece="sheet">
<x-domains::customer.section id="domains-before" title="Before you start" note="Do these at your current registrar.">
{{-- Steps to do, in order, so they are numbered (not a history trace). --}}
<div class="domains-sec-body"><ol class="domains-steps2"><li>Turn off the transfer lock.</li><li>Get the auth code (also called EPP code). You’ll enter it after checkout.</li><li>Make sure the owner email address is current. The registrar may send an approval email there.</li></ol>
<p class="domains-small domains-muted domains-fine">Domains registered or transferred in the last 60 days can’t be transferred yet. Most transfers finish within 5 to 7 days.</p></div>
</x-domains::customer.section>
</div>
@endif
</div></div>
@include('domains::partials.client-script')
@endcomponent
