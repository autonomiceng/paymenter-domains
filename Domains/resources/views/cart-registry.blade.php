{{-- What a registry asks buyers to know before they order one of its names. --}}
@php
    use Paymenter\Extensions\Servers\Domains\Registration\Checkout\RegistryInputs;
    use Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartAdmission;
    use Paymenter\Extensions\Servers\Domains\Storefront\Storefront;
    use Paymenter\Extensions\Servers\Domains\Support\DemoData;
    $https = RegistryInputs::httpsLines(app(CartAdmission::class)->drawnContactLines());
@endphp
@if ($https)
@php
    $endings = collect($https)->pluck('tld.tld')->unique()->map(fn ($tld) => '.'.$tld);
    $store = app(Storefront::class); $mode = $store->testMode();
    $tests = collect($store->endings())->mapWithKeys(fn ($row) => [$row['tld'] => Storefront::tagged($row, $mode)]);
@endphp
@include('domains::partials.styles')
<section class="domains" wire:key="domains-https">
<div role="note" class="domains-notice domains-notice--cart domains-https">
<span class="domains-notice__ic" aria-hidden="true"><svg viewBox="0 0 16 16"><path d="M8 7v4.5M8 4.6v.1"/></svg></span>
<div>
    <strong class="domains-notice__title">
        @foreach ($https as $line)
            <span>{{ $line['name'] }}{{ DemoData::label(false, $tests->get($line['tld']->tld, false)) }}</span>
        @endforeach
    </strong>
    <p>{{ $endings->join(', ', ' and ') }} {{ $endings->count() === 1 ? 'is' : 'are' }} secure by default (HSTS preload). Browsers load each site only over HTTPS with a valid certificate.</p>
    @if ($endings->contains('.new'))
        <p>.new is for starting an action or creating something online. Each .new domain must take visitors directly into that flow within 100 days of registration, and the registry may terminate one used otherwise. <a class="domains-a" target="_blank" rel="noopener noreferrer" href="https://www.registry.google/policies/registration/new/">Full .new rules and enforcement<x-ri-external-link-line class="domains-i" aria-hidden="true" /></a></p>
    @endif
    @if ($endings->contains('.channel'))
        <p>.channel is only for creators and publishers, to host or redirect to storefronts for digital and physical products and to build an audience for monetization. <a class="domains-a" target="_blank" rel="noopener noreferrer" href="https://www.registry.google/policies/registration/channel/">Full .channel rules<x-ri-external-link-line class="domains-i" aria-hidden="true" /></a></p>
    @endif
    <a class="domains-a" href="https://web.dev/articles/enable-https" target="_blank" rel="noopener noreferrer">Set up HTTPS
        <x-ri-external-link-line class="domains-i" aria-hidden="true" />
    </a>
</div>
</div>
</section>
@endif
