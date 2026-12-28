{{-- MIT, Copyright (c) 2026 Autonomic Engineering. --}}
@php use Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay; @endphp
<div class="domains-price-preview">
    <table aria-label="One-year example">
        <thead><tr class="domains-price-head"><th>Example</th><th>Cost</th><th>Price</th><th>Card fee</th><th>Profit</th></tr></thead>
        <tbody><tr><th scope="row">1 year</th><td>{{ MoneyDisplay::charge($cost) }}</td><td class="domains-price-value">{{ MoneyDisplay::charge($price) }}</td>
            <td>{{ MoneyDisplay::charge($charge) }}</td><td>{{ MoneyDisplay::charge($profit) }}</td></tr></tbody>
    </table>
</div>
