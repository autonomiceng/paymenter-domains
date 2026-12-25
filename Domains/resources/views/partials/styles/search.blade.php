{{-- MIT, Copyright (c) 2026 Autonomic Engineering. Domain search results and the price list. Part of partials/styles, in its order. --}}
/* Search */
.domains .domains-acquire-tabs { margin: 1.25rem 0 1.5rem; }
.domains .domains-searchbar { display: flex; align-items: stretch; gap: .25rem; padding: .25rem; border: 1px solid hsl(var(--color-control, var(--color-neutral))); border-radius: .5rem;
    transition: border-color .15s; }
.domains .domains-searchbar:focus-within { border-color: var(--e-accent); }
.domains .domains-searchbar > input { flex: 1 1 auto; min-width: 0; height: 2.5rem; border: 0; background: transparent; color: var(--e-fg); font-size: 1.0625rem; font-weight: 600; padding: 0 .75rem; }
.domains .domains-searchbar > input::placeholder { color: var(--e-muted); font-weight: 400; }
.domains .domains-searchbar > :is(input, select):is(:focus, :focus-visible) { outline: none; box-shadow: none; }
.domains .domains-searchbar > select { flex: none; field-sizing: content; border: 0; border-left: 1px solid var(--e-line); border-radius: 0; background-color: transparent; color: var(--e-fg);
    font-family: var(--e-mono); font-size: .9375rem; font-weight: 500; padding: 0 2.25rem 0 .75rem; min-height: 2.5rem; width: auto; }
.domains .domains-searchbar .domains-btn { min-height: 2.5rem; padding: 0 1rem; border-radius: .375rem; font-size: .875rem; }
@media (max-width: 639px) {
    .domains .domains-searchbar { flex-wrap: wrap; }
    .domains .domains-searchbar > input { flex-basis: 100%; }
    .domains .domains-searchbar > select { flex: 1 1 auto; border-left: 0; border-radius: .375rem; background-color: hsl(var(--color-background-secondary)); min-height: 2.75rem; }
    .domains .domains-searchbar .domains-btn { flex: 1 1 auto; min-height: 2.75rem; }
}
.domains .domains-endings { display: flex; flex-wrap: wrap; gap: .25rem .875rem; font-size: .8125rem; color: var(--e-muted); margin-top: .75rem; }
.domains .domains-endings b { color: var(--e-fg); font-weight: 700; }

.domains .domains-results { border: 1px solid var(--e-line); border-radius: .875rem; background: var(--e-panel); overflow: hidden; }
.domains .domains-result { display: grid; grid-template-columns: minmax(0, 1fr) max-content 12rem minmax(9.5rem, max-content); align-items: center; gap: .5rem 1.25rem; padding: 1rem 1.25rem; }
.domains .domains-result + .domains-result { border-top: 1px solid var(--e-line); }
.domains .domains-result__name { min-width: 0; overflow-wrap: anywhere; font-size: 1.0625rem; font-weight: 700; letter-spacing: -.01em; }
/* Refusals have no price or purchase action to fill the two right columns. */
.domains [data-state="transfer_refused"] .domains-result__status,
.domains [data-state="transfer_wait"] .domains-result__status { grid-column: 2 / -1; justify-self: end; }
.domains :is([data-state="transfer_refused"], [data-state="transfer_wait"]) :is(.domains-result__price, .domains-result__action) { display: none; }
.domains .domains-result__note { grid-column: 1 / -1; max-width: 96ch; margin: 0; line-height: 1.5; }
.domains .domains-result__note:empty { display: none; }
.domains .domains-result__name .domains-tld { color: var(--e-accent); }
.domains .domains-result.is-first { padding-block: 1.375rem; background: color-mix(in srgb, var(--e-bg) 40%, transparent); }
.domains .domains-result.is-first .domains-result__name { font-size: 1.375rem; }
.domains .domains-result__price { text-align: right; font-variant-numeric: tabular-nums; line-height: 1.25rem; overflow-wrap: anywhere; }
.domains .domains-result__price strong { font-size: 1rem; }
.domains .domains-result__price small { display: block; font-size: .75rem; color: var(--e-muted); }
.domains .domains-result__action { display: flex; justify-content: flex-end; }
.domains .domains-result__action > * { display: flex; }
.domains .domains-result__action form { width: 100%; flex-direction: column; gap: .5rem; }
.domains .domains-result__action select { width: 100%; min-width: 0; font-size: .8125rem; }
/* Block text can wrap inside the fixed action column without a flex item's word minimum. */
.domains .domains-result__action .domains-btn { display: block; width: 100%; }
.domains .domains-result[data-state="taken"] .domains-result__name, .domains .domains-result[data-state="premium"] .domains-result__name,
.domains .domains-result[data-state="held"] .domains-result__name, .domains .domains-result[data-state="managed"] .domains-result__name, .domains .domains-result[data-state="invalid"] .domains-result__name { color: var(--e-muted); }
.domains .domains-result[data-state="taken"] .domains-tld, .domains .domains-result[data-state="premium"] .domains-tld,
.domains .domains-result[data-state="held"] .domains-tld, .domains .domains-result[data-state="managed"] .domains-tld, .domains .domains-result[data-state="invalid"] .domains-tld { color: inherit; }
.domains .domains-checking { display: inline-flex; align-items: center; gap: .5rem; font-size: .8125rem; color: var(--e-muted); }
.domains .domains-checking::before { content: ""; flex: none; width: .875rem; height: .875rem; border-radius: 50%; border: 2px solid color-mix(in srgb, var(--e-muted) 35%, transparent);
    border-top-color: var(--e-accent); animation: domains-spin .8s linear infinite; }
@keyframes domains-spin { to { transform: rotate(360deg); } }
@media (max-width: 959px) {
    .domains .domains-result { grid-template-columns: minmax(0, 1fr) auto; }
    .domains .domains-result__name { grid-column: 1 / -1; }
    .domains .domains-result.is-first .domains-result__name { font-size: 1.1875rem; }
    .domains .domains-result__price { grid-column: 1; grid-row: 3; text-align: left; }
    .domains .domains-result__status { grid-column: 1; grid-row: 2; }
    .domains .domains-result__action { width: 7.5rem; grid-column: 2; grid-row: 2 / span 2; align-self: center; min-width: 7.5rem; }
    /* Without a price the note moves up into row 3, so no empty track is left. */
    .domains .domains-replacements .domains-result:has(> .domains-result__price:empty) .domains-result__action { grid-row: 2; }
}

/* Price list */
.domains .domains-pricelist tbody th { font-size: .9375rem; color: var(--e-fg); padding: .875rem 1rem; border-bottom: 1px solid var(--e-line); font-weight: 700; }
.domains .domains-pricelist tbody tr:last-child th { border-bottom: 0; }
/* Price columns take their content's width; the TLD column takes what is left, so no gap opens between two prices. */
@media (min-width: 720px) {
    .domains .domains-pricelist thead th:not(:first-child), .domains .domains-pricelist td { width: 1%; white-space: nowrap; padding-left: 2rem; }
    .domains .domains-pricelist td .domains-sub { display: block; white-space: normal; min-width: 12rem; }
}
/* Fine print reads as one measure, never the full sheet width. */
.domains .domains-fine { max-width: 64ch; }
.domains .domains-store-head { margin-block: 0 1.5rem; }
.domains .domains-store-head .domains-head--page { margin-bottom: 0; }
.domains .domains-store-head .domains-acquire-tabs { margin-top: 1.25rem; }
@media (max-width: 640px) { .domains .domains-tap { display: inline-flex; align-items: center; min-height: 44px; } }
@media (max-width: 719px) {
    .domains .domains-pricelist.domains-stackable tr { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .domains .domains-pricelist:not(:has(tbody tr:not([hidden]))) thead { position: static; clip: auto; display: block; width: auto; height: auto; }
    .domains .domains-pricelist.domains-stackable thead th { padding: 0; border: 0; text-align: left; }
    .domains .domains-pricelist.domains-stackable th:first-child { display: block; padding: 0; border: 0; grid-column: 1 / -1; }
    .domains .domains-pricelist.domains-stackable td[data-label]::before { display: block; }
}

.domains .domains-result__action:has(select) { width: 13rem; }
.domains .domains-result__price, .domains .domains-result__status, .domains .domains-result__action { min-width: 0; }
@media (max-width: 959px) {
    .domains .domains-result__action:has(select) { grid-column: 1 / -1; grid-row: 4; width: 100%; }
    .domains .domains-result__action:has(select) form { flex-direction: column; }
    .domains .domains-result__action select { flex: 1; }
    .domains .domains-result__action:has(select) .domains-btn { width: 100%; }
}
