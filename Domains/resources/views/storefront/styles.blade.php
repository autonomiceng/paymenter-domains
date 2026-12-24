.domains.domains-registration .domains-head-main { align-items: center; }
@media (max-width: 639px) {
    .domains.domains-registration .domains-head-main { align-items: flex-start; flex-direction: column; gap: 0; }
}
.domains .domains-price-filter { display: flex; flex-wrap: wrap; align-items: center; gap: .75rem; }
.domains .domains-price-filter .domains-input { width: min(18rem, 100%); }
.domains.domains-registration :is([data-register-results], [data-register-none]), .domains .domains-results[data-mode="transfer"] { margin-top: 1.5rem; }
.domains.domains-registration [data-register-results]:focus { outline: none; }
/* A checked transfer already carries its price. Restore the preview while editing or retrying. */
.domains form:has(+ [data-mode="transfer"]:not([hidden]) [data-state="transferable"]) .domains-endings { display: none; }

/* The card a search answers with: the name and what is known about it, then its price and the one button. */
.domains .domains-results { container: domains-result / inline-size; margin: 0; padding: 0; border: 1px solid var(--e-line); border-radius: .875rem; background: var(--e-panel); list-style: none; }
.domains .domains-result { display: grid; grid-template-columns: minmax(0, 1fr) 18.875rem; align-items: center; gap: 1rem 2rem; padding: 1.5rem; }
.domains .domains-result__name { font-size: clamp(1.375rem, 4.5cqi, 2.5rem); font-weight: 700; line-height: 1.15; letter-spacing: -.02em; overflow-wrap: anywhere; }
.domains .domains-result:is([data-state="taken"], [data-state="premium"], [data-state="held"]) .domains-result__name { color: var(--e-muted); }
.domains .domains-result__status:not(:empty) { margin-top: .5rem; }
.domains .domains-result__note { max-width: 64ch; margin: .5rem 0 0; line-height: 1.5; }
.domains .domains-result__note:empty { display: none; }
.domains .domains-result__buy { display: grid; gap: .75rem; }
.domains .domains-result__buy:not(:has(p, a, button)) { display: none; }
.domains .domains-result__price:empty, .domains .domains-result__action:not(:has(> *)) { display: none; }
.domains .domains-result__action { display: flex; flex-wrap: wrap; align-items: center; gap: .75rem 1.25rem; }
.domains .domains-result__action form { flex: 1 1 100%; margin: 0; }
.domains .domains-result__action form .domains-btn { display: block; width: 100%; min-height: 3rem; overflow-wrap: anywhere; }
/* The typed name that is taken stands small above the name offered for it. */
.domains .domains-result.is-asked { display: flex; padding-block: 1.25rem 0; }
.domains .domains-result.is-asked .domains-result__what { display: flex; flex-wrap: wrap; align-items: center; gap: .25rem 1rem; }
.domains .domains-result.is-asked .domains-result__name { font-size: 1rem; font-weight: 400; letter-spacing: 0; }
.domains .domains-result.is-asked :is(.domains-result__status, .domains-result__note) { margin: 0; }
.domains .domains-result.is-asked + .domains-result { padding-top: .75rem; }
@container domains-result (width <= 44rem) {
    .domains .domains-result:not(.is-asked) { grid-template-columns: minmax(0, 1fr); padding: 1.25rem; }
    .domains .domains-result.is-asked { padding: 1rem 1.25rem 0; }
}
.domains .domains-saving--default { color: var(--e-ok); font-size: .875rem; font-weight: 600; white-space: nowrap; }

/* A price with its years (storefront.term-price): the total and its years, and under them the first year's saving and the later
   price. The years are the control. A real select lies over the line, unseen, and its list is drawn here where the browser allows
   that; elsewhere it is the browser's own. */
.domains .domains-years { position: relative; border-radius: .5rem; font-variant-numeric: tabular-nums; }
.domains .domains-years__line { display: flex; flex-wrap: wrap; align-items: baseline; gap: .25rem .5rem; margin: 0; }
.domains .domains-years__line[hidden] { display: none; }
.domains .domains-years__line strong { font-size: 1.75rem; font-weight: 700; line-height: 1.15; letter-spacing: -.02em; }
.domains .domains-years__for { white-space: nowrap; }
.domains .domains-years__after { flex-basis: 100%; color: var(--e-muted); font-size: .9375rem; }
/* In the wide card the line has the size of the years, and for more than one year it ends where the button does. */
@container domains-result (width > 44rem) {
    .domains .domains-years__for, .domains .domains-years__after:not(.domains-years__after--long) { font-size: 1.0625rem; }
    .domains .domains-years__after--fill { text-align-last: justify; }
}
@container domains-result (width < 20rem) { /* the line stays one line on the smallest phones */
    .domains .domains-results .domains-result { padding-inline: 1rem; }
    .domains .domains-years__after { font-size: .875rem; }
}
.domains .domains-years__first { color: var(--e-ok); white-space: nowrap; }
.domains .domains-years__after :is(.domains-saving, .domains-renewal) { font-size: inherit; font-weight: inherit; white-space: nowrap; }
.domains .domains-years__more { display: inline-block; width: .625rem; height: .375rem; margin-left: .4375rem; vertical-align: .125rem; fill: none; stroke: var(--e-accent); stroke-width: 1.8; stroke-linecap: round; stroke-linejoin: round; }
.domains .domains-years select { position: absolute; inset: -.25rem 0; width: 100%; min-height: 0; opacity: 0; cursor: pointer; }
.domains .domains-years:has(select:focus-visible) { outline: 2px solid var(--e-accent); outline-offset: .375rem; }
@media (prefers-reduced-motion: no-preference) { .domains .domains-years__more { transition: rotate .15s; } }
/* The list shows all its rows when they fit: under the years, else beside them, else above. Where none fits, and on a phone before
   it would cover the name above, it shows the whole rows there is room for under the years. */
@supports (appearance: base-select) {
    .domains .domains-years { --row: 2.25rem; }
    .domains .domains-years select, .domains .domains-years ::picker(select) { appearance: base-select; }
    .domains .domains-years ::picker(select) { width: anchor-size(width); max-height: none; margin: .25rem 0; padding: .5rem 0; overflow: auto; overscroll-behavior: contain; scrollbar-width: thin;
        position-area: block-end span-inline-end; position-try: --domains-years-beside, flip-block, --domains-years-short;
        border: 1px solid var(--e-line); border-radius: .75rem; background: var(--e-panel); color: var(--e-fg); box-shadow: 0 1rem 2.25rem -.75rem rgb(0 0 0 / .6); }
    .domains .domains-years option { display: flex; align-items: center; gap: .625rem; height: var(--row); margin: 0 .5rem; padding: 0 .625rem; border-radius: .375rem; font-size: .9375rem; font-variant-numeric: tabular-nums; }
    .domains .domains-years option::checkmark { content: ""; flex: none; width: .5rem; height: .5rem; border-radius: 50%; background: var(--e-accent); }
    .domains .domains-years option > :first-child { margin-right: auto; }
    .domains .domains-years option i { display: none; }
    .domains .domains-years option:is(:hover, :focus-visible) { background: color-mix(in srgb, var(--e-fg) 8%, transparent); outline: 0; }
    .domains .domains-years__total { font-weight: 600; }
    .domains .domains-years:has(select:open) .domains-years__more { rotate: 180deg; }
    @media (max-width: 639px) {
        .domains .domains-years { --row: 2.75rem; }
        .domains .domains-years ::picker(select) { position-try: --domains-years-short, flip-block; }
    }
}
@position-try --domains-years-beside { position-area: inline-start span-all; align-self: end; margin: .75rem 1.25rem .75rem .75rem; }
@position-try --domains-years-short { position-area: block-end span-inline-end; height: calc(round(down, 100% - 2rem, var(--row)) + 1rem); min-height: calc(3 * var(--row) + 1rem); }

/* The name under the other TLDs, available ones first. A tile waits as an empty placeholder in its own place. */
.domains .domains-register-tiles { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 18rem), 1fr)); gap: .75rem; margin: 1.5rem 0 0; padding: 0; list-style: none; }
.domains .domains-tile { display: grid; }
.domains .domains-tile form { display: grid; margin: 0; }
.domains .domains-tile[hidden] { display: none; }
.domains .domains-tile[data-state="taken"] { order: 1; }
.domains .domains-tile:not(:has(> *)) { min-height: 4.75rem; border: 1px solid var(--e-line); border-radius: .75rem; background: color-mix(in srgb, var(--e-panel) 50%, transparent); }
.domains .domains-tile__box { display: grid; grid-template-columns: auto minmax(0, 1fr); align-content: start; align-items: baseline; gap: .25rem .75rem; width: 100%; min-height: 4.75rem; padding: .875rem 1rem;
    border: 1px solid var(--e-line); border-radius: .75rem; background: var(--e-panel); color: var(--e-fg); font: inherit; text-align: left; }
.domains button.domains-tile__box { cursor: pointer; transition: border-color .15s; }
.domains button.domains-tile__box:hover { border-color: var(--e-accent); }
.domains .domains-tile__box[aria-disabled="true"] { opacity: .5; }
.domains .domains-results .domains-result:focus:not(:focus-visible), .domains .domains-tile:focus:not(:focus-visible) { outline: none; }
.domains button.domains-tile__box:focus-visible { outline: 2px solid var(--e-accent); outline-offset: 2px; }
.domains .domains-tile__name { grid-column: 1 / -1; min-width: 0; overflow-wrap: anywhere; }
.domains .domains-tile__name .domains-tld { font-weight: 700; }
.domains .domains-tile[data-state="taken"] .domains-tile__name { color: var(--e-muted); }
/* The verb reads as a link, underlined while its tile is hovered; a host theme may restyle .domains-tile__verb. */
.domains .domains-tile__verb { font-size: .875rem; text-decoration: underline transparent; text-underline-offset: 2px; }
.domains button.domains-tile__box:hover .domains-tile__verb { text-decoration-color: currentColor; }
.domains .domains-tile__price { display: flex; flex-wrap: wrap; align-items: baseline; justify-content: flex-end; gap: .125rem .375rem; font-variant-numeric: tabular-nums; }
.domains .domains-tile__price strong { font-size: 1.125rem; font-weight: 700; }
.domains .domains-tile__price small { color: var(--e-muted); font-size: .8125rem; white-space: nowrap; }
.domains .domains-tile__price .domains-renewal { flex-basis: 100%; text-align: right; }
.domains .domains-register-failed:not([hidden]) { display: flex; flex-wrap: wrap; align-items: center; gap: .75rem; margin: 1rem 0 0; }
@media (prefers-reduced-motion: no-preference) {
    .domains .domains-tile:not(:has(> *)) { animation: domains-tile-wait 1.4s ease-in-out infinite alternate; }
    @keyframes domains-tile-wait { to { opacity: .45; } }
}

.domains.domains-replace .domains-register-head > a { margin-bottom: .75rem; }
