@use('Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay')
{{-- MIT, Copyright (c) 2026 Autonomic Engineering. --}}
@use('Paymenter\Extensions\Servers\Domains\Presentation\TermChoice')
@php
    $facts = $result['facts'] ?? null;
    $years = (int) $result['term'];
    $currency = $facts?->currency;
    $id = 'domains-term-'.$result['domain'];
@endphp
<div class="domains-register-years">
    @if (count($choices) > 1)
        <label class="domains-sr" for="{{ $id }}">Years for {{ $result['domain'] }}</label>
        <select class="domains-input domains-term-menu" id="{{ $id }}" name="term" form="{{ $formId }}" aria-describedby="{{ $id }}-total" data-register-term>
            <button type="button"><selectedcontent></selectedcontent></button>
            @foreach ($choices as $choice)
                @php($total = MoneyDisplay::charge($facts->totals[$choice], $currency))
                <option value="{{ $choice }}" @selected($choice === $years) data-total="{{ $total }}" data-cents="{{ $facts->totals[$choice] }}">
                    <span>{{ TermChoice::years($choice) }}</span><span class="domains-sr"> </span>
                    <span class="domains-term-total">
                        @if ($choice === 1)@include('domains::storefront.saving', ['saving' => $facts->savingPercent($choice)])@endif
                        {{ $total }}
                    </span>
                </option>
            @endforeach
        </select>
    @else
        {{ $state === 'transferable' ? 'Adds ' : '' }}{{ TermChoice::years($years) }}
    @endif
</div>
<div class="domains-result__price" id="{{ $id }}-total">
    @include('domains::storefront.term-savings', ['term' => $years])
    <span class="domains-sr">Total</span>
    <strong data-register-total>{{ $facts ? MoneyDisplay::charge($facts->totals[$years], $currency) : $result['price'] }}</strong>
    @include('domains::storefront.renewal')
</div>
