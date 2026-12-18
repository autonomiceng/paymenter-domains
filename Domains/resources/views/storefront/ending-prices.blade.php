{{-- MIT, Copyright (c) 2026 Autonomic Engineering. --}}
@use('Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay')
@php($priced = collect($endings)->whereNotNull('price'))
<p class="domains-endings" aria-label="First-year prices">
    @foreach ($priced->sortBy(fn ($row) => ['com' => 0, 'net' => 1, 'org' => 2][$row['tld']] ?? 3)->take(3) as $ending)
        @php($renewal = $ending['renew'] ?? null)
        <span><b class="domains-mono">.{{ $ending['tld'] }}</b>{{ \Paymenter\Extensions\Servers\Domains\Support\DemoData::label(false, \Paymenter\Extensions\Servers\Domains\Services\Storefront::tagged($ending, $testEnvironment ?? false)) }}
            @php($first = $ending['price'] !== $renewal ? $ending['price'].' first year' : null)
            {{ implode(', then ', array_filter([$first, MoneyDisplay::perYear($renewal)])) }}
        </span>
    @endforeach
    @if ($priced->count() > 3)<span>and {{ $priced->count() - 3 }} more</span>@endif
</p>
