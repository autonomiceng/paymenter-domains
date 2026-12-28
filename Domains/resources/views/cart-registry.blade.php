{{-- What a registry asks buyers to know before they order one of its names. --}}
@php
    use Paymenter\Extensions\Servers\Domains\Registration\Checkout\RegistryInputs;
    use Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartAdmission;
    $https = RegistryInputs::httpsLines(app(CartAdmission::class)->drawnContactLines());
@endphp
@if ($https)
@php $endings = collect($https)->pluck('tld.tld')->unique()->map(fn ($tld) => '.'.$tld); $one = $endings->count() === 1; @endphp
@include('domains::partials.styles')
<section class="domains" wire:key="domains-https">
<div role="note" class="domains-https">
    <p>{{ $endings->join(', ', ' and ') }} {{ $one ? 'is' : 'are' }} secure by default (HSTS preload): {{ $one ? 'its' : 'their' }} sites open only over HTTPS, with a valid certificate. <a class="domains-a" href="https://web.dev/articles/enable-https" target="_blank" rel="noopener noreferrer">Set up HTTPS<x-ri-external-link-line class="domains-i" aria-hidden="true" /></a></p>
    @if ($endings->contains('.new'))
        <p>.new is for starting an action or creating something online. Each .new domain must take visitors directly into that flow within 100 days of registration, and the registry may terminate one used otherwise. <a class="domains-a" target="_blank" rel="noopener noreferrer" href="https://www.registry.google/policies/registration/new/">Full .new rules and enforcement<x-ri-external-link-line class="domains-i" aria-hidden="true" /></a></p>
    @endif
    @if ($endings->contains('.channel'))
        <p>.channel is only for creators and publishers, to host or redirect to storefronts for digital and physical products and to build an audience for monetization. <a class="domains-a" target="_blank" rel="noopener noreferrer" href="https://www.registry.google/policies/registration/channel/">Full .channel rules<x-ri-external-link-line class="domains-i" aria-hidden="true" /></a></p>
    @endif
</div>
</section>
@endif
