@if($explanations !== [])
    <x-filament::section heading="How to read this table" collapsible collapsed>
        <div class="domains-price-help">
            <p>Registration is the first-year price plus renewal prices for later years, each rounded first.</p>
            @foreach($explanations as $group)
                @php($count = count($group['tlds']))
                <p><strong>{{ $group['account'] }}: {{ $group['pricing'] }}</strong>: {{ $group['formula'] }}
                    Card fee: {{ is_array($group['fee']) ? \Paymenter\Extensions\Servers\Domains\Services\CardFee::describe($group['fee']) : $group['fee'] }}.
                    {{ $group['fee_in_price'] ? 'The pricing formula includes this fee.' : 'This fee reduces estimated profit; it is not added to the price.' }}
                    Used by {{ $count }} {{ $count === 1 ? 'TLD' : 'TLDs' }} on this page{{ $count <= 3 ? ': '.implode(', ', $group['tlds']) : '' }}.</p>
            @endforeach
            <div>
                <dl data-price-notes>
                    <dt>Saved prices</dt><dd>Save the rule again to update prices that no longer match it. Gray 1-year prices are estimates.</dd>
                    <dt>Profit</dt><dd>An estimate: price − registrar cost − card fee on that price. The fixed part of the fee counts once per payment, however many years. International cards and refunds can cost more.</dd>
                    <dt>Red</dt><dd>A price below registrar cost, or a loss after the card fee. Issued invoices keep their prices.</dd>
                    <dt>Off</dt><dd>Sales are off for this TLD or term. To offer a longer term, select the TLD and use Edit selected.</dd>
                    <dt>Missing</dt><dd>No price is saved for this term. Open the TLD and use Edit prices.</dd>
                </dl>
            </div>
        </div>
    </x-filament::section>
@endif
