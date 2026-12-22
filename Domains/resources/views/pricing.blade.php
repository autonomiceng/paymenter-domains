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
    // One restore fee for every TLD, or none set, is said once, below the table.
    $fees = $afterExpiry['fees'] ?? [];
    $setFees = array_filter($fees);
    $showRestore = $setFees && (count($setFees) < count($fees) || count(array_unique($setFees)) > 1);
    $online = static fn (array $row) => $row['transfer'] !== null;
    $transferHasState = collect($rows)->contains(static fn ($row) => !$online($row));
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
        <form method="GET" action="{{ route('domains.domains.search') }}" role="search">
            <div class="domains-searchbar">
                <label for="domains-price-name" class="domains-sr">Domain name</label>
                <input id="domains-price-name" name="name" type="text" placeholder="Search for a name" autocomplete="off" autocapitalize="none" spellcheck="false" maxlength="253" required>
                <button type="submit" class="domains-btn domains-btn--primary"><x-ri-search-line class="domains-i" aria-hidden="true" />Search</button>
            </div>
        </form>

        <section class="domains-panel" aria-labelledby="domains-prices-heading">
            <h2 id="domains-prices-heading" class="domains-sr">Prices by TLD</h2>
            <div id="domains-price-tools" hidden class="domains-panel__b">
                <label for="domains-price-filter" class="domains-label">Filter by TLD</label>
                <div class="domains-price-filter">
                    <input id="domains-price-filter" class="domains-input" type="search" placeholder="e.g. .com" autocomplete="off" spellcheck="false" aria-controls="domains-price-rows">
                    <p id="domains-price-count" role="status" aria-live="polite"></p>
                    <button id="domains-price-all" class="domains-btn" type="button" hidden>Show all</button>
                </div>
            </div>
            <div class="domains-tablewrap">
                <table class="domains-tbl domains-stackable domains-pricelist">
                    <thead>
                        <tr>
                            <th scope="col">TLD</th>
                            <th scope="col" class="domains-end">First year</th>
                            <th scope="col" class="domains-end">Renewal</th>
                            <th scope="col" @class(['domains-end' => !$transferHasState])>Transfer</th>
                            @if ($showTerms)<th scope="col" class="domains-end">Register for</th>@endif
                            @if ($showRestore)<th scope="col" class="domains-end">Restore fee</th>@endif
                        </tr>
                    </thead>
                    <tbody id="domains-price-rows">
                        @foreach ($rows as $row)
                            <tr data-tld="{{ $row['tld'] }}">
                                <th scope="row" class="domains-domain domains-mono">.{{ $row['tld'] }}@if (\Paymenter\Extensions\Servers\Domains\Storefront\Storefront::tagged($row, $testEnvironment)){{ \Paymenter\Extensions\Servers\Domains\Support\DemoData::label(false, true) }}@endif</th>
                                <td class="domains-end domains-num" data-label="First year">@if (($row['register'] ?? null) !== null){{ $row['register'] }}@else<span data-not-for-sale>{{ $notForSale() }}</span>@endif</td>
                                <td class="domains-end domains-num" data-label="Renewal">@if ($row['renew']){{ $row['renew'] }}@else{{ $askFirst }}@endif</td>
                                <td @class(['domains-end domains-num' => $online($row)]) data-label="Transfer">@include('domains::storefront.transfer-price')</td>
                                @if ($showTerms)<td class="domains-end" data-label="Register for">{{ $termRange($row['terms']) }}</td>@endif
                                @if ($showRestore)<td class="domains-end domains-num" data-label="Restore fee">@if ($fees[$row['tld']] ?? null){{ $fees[$row['tld']] }}@else<span class="domains-muted">Ask us</span>@endif</td>@endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div id="domains-price-empty" class="domains-panel__b domains-price-filter" hidden><span role="status">No results</span><button class="domains-btn domains-btn--secondary" type="button">Clear filters</button></div>
        </section>
        @include('domains::partials.price-filter')
        @isset($afterExpiry)
            <section class="domains-panel domains-after-expiry" aria-labelledby="domains-after-expiry">
                <div class="domains-panel__h"><h2 id="domains-after-expiry">After a domain expires</h2></div>
                <dl class="domains-facts">
                    <div class="domains-fact"><dt>Late renewal</dt><dd>Normal one-year renewal price<small>No late fee.</small></dd></div>
                    <div class="domains-fact"><dt>Restore fee</dt><dd>{{ $showRestore ? 'See fees by TLD above' : (reset($setFees) ?: 'Ask us for the restore fee') }}<small>One-time fee plus the one-year renewal.</small></dd></div>
                    @if ($afterExpiry['emails']['days'])
                        <div class="domains-fact"><dt>Expiry emails</dt><dd>{{ $afterExpiry['emails']['days'] }}<small>To your account email. You may get fewer with Auto-renew.</small></dd></div>
                    @elseif ($afterExpiry['emails']['undated'])
                        <div class="domains-fact"><dt>Expiry emails</dt><dd>We email your account address before and after expiry.</dd></div>
                    @endif
                </dl>
                <p class="domains-panel__b domains-sub">If you don’t see Renew now, open a ticket to check whether we can renew or restore your domain.</p>
            </section>
        @endisset
    @endif
</div>
</div>
@include('domains::partials.client-script')
@endcomponent
