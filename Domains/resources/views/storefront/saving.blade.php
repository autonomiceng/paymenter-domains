{{-- MIT, Copyright (c) 2026 Autonomic Engineering. A finished percent from TermFacts::savingPercent(), or null for no badge. --}}
@if ($saving !== null)
    @if (view()->exists('components.saving'))
        <x-dynamic-component component="saving" :amount="$saving" class="domains-saving" />
    @else
        <span class="domains-saving domains-saving--default">{{ $saving }} off</span>
    @endif
@endif
