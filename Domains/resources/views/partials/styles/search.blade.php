{{-- MIT, Copyright (c) 2026 Autonomic Engineering. The search bars and the price list. Part of partials/styles, in its order. --}}
{{-- Search --}}
.domains .domains-acquire-tabs { margin: 1.25rem 0 1.5rem; }
.domains .domains-searchbar { display: flex; align-items: stretch; gap: .25rem; padding: .25rem; border: 1px solid hsl(var(--color-control, var(--color-neutral))); border-radius: .5rem;
    transition: border-color .15s; }
.domains .domains-searchbar:focus-within { border-color: var(--e-accent); }
.domains .domains-searchbar > input { flex: 1 1 auto; min-width: 0; height: 2.5rem; border: 0; background: transparent; color: var(--e-fg); font-size: 1.0625rem; font-weight: 600; padding: 0 .75rem; }
.domains .domains-searchbar > input::placeholder { color: var(--e-muted); font-weight: 400; }
.domains .domains-searchbar > input:is(:focus, :focus-visible) { outline: none; box-shadow: none; }
.domains .domains-searchbar .domains-btn { min-height: 2.5rem; padding: 0 1rem; border-radius: .375rem; font-size: .875rem; }
@media (max-width: 639px) {
    .domains .domains-searchbar { flex-wrap: wrap; }
    .domains .domains-searchbar > input { flex-basis: 100%; }
    .domains .domains-searchbar .domains-btn { flex: 1 1 auto; min-height: 2.75rem; }
}
.domains .domains-endings { display: flex; flex-wrap: wrap; gap: .25rem .875rem; font-size: .8125rem; color: var(--e-muted); margin-top: .75rem; }
.domains .domains-endings b { color: var(--e-fg); font-weight: 700; }

.domains .domains-checking { display: inline-flex; align-items: center; gap: .5rem; font-size: .8125rem; color: var(--e-muted); }
.domains .domains-checking::before { content: ""; flex: none; width: .875rem; height: .875rem; border-radius: 50%; border: 2px solid color-mix(in srgb, var(--e-muted) 35%, transparent);
    border-top-color: var(--e-accent); animation: domains-spin .8s linear infinite; }
@keyframes domains-spin { to { transform: rotate(360deg); } }
{{-- Price list: the TLD filter stands in the table's head. --}}
.domains .domains-prices { container: domains-prices / inline-size; margin-top: 1.5rem; }
.domains .domains-pricelist tbody th { padding: .75rem 1.25rem; border-bottom: 1px solid var(--e-line); color: var(--e-fg); font-size: .9375rem; font-weight: 600; }
.domains .domains-pricelist td { padding-block: .75rem; }
.domains .domains-pricelist thead th { padding-block: .5rem; }
.domains .domains-pricelist thead th:first-child { padding-left: 1.25rem; }
.domains .domains-pricelist .domains-filter:not([hidden]) { display: block; width: 11rem; margin: 0; }
.domains .domains-pricelist .domains-filter .domains-input { font-size: .8125rem; font-weight: 400; }
.domains .domains-pricelist .domains-saving { margin-right: .5rem; }
.domains .domains-price-more { display: none; }
.domains .domains-price-foot { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem 1rem; padding: .75rem 1.25rem; border-top: 1px solid var(--e-line); color: var(--e-muted); font-size: .8125rem; }
.domains .domains-price-foot[hidden] { display: none; }
.domains .domains-pricelist tbody tr:last-child > * { border-bottom: 0; }
.domains .domains-price-notes { display: grid; gap: .25rem; }
.domains .domains-price-notes p { margin: 0; }
{{-- Price columns take their content's width; the TLD column takes what is left, so no gap opens between two prices. --}}
@container domains-prices (width >= 57rem) {
    .domains .domains-pricelist thead th:not(:first-child), .domains .domains-pricelist td { width: 1%; white-space: nowrap; padding-left: 2rem; }
    .domains .domains-pricelist :is(th, td):last-child { padding-right: 1.25rem; }
    .domains .domains-pricelist td .domains-sub { display: block; white-space: normal; min-width: 12rem; }
}
{{-- Fine print reads as one measure, never the full sheet width. --}}
.domains .domains-fine { max-width: 64ch; }
.domains .domains-store-head { margin-block: 0 1.5rem; }
.domains .domains-store-head .domains-head--page { margin-bottom: 0; }
.domains .domains-store-head .domains-acquire-tabs { margin-top: 1.25rem; }
@media (max-width: 640px) { .domains .domains-tap { display: inline-flex; align-items: center; min-height: 44px; } }
{{-- Where the table does not fit, the head and each row share three columns, and a row opens for the rest: the whole row is its button. --}}
@container domains-prices (width < 57rem) {
    .domains .domains-pricelist, .domains .domains-pricelist :is(thead, tbody) { display: block; }
    .domains .domains-pricelist tr:not([hidden]) { position: relative; display: grid; grid-template-columns: minmax(0, 1fr) 4.25rem 4.25rem 1rem; gap: 0 .5rem; align-items: baseline; padding: .75rem 1rem; border-bottom: 1px solid var(--e-line); }
    .domains .domains-pricelist thead tr { align-items: center; padding-block: .5rem; }
    .domains .domains-pricelist tbody tr:last-child { border-bottom: 0; }
    .domains .domains-pricelist :is(thead, tbody) tr > :is(th, td):nth-child(n) { padding: 0; border: 0; overflow-wrap: anywhere; }
    .domains .domains-pricelist thead th:nth-child(n + 4), .domains .domains-pricelist.is-folded tr:not(.is-open) td:nth-child(n + 4) { display: none; }
    .domains .domains-pricelist .domains-filter:not([hidden]) { width: auto; max-width: 14rem; }
    .domains .domains-pricelist .domains-filter .domains-input { min-height: 2.75rem; padding-right: .25rem; font-size: 1rem; }
    .domains .domains-pricelist td:nth-child(2) { display: grid; gap: .25rem; justify-items: end; }
    .domains .domains-pricelist td .domains-saving { order: 1; margin: 0; }
    .domains .domains-pricelist tbody tr > td:nth-child(n + 4) { grid-column: 1 / 4; display: flex; align-items: baseline; justify-content: space-between; gap: 1rem; padding-top: .625rem; text-align: right; }
    .domains .domains-pricelist td:nth-child(n + 4)::before { content: attr(data-label); color: var(--e-muted); font-size: .8125rem; }
    .domains .domains-pricelist td .domains-a { position: relative; z-index: 1; }
    .domains .domains-price-foot { padding-inline: 1rem; }
    .domains .domains-price-more { display: block; position: absolute; inset: 0; border: 0; background: none; cursor: pointer; }
    .domains .domains-price-more::after { content: ""; position: absolute; top: 1.125rem; right: 1.125rem; width: .5rem; height: .5rem; border: solid var(--e-muted); border-width: 0 1.5px 1.5px 0; rotate: 45deg; }
    .domains .domains-price-more[aria-expanded="true"]::after { top: 1.375rem; rotate: 225deg; }
    .domains .domains-price-more:focus-visible { outline: 2px solid var(--e-accent); outline-offset: -2px; }
}
