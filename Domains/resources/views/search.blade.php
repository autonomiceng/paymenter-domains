@use('Paymenter\Extensions\Servers\Domains\Presentation\TermChoice')
@use('Paymenter\Extensions\Servers\Domains\Storefront\Storefront')
@php
    $replace ??= null;
    $nameValue = (!$error && !$notice ? ($query ?? $sld) : null) ?? (string) old('domain', $name);
    $hasSteps = view()->exists('components.steps');
    $listed = auth()->check() && \Paymenter\Extensions\Servers\Domains\Http\DomainList::reachable() && \Illuminate\Support\Facades\Route::has('domains.domains.index');
    $tabs = !$replace && !$hasSteps && \Illuminate\Support\Facades\Route::has('domains.domains.transfer') && ($transfersOffered ?? collect($endings)->contains(fn ($row) => $row['transfer'] !== null));
    $cartEnding = $replace ? collect($endings)->firstWhere('tld', \Illuminate\Support\Str::after($replace['name'], '.')) : null;
    $title = $replace ? 'Replace '.$replace['name'] : ($tabs ? 'Get a domain' : 'Register a domain');
    $crumbs = !$replace && !$hasSteps && $listed ? [['Domains', route('domains.domains.index')], [$title, null]] : [];
@endphp
@component('layouts.app', ['title' => $tabs ? 'Register - Get a domain' : $title, 'sidebar' => !$guest, 'spa' => false, 'description' => 'Search for a domain name and see prices for every TLD we sell.'])
<div class="container mt-14">
<div class="domains domains-registration{{ $replace ? ' domains-replace' : '' }}">
    @include('domains::partials.styles')
    @include('domains::partials.test-banner', ['test' => $testEnvironment])
    <div class="domains-store-head domains-register-head" @if ($replace) data-domains-replacing @endif>
        @if ($replace)<a class="domains-a domains-a--alone domains-tap" href="{{ route('cart') }}">Back to order</a>@endif
        <x-domains::customer.head :title="$title" :crumbs="$crumbs" :test="Storefront::tagged($cartEnding, $testEnvironment)" />
        @if ($replace)
            <div class="domains-lede">
                @if (isset($replace['price']))@if (!isset($replace['compare']))List price @endif{{ $replace['price'] }} for {{ TermChoice::years($replace['term']) }}.@endif
                @if (view()->exists('components.domain-replacement-note'))
                    <x-dynamic-component component="domain-replacement-note" :domain="$replace['name']" />
                @endif
            </div>
        @elseif ($tabs)
            @include('domains::partials.acquire-tabs', ['current' => 'register'])
        @endif
    </div>
    @include('domains::partials.notices', ['fieldKeys' => ['domain'], 'summary' => false])
    @include('domains::partials.order-closed')
    @if (!$endings)
        <div class="domains-notice domains-notice--warn" role="status"><span class="domains-status domains-tone-warn" aria-hidden="true"></span><div>Domain registration isn’t available right now. Please check back later.</div></div>
    @else
        <form method="GET" action="{{ route('domains.domains.search') }}" role="search" id="domains-register-search" data-register-search>
            @if ($replace)<input type="hidden" name="replace" value="{{ $replace['id'] }}">@endif
            <div class="domains-searchbar">
                <label for="domains-name" class="domains-sr">Domain name</label>
                <input id="domains-name" name="name" type="text" value="{{ $nameValue }}" placeholder="yourbusiness" autocomplete="off" autocapitalize="none"
                    spellcheck="false" maxlength="253" required data-missing="Enter a domain name." @if ($error || $errors->has('domain')) aria-invalid="true" aria-describedby="domains-name-error" @endif @if (!$results) autofocus @endif>
                <button type="submit" class="domains-btn domains-btn--{{ $results ? 'secondary' : 'primary' }}"><x-ri-search-line class="domains-i" aria-hidden="true" />Search</button>
            </div>
            @if ($error || $errors->has('domain'))<p id="domains-name-error" class="domains-error" role="alert">{{ $error ?? $errors->first('domain') }}</p>@endif
        </form>

        @if ($notice)
            <div class="domains-notice domains-notice--warn" role="status"><span class="domains-status domains-tone-warn" aria-hidden="true"></span><div>{{ $notice }}</div></div>
        @endif

        @if ($replace && count($results) === 1 && $results[0]['domain'] === $replace['name'])
            <p class="domains-lede">Search for a different name.</p>
        @elseif ($results)
            <section aria-labelledby="domains-results-heading">
                <h2 id="domains-results-heading" class="domains-sr">Results for {{ $sld }}</h2>
                {{-- The requested domain and all suggestions share a single availability check. --}}
                <div tabindex="-1" autofocus aria-labelledby="domains-results-heading" data-register-results
                    data-support-url="{{ \Paymenter\Extensions\Servers\Domains\Presentation\Missing::supportUrl() }}" data-domains-results="{{ route('domains.domains.check') }}"
                    data-request-key="{{ $checkKey }}" @if ($replace) data-replace="{{ $replace['id'] }}" @endif @if ($notice) data-instead="1" @endif>
                    @if ($replace)
                        <label class="domains-replace-term" hidden>Registration term
                            <select class="domains-input" data-replace-term form="domains-register-search" name="term">
                                @foreach (\Paymenter\Extensions\Servers\Domains\Catalogue\TermSupport::years() as $year)
                                    <option value="{{ $year }}" @selected($year === ($replacementTerm ?? $replace['term']))>{{ TermChoice::years($year) }}</option>
                                @endforeach
                            </select>
                        </label>
                        <ul class="domains-results domains-replacements">
                            <li class="domains-replace-columns" aria-hidden="true"><span>Domain</span><span>{{ isset($replace['compare']) ? 'Total' : 'List price' }}</span></li>
                            @foreach ($results as $result)
                                @if ($result['domain'] !== $replace['name'])
                                    @include('domains::partials.result', ['tile' => !$loop->first])
                                @endif
                            @endforeach
                        </ul>
                    @else
                        <ul class="domains-results domains-register-results">
                            <li class="domains-register-columns" aria-hidden="true"><span>Domain</span><span>Term</span><span class="domains-end">Total</span></li>
                            @include('domains::partials.result', ['result' => $results[0]])
                        </ul>
                        @if (count($results) > 1)
                            <ul class="domains-register-tiles" aria-label="Other endings">
                                @foreach (array_slice($results, 1) as $result)
                                    @include('domains::partials.result', ['tile' => true])
                                @endforeach
                            </ul>
                        @endif
                    @endif
                    @if (count($results) > 1)
                        <div role="status"><p class="domains-register-failed domains-small" data-register-failed hidden><span data-register-failed-count></span>
                            <button type="button" class="domains-btn domains-btn--secondary" data-register-retry>Retry</button></p></div>
                    @endif
                </div>
                @php($checked = collect($results)->where('domain', '!=', $replace['name'] ?? null)->map(fn ($row) => '.'.$row['tld']))
                {{-- Up to five checked endings are all named, so this never says "and N more" above the price strip's own count.
                     The list stays on one line; the sentence wraps around it. --}}
                @php($checkedList = $checked->count() > 5 ? $checked->take(4)->push(($checked->count() - 4).' more')->join(', ', ' and ') : $checked->join(', ', ' and '))
                <div data-register-none="{{ $sld }} isn’t available in {{ $checkedList }}." hidden>
                    <p>{{ $sld }} isn’t available in <span class="domains-nowrap">{{ $checkedList }}</span>. <a class="domains-a domains-a--alone domains-tap" href="#domains-name">Try another name</a></p>
                    @include('domains::storefront.ending-prices')
                </div>
            </section>
        @else
            @include('domains::storefront.ending-prices')
        @endif
    @endif
</div>
</div>
@include('domains::partials.client-script')
@endcomponent
