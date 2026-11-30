@component('layouts.app', ['title' => ($replace ?? null) ? 'Replace domain' : 'Register a domain', 'sidebar' => !$guest, 'spa' => false, 'description' => 'Search for a domain name and see prices for every TLD we sell.'])
@php
    $replace ??= null;
    $tldNames = array_column($endings, 'tld');
    $nameValue = (!$error && !$notice ? $sld : null) ?? (string) old('domain', $name);
    $hasSteps = view()->exists('components.steps');
    $checks = count($tldNames) > 0 && count($tldNames) <= 4
        ? \Paymenter\Extensions\Servers\Domains\Http\Controllers\StorefrontController::listEndings($tldNames) : 'the endings we sell';
@endphp
<div class="container mt-14 mb-10">
<div class="domains domains-registration">
    @include('domains::partials.styles')
    @include('domains::partials.test-banner', ['test' => $testEnvironment])
    @if ($replace)
        <div class="domains-store-head" data-domains-replacing>
            @if ($hasSteps)<x-dynamic-component component="steps" :at="2" />@endif
            <x-domains::customer.head title="Replace domain" :crumbs="$hasSteps ? [] : [['Cart', route('cart')], ['Replace domain', null]]" />
            @if ($replace['name'])
                <p class="domains-lede">In your cart now: <bdi class="domains-mono">{{ $replace['name'] }}</bdi></p>
            @endif
            <a class="domains-a domains-tap domains-bare" href="{{ route('cart') }}">Back to cart</a>
        </div>
    @else
        @include('domains::partials.store-head', [
            'title' => 'Register a domain', 'lede' => "We check $checks and show the one you typed first.", 'step' => 1,
            'tabs' => !$hasSteps && \Illuminate\Support\Facades\Route::has('domains.domains.transfer')
                && ($transfersOffered ?? collect($endings)->contains(fn ($row) => $row['transfer'] !== null)) ? 'register' : null,
        ])
    @endif
    @include('domains::partials.notices', ['fieldKeys' => ['domain'], 'summary' => false])
    @include('domains::partials.order-closed')
    @if (!$endings)
        <div class="domains-notice domains-notice--warn" role="status"><span class="domains-status domains-tone-warn" aria-hidden="true"></span><div>Domain registration isn’t available right now. Please check back later.</div></div>
    @else
        <form method="GET" action="{{ route('domains.domains.search') }}" role="search" data-register-search>
            @if ($replace)<input type="hidden" name="replace" value="{{ $replace['id'] }}">@endif
            <div class="domains-search-label">
                <label for="domains-name">Domain name</label>
                <a class="domains-a domains-tap domains-bare" href="{{ route('domains.domains.pricing') }}">All prices</a>
            </div>
            <div class="domains-searchbar">
                <input id="domains-name" name="name" type="text" value="{{ $nameValue }}" placeholder="yourbusiness" autocomplete="off" autocapitalize="none"
                    spellcheck="false" maxlength="253" required @if ($error || $errors->has('domain')) aria-invalid="true" aria-describedby="domains-name-error" @endif @if (!$results) autofocus @endif>
                <label for="domains-tld" class="domains-sr">Domain ending</label>
                <select id="domains-tld" name="tld" class="domains-input">
                    @foreach ($endings as $ending)
                        <option value="{{ $ending['tld'] }}" @selected($ending['tld'] === $preferred)>.{{ $ending['tld'] }}</option>
                    @endforeach
                </select>
                <button type="submit" class="domains-btn domains-btn--{{ $results ? 'secondary' : 'primary' }}"><x-ri-search-line class="domains-i" aria-hidden="true" />Search</button>
            </div>
            @if ($error || $errors->has('domain'))<p id="domains-name-error" class="domains-error" role="alert">{{ $error ?? $errors->first('domain') }}</p>@endif
        </form>

        @if ($notice)
            <div class="domains-notice domains-notice--warn" role="status"><span class="domains-status domains-tone-warn" aria-hidden="true"></span><div>{{ $notice }}@if ($sld) Here’s <strong>{{ $sld }}</strong> with each of them.@endif</div></div>
        @endif

        @if ($results)
            <section aria-labelledby="domains-results-heading">
                <h2 id="domains-results-heading" class="domains-sr">Results for {{ $sld }}</h2>
                <ul class="domains-results domains-register-results" tabindex="-1" autofocus aria-labelledby="domains-results-heading" data-register-results
                    data-support-url="{{ \Paymenter\Extensions\Servers\Domains\Presentation\Missing::supportUrl() }}" data-domains-results="{{ route('domains.domains.check') }}"
                    data-request-key="{{ $checkKey }}" @if ($replace) data-replace="{{ $replace['id'] }}" @endif @if ($notice) data-instead="1" @endif>
                    <li class="domains-register-columns" aria-hidden="true"><span>Domain</span><span>Years</span><span class="domains-end">Total</span><span>Renewal</span></li>
                    @foreach ($results as $result)
                        @include('domains::partials.result')
                    @endforeach
                </ul>
                <div data-register-none hidden>
                    <p>None of these names are available. <a class="domains-a domains-tap" href="#domains-name">Try another name</a></p>
                    @include('domains::storefront.ending-prices')
                </div>
                <p class="domains-small domains-muted domains-fine">Tax, if any, is added when you pay. All amounts in USD.
                    @if (!$replace && $guest) You’ll sign in or create an account at checkout. @endif
                    @unless ($replace) Premium names aren’t available here. @endunless
                </p>
            </section>
        @else
            <div>
                @include('domains::storefront.ending-prices')
                <p class="domains-small domains-muted domains-fine">Tax, if any, is added when you pay. All amounts in USD.</p>
            </div>
        @endif
    @endif
</div>
</div>
@include('domains::partials.client-script')
@endcomponent
