{{-- MIT, Copyright (c) 2026 Autonomic Engineering. The register search: its field and, before a search, some first-year prices under it.
     The Register and price pages draw it, and a host theme's home may with @include('domains::storefront.search-field'). It reads what is on sale
     itself and draws nothing while nothing is. After a search its button is quiet until the name changes (client-script).
     `value`, `error`, `results` and `replace` are the Register page's. The price page lists the prices itself: `prices` false. --}}
@php
    $endings ??= array_values(array_filter(app(\Paymenter\Extensions\Servers\Domains\Storefront\Storefront::class)->endings(), static fn ($row) => $row['terms'] !== []));
    $value ??= null; $error ??= null; $results ??= []; $replace ??= null; $focus ??= false; $prices ??= true;
@endphp
@if ($endings)
@include('domains::partials.styles')
<div class="domains domains-search {{ $results ? '' : 'is-waiting' }}">
    <form method="GET" action="{{ route('domains.domains.search') }}" role="search" id="domains-register-search" data-register-search>
        @if ($replace)<input type="hidden" name="replace" value="{{ $replace['id'] }}">@endif
        <div class="domains-searchbar">
            <label for="domains-name" class="domains-sr">Domain name</label>
            <input id="domains-name" name="name" type="text" value="{{ $value }}" placeholder="yourbusiness" inputmode="url" autocomplete="off" autocapitalize="none"
                spellcheck="false" maxlength="253" required data-missing="Enter a domain name." @if ($error) aria-invalid="true" aria-describedby="domains-name-error" @endif @if ($focus) autofocus @endif>
            <button type="submit" class="domains-btn domains-btn--{{ $results ? 'secondary' : 'primary' }}"><x-ri-search-line class="domains-i" aria-hidden="true" />Search</button>
        </div>
        @if ($error)<p id="domains-name-error" class="domains-error" role="alert">{{ $error }}</p>@endif
    </form>
    @if (!$results && $prices)@include('domains::storefront.ending-prices')@endif
</div>
@endif
