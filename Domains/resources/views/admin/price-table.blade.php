{{-- MIT, Copyright (c) 2026 Autonomic Engineering. --}}
@php
    use Paymenter\Extensions\Servers\Domains\Admin\Support\HelpHint;
    use Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay;
    $columns = 2 + ($costs ? 2 : 0) + (int) $compare;
    $help = 'Price minus registrar cost and the estimated card fee. The fixed fee counts once per payment.';
    if (count($bands) > 1) { $help .= ' Green marks higher profit at the saved prices shown. Switching can change the price.'; }
    if (isset($bands[0]['name'])) { $help .= ' Registrations and transfers below cost are held. Renewals are billed.'; }
@endphp
<div class="domains-price-preview">
    <table aria-label="{{ $caption }}">
        @foreach ($bands as $band)
            <tbody>
                @if (isset($band['name']))
                    <tr><th class="domains-price-account" colspan="{{ $columns }}" scope="rowgroup">
                        @if ($band['url'])<x-filament::link :href="$band['url']">{{ $band['name'] }}</x-filament::link>
                        @else {{ $band['name'] }} @endif
                        @if ($band['demo']) (demo data) @endif
                        @if ($band['seller'])<span class="domains-price-seller">{{ $band['selling'] ? 'New orders' : 'Selected' }}</span>@endif
                        <div class="domains-sub">{{ $band['pricing'] }} · {{ number_format($band['holders']) }} {{ $band['holders'] === 1 ? 'domain' : 'domains' }}</div>
                        @if ($band['note'])<div class="domains-sub">{{ $band['note'] }}</div>@endif
                        @if ($band['fix'])<x-filament::link :href="$band['fix']['url']">{{ $band['fix']['label'] }}</x-filament::link>@endif
                    </th></tr>
                @endif
                @if ($loop->first)
                    <tr class="domains-price-head">
                        <th scope="col">{{ $termLabel ?? '1 year' }}</th>
                        @if ($costs)<th scope="col">Cost</th>@endif
                        @if ($compare)<th scope="col">Now</th>@endif
                        <th scope="col">{{ $compare ? 'New' : 'Price' }}</th>
                        @if ($costs)<th scope="col">{{ HelpHint::beside('Profit', $help, 'How profit is estimated') }}</th>@endif
                    </tr>
                @endif
                @foreach ($band['rows'] as $item)
                    <tr data-price="{{ $item['key'] }}">
                        <th scope="row">{{ $item['label'] }}</th>
                        @if ($costs)<td>{{ $item['cost'] ?? '' }}</td>@endif
                        @if ($compare)<td>{{ $item['now'] ?? 'None' }}</td>@endif
                        @if (isset($item['missing']))
                            <td colspan="{{ $costs ? 2 : 1 }}">{{ $item['missing'] }}</td>
                        @else
                            <td class="domains-price-value" data-retail>{{ $item['price'] }}</td>
                            @if ($costs)
                                <td @class(['domains-price-gain' => $item['gain'] ?? false, 'domains-price-loss' => $item['loss'] ?? false])>{{ isset($item['profit']) ? MoneyDisplay::charge($item['profit']) : '' }}</td>
                            @endif
                        @endif
                    </tr>
                    @if (!empty($item['note']))
                        <tr><td class="domains-price-note" colspan="{{ $columns }}">{{ $item['note'] }}</td></tr>
                    @endif
                @endforeach
            </tbody>
        @endforeach
    </table>
</div>
