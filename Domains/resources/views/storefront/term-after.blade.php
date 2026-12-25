{{-- MIT, Copyright (c) 2026 Autonomic Engineering. What follows a domain's years: the first year's saving, then what each later year costs.
     `first` is the first year's percent, `years` the years chosen, `then` the later price. The search passes `first` on 1 year only
     (storefront.term-price); a host's cart draws its line's years with this too, and passes it for any number of years. --}}
@if ($first !== null || $then !== null)
    <span class="domains-years__after">@if ($first !== null){{ \Paymenter\Extensions\Servers\Domains\Presentation\TermChoice::saving($first, $years > 1) }}@if ($then !== null)<i>, </i>@endif @endif
@include('domains::storefront.renewal', ['then' => $then])</span>
@endif
