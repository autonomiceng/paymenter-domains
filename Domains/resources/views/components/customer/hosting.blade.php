{{-- MIT, Copyright (c) 2026 Autonomic Engineering. A theme can decline to offer hosting for this domain. --}}
@if ($slot->hasActualContent())
<x-domains::customer.settings-row id="hosting" label="Hosting" opens="hosting">
<span class="domains-row__v">None</span>
<span class="domains-row__a">{{ $slot }}</span>
</x-domains::customer.settings-row>
@endif
