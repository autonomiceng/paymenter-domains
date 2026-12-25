{{-- MIT, Copyright (c) 2026 Autonomic Engineering. What follows a domain's years: the first year's saving, then what each later year costs.
     `first` is the first year's percent, `years` the years chosen, `then` the later price. A host's cart draws its line's years with it too. --}}
@if ($first !== null || $then !== null)
    {{-- "88% off first year, then $88.88 / year" is the longest line that fills the wide card's column. --}}
    @php($named = $years > 1 && $first !== null && $then !== null)
    <span @class(['domains-years__after', 'domains-years__after--fill' => $named && mb_strlen($then) <= 13, 'domains-years__after--long' => $named && mb_strlen($then) > 13])>@if ($first !== null)<span class="domains-years__first">{{ \Paymenter\Extensions\Servers\Domains\Presentation\TermChoice::savingBadge($first) }}{{ $years > 1 ? ' first year' : '' }}</span>{{ $then !== null ? ', ' : '' }}@endif
@include('domains::storefront.renewal', ['then' => $then])</span>
@endif
