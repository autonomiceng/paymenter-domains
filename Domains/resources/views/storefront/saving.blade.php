{{-- MIT, Copyright (c) 2026 Autonomic Engineering. A positive saving in cents. --}}
@use('Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay')
@if ($saving > 0)
    <span class="domains-saving">{{ preg_replace('/\.00(?= |$)/', '', MoneyDisplay::charge($saving, $currency)) }} off</span>
@endif
