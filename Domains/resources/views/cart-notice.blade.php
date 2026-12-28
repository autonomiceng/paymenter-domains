{{-- Cart changes, then the registry's rules. Themes include it with @includeIf('domains::cart-notice'). A theme that shows
     domains::cart-registry itself, before its order button, passes ['registry' => false]. --}}
@php
    use Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartNotice;
    $notice = CartNotice::get($__livewire ?? null);
    $marked = collect($notice['names'] ?? [])->mapWithKeys(fn ($name) => [e($name) => '<span class="domains-mono">'.e($name).'</span>'])->all();
    if (Route::has('domains.domains.search')) { $marked['Search again'] = '<a class="domains-a" href="'.e(route('domains.domains.search')).'">Search again</a>'; }
@endphp
@if ($notice)
<section class="domains" {{ CartNotice::MARKER }} wire:key="domains-cart-notice">
@include('domains::partials.styles')
<div class="domains-notice domains-notice--cart" role="status">
<span class="domains-notice__ic" aria-hidden="true"><svg viewBox="0 0 16 16"><path d="M8 7v4.5M8 4.6v.1"/></svg></span>
<div><strong class="domains-notice__title">{{ $notice['title'] }}</strong>
<p>{!! strtr(e($notice['text']), $marked) !!}</p></div>
</div>
</section>
@endif

@if ($registry ?? true)
@include('domains::cart-registry')
@endif
