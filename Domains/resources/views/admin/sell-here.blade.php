{{-- MIT, Copyright (c) 2026 Autonomic Engineering. --}}
@php
    use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\SellTable;
    use Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay;
    $money = static fn (?string $value): ?string => $value === null ? null : MoneyDisplay::charge($value);
@endphp
@if ($plan)
<div class="domains-move">
    @if ($move['changed'] ?? false)<p role="alert" class="domains-warn">Prices or settings changed. Nothing was saved. Check the new amounts.</p>@endif
    <table>
        <thead><tr><th scope="col">1 year</th><th scope="col">Price</th><th scope="col">Current profit</th><th scope="col">Profit at {{ $move['to'] }}</th></tr></thead>
        <tbody>
            @foreach ($plan['prices'] as $sale => $price)
                @php
                    [$was, $now] = [$money($price['was']), $price['refused'] === null ? $money($price['price']) : null];
                    [$from, $to] = [SellTable::tone($price['from'], $price['to']), SellTable::tone($price['to'], $price['from'])];
                @endphp
                <tr>
                    <th scope="row">{{ SellTable::SALES[$sale] }}</th>
                    <td>@if ($was !== null && $was !== $now)<s><span class="domains-sr">was </span>{{ $was }}</s> @endif{{ $now }}</td>
                    <td @class(['domains-amount-'.$from => $from])>{{ $money($price['from']) }}</td>
                    <td @class(['domains-amount-'.$to => $to])>{{ $money($price['to']) ?? $price['refused'] }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    @foreach ($plan['warnings'] as $warning)<p class="domains-status domains-tone-warn">{{ $warning }}</p>@endforeach
    @foreach ($plan['notes'] as $note)<p>{{ $note }}</p>@endforeach
</div>
@endif
