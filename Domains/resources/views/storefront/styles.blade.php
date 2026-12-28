.domains.domains-registration .domains-head-main { align-items: center; }
@media (max-width: 639px) {
    .domains.domains-registration .domains-head-main { align-items: flex-start; flex-direction: column; gap: 0; }
}
.domains.domains-registration :is([data-register-results], [data-register-none]), .domains .domains-results[data-mode="transfer"] { margin-top: 1.5rem; }
.domains.domains-registration [data-register-results]:focus { outline: none; }
.domains:has(.domains-results:not([hidden]) [data-locked]) .domains-steps2 > :first-child { display: none; }

{{-- The card a search answers with: the name and what is known about it, then its price and the one button. --}}
.domains .domains-results { container: domains-result / inline-size; margin: 0; padding: 0; list-style: none; }
.domains .domains-result { display: grid; grid-template-columns: minmax(0, 1fr) 18.875rem; align-items: center; gap: 1rem 2rem; padding: 1.5rem;
    border: 1px solid var(--e-line); border-radius: .875rem; background: var(--e-panel); }
.domains .domains-result__name { font-size: clamp(1.375rem, 4.5cqi, 2.5rem); font-weight: 700; line-height: 1.15; letter-spacing: -.02em; overflow-wrap: anywhere; }
.domains .domains-result:is([data-state="taken"], [data-state="premium"], [data-state="held"]) .domains-result__name { color: var(--e-muted); }
.domains .domains-result__status:not(:empty) { margin-top: .5rem; }
{{-- Remove stands beside "In your cart" at full touch size, without making the card higher. --}}
.domains .domains-result__status:has(form) { display: flex; align-items: center; gap: 1.125rem; }
.domains .domains-result__status form { margin: -.6875rem 0; }
.domains .domains-result .domains-checking { font-size: inherit; animation: domains-late .1s .4s backwards; }
@keyframes domains-late { from { opacity: 0; } } {{-- an answer that comes at once never says Checking --}}
.domains .domains-result__note { max-width: 64ch; margin: .5rem 0 0; line-height: 1.5; }
.domains .domains-result__note:empty { display: none; }
.domains .domains-result__buy { display: grid; gap: .75rem; }
.domains .domains-result__buy:not(:has(p, a, button)) { display: none; }
.domains .domains-result__price:empty, .domains .domains-result__action:not(:has(> *)) { display: none; }
.domains .domains-result__action { display: flex; flex-wrap: wrap; align-items: center; gap: .75rem 1.25rem; }
.domains .domains-result__action form { flex: 1 1 100%; margin: 0; }
.domains .domains-result__action form .domains-btn { display: block; width: 100%; min-height: 3rem; overflow-wrap: anywhere; }
{{-- The typed name's answer, when another name has the card: one line under the field. --}}
.domains .domains-asked { margin-bottom: 1rem; }
@container domains-result (width <= 44rem) {
    .domains .domains-result { grid-template-columns: minmax(0, 1fr); padding: 1.25rem; }
}
.domains .domains-saving--default { color: var(--e-ok); font-weight: 600; white-space: nowrap; }

{{-- A price with its years (storefront.term-price): the total and its years, and under them the later price, with the saving on
   1 year only. The years are the control. A real select lies over the line, unseen, and its list is drawn here where the browser allows
   that; elsewhere it is the browser's own. --}}
.domains .domains-years { position: relative; border-radius: .5rem; font-variant-numeric: tabular-nums; }
.domains .domains-years__line { display: flex; flex-wrap: wrap; align-items: baseline; gap: .25rem .5rem; margin: 0; }
.domains .domains-years__line[hidden] { display: none; }
.domains .domains-years__line strong { font-size: 1.75rem; font-weight: 700; line-height: 1.15; letter-spacing: -.02em; }
.domains .domains-years__for { white-space: nowrap; }
.domains .domains-years__after { flex-basis: 100%; color: var(--e-muted); font-size: .9375rem; }
{{-- In the wide card the line has the size of the years. --}}
@container domains-result (width > 44rem) {
    .domains .domains-years__for, .domains .domains-years__after { font-size: 1.0625rem; }
}
@container domains-result (width < 20rem) { {{-- the line stays one line on the smallest phones --}}
    .domains .domains-results .domains-result { padding-inline: 1rem; }
    .domains .domains-years__after { font-size: .875rem; }
}
.domains .domains-years__after i { font-style: normal; }
.domains .domains-years__after .domains-renewal { font-size: inherit; font-weight: inherit; white-space: nowrap; }
.domains .domains-years__more { display: inline-block; width: .625rem; height: .375rem; margin-left: .4375rem; vertical-align: .125rem; fill: none; stroke: var(--e-accent); stroke-width: 1.8; stroke-linecap: round; stroke-linejoin: round; }
.domains .domains-years select { position: absolute; inset: -.25rem 0; width: 100%; min-height: 0; opacity: 0; cursor: pointer; }
.domains .domains-years:has(select:focus-visible) { outline: 2px solid var(--e-accent); outline-offset: .375rem; }
@media (prefers-reduced-motion: no-preference) { .domains .domains-years__more { transition: rotate .15s; } }
{{-- The list shows all its rows when they fit: under the years, else beside them, else above. Where none fits, and on a phone before
   it would cover the name above, it shows the whole rows there is room for under the years. --}}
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

{{-- The name under the other TLDs. A card waits as an empty placeholder of its own size. Its price and years are storefront.term-price's,
   at the left edge of the name; the button, or "In cart" with Remove, stands at the right, centered on the price. --}}
.domains .domains-register-tiles { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 18rem), 1fr)); gap: .75rem; margin: 1.5rem 0 0; padding: 0; list-style: none; }
.domains .domains-tile { --tile-x: 1.25rem; display: grid; min-width: 0; anchor-name: --domains-tile; anchor-scope: --domains-tile; }
.domains :is(.domains-register-tiles, .domains-tile)[hidden] { display: none; }
.domains .domains-tile__box, .domains .domains-tile:not(:has(> *)) { min-height: 5.75rem; border: 1px solid var(--e-line); border-radius: .75rem; background: var(--e-panel); }
.domains .domains-tile__box { display: flex; flex-direction: column; justify-content: space-between; gap: .125rem; padding: .875rem 1rem .8125rem var(--tile-x); }
.domains .domains-tile:focus:not(:focus-visible), .domains .domains-results .domains-result:focus:not(:focus-visible) { outline: none; }
.domains .domains-tile__name { overflow-wrap: anywhere; }
.domains .domains-tile__name .domains-tld { font-weight: 700; }
.domains .domains-tile__foot { display: flex; align-items: flex-start; justify-content: space-between; gap: .75rem; }
.domains .domains-tile__foot form { margin: 0; }
.domains .domains-tile__add { min-height: 2.75rem; padding: 0 .875rem; border: 1px solid var(--e-line); border-radius: .75rem; background: color-mix(in srgb, var(--e-fg) 8%, transparent); color: var(--e-fg); font: inherit; font-weight: 600; white-space: nowrap; cursor: pointer; }
.domains .domains-tile__add:hover { background: color-mix(in srgb, var(--e-fg) 13%, transparent); }
.domains .domains-tile__add[aria-disabled="true"] { opacity: .5; }
.domains .domains-tile__in { display: flex; align-items: center; gap: 1rem; min-height: 2.75rem; }
.domains .domains-tile__remove { min-height: 2.75rem; padding: 0; border: 0; background: none; color: var(--e-muted); font: inherit; cursor: pointer; }
.domains .domains-tile__remove:hover { color: var(--e-fg); text-decoration: underline; text-underline-offset: 3px; }
.domains .domains-tile .domains-years { padding-top: .4375rem; }
.domains .domains-tile .domains-years__line { gap: 0 .5rem; }
.domains .domains-tile .domains-years__line strong { font-size: 1.375rem; line-height: 1.875rem; }
.domains .domains-tile .domains-years__for, .domains .domains-tile .domains-years__after { font-size: .875rem; line-height: 1.25rem; }
{{-- The line under the price runs on under the button instead of making the price's column wider. --}}
.domains .domains-tile .domains-years__after { width: 0; white-space: nowrap; }
.domains .domains-tile .domains-years select { inset: 0 0 auto; height: 2.75rem; }
@media (min-width: 640px) { {{-- side by side, a card with no later price is as high as one with it --}}
    .domains .domains-tile__box, .domains .domains-tile:not(:has(> *)) { min-height: 7.75rem; }
    .domains .domains-tile .domains-years { min-height: 3.5625rem; }
}
@supports (appearance: base-select) {
    .domains .domains-tile .domains-years ::picker(select) { width: 15.5rem; min-width: 0; position-area: block-end span-inline-end; margin: 1.0625rem 0 .25rem; position-try: --domains-tile-above, --domains-tile-short; }
}
{{-- Above, the list ends clear of the card, so its name stays readable. Cut short, it ends in the middle of a year: more follow. --}}
@position-try --domains-tile-above { position-anchor: --domains-tile; position-area: block-start span-inline-end; margin: 0 0 .5rem var(--tile-x); }
@position-try --domains-tile-short { position-area: block-end span-inline-end; height: calc(round(down, 100% - 2.5rem - var(--row) / 2, var(--row)) + var(--row) / 2 + .75rem); }
{{-- The registered ones, in one line under the cards. --}}
.domains .domains-registered { margin: 1.25rem 0 0; color: var(--e-muted); line-height: 1.625; }
.domains .domains-registered[hidden] { display: none; }
.domains .domains-registered__list { display: inline-block; }
@media (max-width: 639px) {
    .domains .domains-registered { margin-bottom: -.625rem; } {{-- the last link's touch area, not a space --}}
    .domains .domains-registered .domains-a { display: inline-flex; align-items: center; min-height: 2.75rem; }
    .domains .domains-registered__comma { margin-right: .75rem; }
}
.domains .domains-register-failed:not([hidden]) { display: flex; flex-wrap: wrap; align-items: center; gap: .75rem; margin: 1rem 0 0; }
@media (prefers-reduced-motion: no-preference) {
    .domains .domains-tile:not(:has(> *)) { animation: domains-tile-wait 1.4s .4s ease-in-out infinite alternate; }
    @keyframes domains-tile-wait { to { opacity: .45; } }
}

.domains.domains-replace .domains-register-head > a { margin-bottom: .75rem; }
