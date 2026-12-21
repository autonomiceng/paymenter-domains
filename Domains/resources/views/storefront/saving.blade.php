{{-- MIT, Copyright (c) 2026 Autonomic Engineering. A positive saving in cents. --}}
@use('Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay')
@if ($saving > 0)
    @php($formatted = preg_replace('/\.00(?= |$)/', '', MoneyDisplay::charge($saving, $currency)))
    @if (view()->exists('components.saving'))
        <x-dynamic-component component="saving" :amount="$formatted" class="domains-saving" />
    @else
        <span class="domains-saving domains-saving--default">{{ $formatted }} off</span>
    @endif
@endif
