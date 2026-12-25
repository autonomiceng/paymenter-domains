@component('layouts.app', ['title' => 'Domain prices', 'sidebar' => !$guest, 'spa' => false, 'description' => 'First-year, renewal and transfer prices for every TLD we sell.'])
@php
    $termRange = static function (array $terms): string {
        if (!$terms) { return 'Not offered'; }
        if (count($terms) === 1) { return $terms[0].($terms[0] === 1 ? ' year' : ' years'); }
        if ($terms === range(min($terms), max($terms))) { return min($terms).' to '.max($terms).' years'; }
        $last = array_pop($terms);
        return implode(', ', $terms).' or '.$last.' years';
    };
    $popular = ['com' => 0, 'net' => 1, 'org' => 2];
    usort($rows, static fn($a, $b) => ($popular[$a['tld']] ?? 3) <=> ($popular[$b['tld']] ?? 3) ?: strcmp($a['tld'], $b['tld']));
    $showTerms = collect($rows)->contains(fn($row) => $termRange($row['terms']) !== '1 year');
    $fees = $afterExpiry['fees'] ?? [];
    // Not for sale is a state with its hollow gray mark, never bare words.
    $notForSale = fn (?string $reason = null) => \Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Value::state(\Paymenter\Extensions\Servers\Domains\Presentation\State::NotForSale, \Paymenter\Extensions\Servers\Domains\Presentation\Reader::Customer, $reason);
    // A price staff haven't set is Not set, with what to do (DESIGN.md glossary): not a failed read.
    $askFirst = \Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Value::state(\Paymenter\Extensions\Servers\Domains\Presentation\State::NotSet, \Paymenter\Extensions\Servers\Domains\Presentation\Reader::Customer, \Paymenter\Extensions\Servers\Domains\Presentation\Missing::ASK_FIRST);
@endphp
<div class="container mt-14">
<div class="domains">
    @include('domains::partials.styles')
    @include('domains::partials.test-banner', ['test' => $testEnvironment])
    @include('domains::partials.store-head', ['title' => 'Domain prices'])

    @if (!$rows)
        <div class="domains-notice domains-notice--warn" role="status"><x-ri-information-fill aria-hidden="true" /><div>Domain prices aren’t available right now. Please check back later.</div></div>
    @else
        @include('domains::storefront.search-field', ['endings' => $rows, 'prices' => false])

        <section class="domains-panel domains-prices" aria-labelledby="domains-prices-heading">
            <h2 id="domains-prices-heading" class="domains-sr">Prices by TLD</h2>
            <table class="domains-tbl domains-pricelist" id="domains-pricelist">
                <thead>
                    <tr>
                        <th scope="col"><span id="domains-price-tld">TLD</span><span id="domains-price-tools" class="domains-filter" hidden><svg viewBox="0 0 16 16" aria-hidden="true"><circle cx="7" cy="7" r="4.5"/><path d="m10.5 10.5 3 3"/></svg><input id="domains-price-filter" class="domains-input" type="search" placeholder="Find a TLD" aria-label="Find a TLD" autocomplete="off" autocapitalize="none" spellcheck="false" aria-controls="domains-price-rows"></span></th>
                        <th scope="col" class="domains-end">First year</th>
                        <th scope="col" class="domains-end">Renewal</th>
                        <th scope="col" class="domains-end">Transfer</th>
                        @if ($showTerms)<th scope="col" class="domains-end">Register for</th>@endif
                        @if ($fees)<th scope="col" class="domains-end">Restore fee</th>@endif
                    </tr>
                </thead>
                <tbody id="domains-price-rows">
                    @foreach ($rows as $row)
                        <tr data-tld="{{ $row['tld'] }}">
                            <th scope="row">.{{ $row['tld'] }}@if (\Paymenter\Extensions\Servers\Domains\Storefront\Storefront::tagged($row, $testEnvironment)){{ \Paymenter\Extensions\Servers\Domains\Support\DemoData::label(false, true) }}@endif</th>
                            <td class="domains-end domains-num" data-label="First year">@if (($row['register'] ?? null) !== null)@include('domains::storefront.saving', ['saving' => $row['saving'] ?? null]) {{ $row['register'] }}@else<span data-not-for-sale>{{ $notForSale() }}</span>@endif</td>
                            <td class="domains-end domains-num" data-label="Renewal">@if ($row['renew']){{ $row['renew'] }}@else{{ $askFirst }}@endif</td>
                            <td class="domains-end domains-num" data-label="Transfer">@include('domains::storefront.transfer-price')</td>
                            @if ($showTerms)<td class="domains-end" data-label="Register for">{{ $termRange($row['terms']) }}</td>@endif
                            @if ($fees)<td class="domains-end domains-num" data-label="Restore fee">{{ $fees[$row['tld']] ?? $askFirst }}</td>@endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
            <div id="domains-price-empty" class="domains-price-foot" hidden><span role="status">No results</span><button class="domains-btn domains-btn--secondary domains-btn--sm" type="button">Clear filters</button></div>
            <div id="domains-price-foot" class="domains-price-foot" hidden><span id="domains-price-count" role="status" aria-live="polite"></span><button id="domains-price-all" class="domains-btn domains-btn--secondary domains-btn--sm" type="button">Show all</button></div>
            @if ($fees || ($afterExpiry['emails'] ?? null))
                <div class="domains-price-foot domains-price-notes">
                    @if ($fees)<p>{{ \Paymenter\Extensions\Servers\Domains\Storefront\AfterExpiry::RESTORES }} Check your domain’s page for the exact fee.</p>@endif
                    @if ($afterExpiry['emails'] ?? null)<p data-expiry-emails>{{ \Paymenter\Extensions\Servers\Domains\Renewal\Reminders\ReminderSchedules::LABEL }}: {{ \Paymenter\Extensions\Servers\Domains\Renewal\Reminders\ReminderSchedules::describe(...$afterExpiry['emails']) }}.</p>@endif
                </div>
            @endif
        </section>
        @include('domains::partials.price-filter')
    @endif
</div>
</div>
@include('domains::partials.client-script')
@endcomponent
