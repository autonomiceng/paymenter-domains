@use('Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay')
{{-- MIT, Copyright (c) 2026 Autonomic Engineering. --}}
@use('Paymenter\Extensions\Servers\Domains\Presentation\TermChoice')
@php
    $facts = $result['facts'] ?? null;
    $years = (int) $result['term'];
    $renewal = $facts ? MoneyDisplay::charge($facts->renewal) : ($result['renew'] ?? null);
    $transfer = $result['status'] === 'transferable' || ($result['action'] ?? null) === 'transfer';
    $quote = static function (int $years) use ($facts, $renewal, $transfer, $result): array {
        $term = $facts?->term($years);
        return [
            'total' => $term ? MoneyDisplay::charge($term['total']) : $result['price'],
            'renewal' => match (true) {
                !$renewal => '',
                $transfer => $renewal.'/yr',
                isset($term['firstYear']) => MoneyDisplay::charge($term['firstYear']).' first year, then '.$renewal.'/yr',
                default => 'Renews at '.$renewal.'/yr',
            },
        ];
    };
    $shown = $quote($years);
    $id = 'domains-term-'.$result['domain'];
@endphp
<div class="domains-register-years">
    @if (count($choices) > 1)
        <label class="domains-sr" for="{{ $id }}">Years for {{ $result['domain'] }}</label>
        <select class="domains-input domains-term-menu" id="{{ $id }}" name="term" form="{{ $formId }}" aria-describedby="{{ $id }}-total" data-register-term>
            <button type="button"><selectedcontent></selectedcontent></button>
            @foreach ($choices as $choice)
                @php($option = $quote($choice))
                <option value="{{ $choice }}" @selected($choice === $years)
                    data-total="{{ $option['total'] }}" data-cents="{{ $facts->totals[$choice] }}" data-renewal="{{ $option['renewal'] }}">
                    <span>{{ TermChoice::years($choice) }}</span><span class="domains-sr"> </span>
                    <span class="domains-term-total">{{ $option['total'] }} <small>{{ $option['renewal'] }}</small></span>
                </option>
            @endforeach
        </select>
    @else
        {{ TermChoice::years($years) }}
    @endif
</div>
<div class="domains-result__price" id="{{ $id }}-total">
    <span class="domains-sr">Total</span>
    <strong data-register-total>{{ $shown['total'] }}</strong>
    <small data-register-renewal>{{ $shown['renewal'] }}</small>
</div>
