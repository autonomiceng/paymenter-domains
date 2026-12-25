{{-- MIT, Copyright (c) 2026 Autonomic Engineering. What follows a domain's years: the first year's saving, then what each later year costs.
     `first` is the first year's percent, `years` the years chosen, `then` the later price. The search passes `first` on 1 year only
     (storefront.term-price); a host's cart draws its line's years with this too, and passes it for any number of years. --}}
@if ($first !== null || $then !== null)
    {{-- A host's theme gives a line that names the first year room by these classes. --}}
    @php($named = $years > 1 && $first !== null && $then !== null)
    <span @class(['domains-years__after', 'domains-years__after--fill' => $named && mb_strlen($then) <= 13, 'domains-years__after--long' => $named && mb_strlen($then) > 13])>@if ($first !== null)<span class="domains-years__first">{{ \Paymenter\Extensions\Servers\Domains\Presentation\TermChoice::savingBadge($first) }}{{ $years > 1 ? ' first year' : '' }}</span>@if ($then !== null)<i>, </i>@endif @endif
@include('domains::storefront.renewal', ['then' => $then])</span>
@endif
