{{-- MIT, Copyright (c) 2026 Autonomic Engineering. --}}
@php($priced = collect($endings)->whereNotNull('price'))
@if ($priced->isNotEmpty())
<p class="domains-endings"><span>First year</span>
    @foreach ($priced->sortBy(fn ($row) => ['com' => 0, 'net' => 1, 'org' => 2][$row['tld']] ?? 3)->take(3) as $ending)
        <span><b class="domains-mono">.{{ $ending['tld'] }}</b>{{ \Paymenter\Extensions\Servers\Domains\Support\DemoData::label(false, \Paymenter\Extensions\Servers\Domains\Storefront\Storefront::tagged($ending, $testEnvironment ?? false)) }}
            {{ $ending['price'] }}
        </span>
    @endforeach
    @if ($priced->count() > 3)<a class="domains-a" href="{{ route('domains.domains.pricing') }}">and {{ $priced->count() - 3 }} more</a>@endif
</p>
@endif
