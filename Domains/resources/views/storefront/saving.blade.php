{{-- MIT, Copyright (c) 2026 Autonomic Engineering. A finished percent from TermFacts::savingPercent(), or null for no saving. `first` names the
     year it is for: "80% off first year". --}}
@if ($saving !== null)
    @php($year = ($first ?? false) ? 'first year' : '')
    @if (view()->exists('components.saving'))
        <x-dynamic-component component="saving" :amount="$saving" class="domains-saving">{{ $year }}</x-dynamic-component>
    @else
        <span class="domains-saving domains-saving--default">{{ trim($saving.' off '.$year) }}</span>
    @endif
@endif
