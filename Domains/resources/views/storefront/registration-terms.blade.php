@use('Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay')
{{-- MIT, Copyright (c) 2026 Autonomic Engineering. --}}
@use('Paymenter\Extensions\Servers\Domains\Presentation\TermChoice')
@php
    $facts = $result['facts'] ?? null;
    $years = (int) $result['term'];
    $money = static fn (int $cents) => MoneyDisplay::charge($cents);
    $quote = static function (int $years) use ($facts, $money, $result): array {
        $term = $facts?->term($years);
        $renewal = $facts ? $money($facts->renewal) : ($result['renew'] ?? null);
        $transfer = $result['status'] === 'transferable' || ($result['action'] ?? null) === 'transfer';
        $start = ($term['renewsFrom'] ?? 0) > 2 ? ' from year '.$term['renewsFrom'] : '';
        return [
            'total' => $term ? $money($term['total']) : $result['price'],
            'split' => isset($term['firstYear']) ? $money($term['firstYear']).' first year, then '.$money($term['laterYears'])."\u{00A0}each" : '',
            'renewal' => match (true) { !$renewal => '', $transfer => $renewal.'/yr', default => 'Renews at '.$renewal.'/yr'.$start },
        ];
    };
    $shown = $quote($years);
    $id = 'domains-term-'.$result['domain'];
@endphp
<div class="domains-register-years">
    @if (count($choices) > 1)
        <label for="{{ $id }}">Years<span class="domains-sr"> for {{ $result['domain'] }}</span></label>
        {{-- A styled menu where the browser has one (appearance: base-select), else the native list reads "2 years  $21.98".
             Closed, it shows the term alone; each option carries its total. --}}
        <select class="domains-input domains-term-menu" id="{{ $id }}" name="term" form="{{ $formId }}" aria-describedby="{{ $id }}-total" data-register-term>
            <button type="button"><selectedcontent></selectedcontent></button>
            @foreach ($choices as $choice)
                @php($option = $quote($choice))
                <option value="{{ $choice }}" @selected($choice === $years)
                    data-total="{{ $option['total'] }}" data-cents="{{ $facts->totals[$choice] }}" data-split="{{ $option['split'] }}" data-renewal="{{ $option['renewal'] }}"><span>{{ TermChoice::years($choice) }}</span><span class="domains-sr"> </span><span class="domains-term-total">{{ $option['total'] }}</span></option>
            @endforeach
        </select>
    @else
        <span>Years</span>
        <div>{{ TermChoice::years($years) }}</div>
    @endif
</div>
<div class="domains-result__price" id="{{ $id }}-total">
    <span class="domains-sr">Total</span>
    <strong data-register-total>{{ $shown['total'] }}</strong>
    <small data-register-split @if (!$shown['split']) hidden @endif>{{ $shown['split'] }}</small>
    <small data-register-renewal>{{ $shown['renewal'] }}</small>
</div>
