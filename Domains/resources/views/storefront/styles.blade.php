/* Registration results share their column sizes with the header, then stack inside the available width. */
.domains.domains-registration :is(.domains-head-main, .domains-searchbar, .domains-endings),
.domains .domains-price-search .domains-searchbar { max-width: 45rem; }
.domains.domains-registration .domains-head-main { align-items: center; }
.domains.domains-registration .domains-head-actions { margin-inline-start: auto; }
.domains.domains-registration .domains-head-actions > a:not(:hover) { text-decoration: none; }
.domains .domains-price-filter { display: flex; flex-wrap: wrap; align-items: center; gap: .75rem; }
.domains .domains-price-filter .domains-input { width: min(18rem, 100%); }
.domains.domains-registration [data-register-results], .domains.domains-registration [data-register-none] { margin-top: 1.5rem; }
.domains .domains-register-results {
    container-type: inline-size;
    --register-columns: fit-content(60%) minmax(0, 1fr) 13rem 9rem 9.5rem;
}
.domains .domains-register-results :is(.domains-register-columns, .domains-result) {
    display: grid; grid-template-columns: var(--register-columns); gap: .375rem 1.25rem; padding-inline: 1.25rem;
}
.domains .domains-register-columns { padding-block: .5rem; color: var(--e-muted); font-size: .8125rem; }
.domains .domains-register-columns > :first-child { grid-column: 1 / 3; }
.domains .domains-register-columns > .domains-end { text-align: right; }
.domains.domains-registration [data-register-results]:focus { outline: none; }
.domains .domains-register-results .domains-result {
    grid-template-areas: "name status years total action" "note note note note note";
    align-items: center; padding-block: 1rem; border-top: 1px solid var(--e-line);
}
.domains .domains-register-results .domains-result:has(.domains-btn--primary) { background: color-mix(in srgb, var(--e-bg) 40%, transparent); }
.domains .domains-register-results .domains-result__name { grid-area: name; font-family: var(--e-mono); font-weight: 400; letter-spacing: 0; }
.domains .domains-register-results .domains-result__name .domains-tld { color: inherit; font-weight: 700; }
.domains .domains-register-results .domains-result__status { grid-area: status; }
.domains .domains-register-results .domains-result__price { grid-area: total; }
.domains .domains-register-results .domains-result__price small { margin-top: .25rem; }
.domains .domains-register-results .domains-result__action { grid-area: action; justify-content: stretch; width: auto; min-width: 0; }
.domains .domains-register-results .domains-result__action:has(> *) { width: 100%; }
.domains .domains-register-results .domains-result__action:not(:has(> *)) { display: none; }
.domains .domains-register-results .domains-result__note { grid-area: note; }
.domains .domains-register-years { grid-area: years; }
.domains .domains-register-years .domains-input { min-height: 2.625rem; }
@container (min-width: 49.001rem) {
    .domains .domains-register-years > :is(label, span) { position: absolute; clip-path: inset(50%); }
}
@container (max-width: 49rem) {
    .domains .domains-register-results .domains-register-columns { display: none; }
    .domains .domains-register-results .domains-result {
        grid-template: "name name" "status action" "total total" "note note" / minmax(0, 1fr) minmax(0, 1fr);
    }
    .domains .domains-register-results .domains-result:has(.domains-register-years) {
        grid-template-areas: "name name" "status status" "years total" "action action" "note note"; align-items: end;
    }
    .domains .domains-register-columns + .domains-result { border-top: 0; }
    .domains .domains-register-results .domains-result__price { text-align: right; }
    .domains .domains-register-years > :is(label, span) { display: block; color: var(--e-muted); font-size: .8125rem; }
    .domains .domains-register-years > div { min-height: 2.75rem; display: flex; align-items: center; }
    .domains .domains-register-years .domains-input { min-height: 2.75rem; }
}

/* The year menu: each term on the left, its total on one shared right edge. */
@supports (appearance: base-select) {
    .domains select.domains-input.domains-term-menu, .domains .domains-term-menu::picker(select) { appearance: base-select; }
    .domains select.domains-input.domains-term-menu { display: flex; align-items: center; }
    .domains .domains-term-menu::picker-icon { display: none; }
    .domains .domains-term-menu > button { all: unset; flex: 1 1 auto; min-width: 0; }
    .domains .domains-term-menu selectedcontent .domains-term-total { display: none; }
    .domains .domains-term-menu::picker(select) { margin-block: .25rem; padding: .25rem; border: 1px solid var(--e-line); border-radius: .5rem;
        background: var(--e-panel); color: var(--e-fg); box-shadow: 0 .75rem 2rem rgb(0 0 0 / .35); }
    .domains .domains-term-menu option { display: grid; grid-template-columns: minmax(0, 1fr) auto; column-gap: 2rem; padding: .5rem .75rem;
        border-radius: .375rem; font-size: .875rem; line-height: 1.25rem; font-variant-numeric: tabular-nums; }
    .domains .domains-term-menu option::checkmark { display: none; }
    .domains .domains-term-menu option:is(:hover, :focus-visible) { background: color-mix(in srgb, var(--e-fg) 8%, transparent); outline: none; }
    .domains .domains-term-menu option:checked { background: color-mix(in srgb, var(--e-accent) 16%, transparent); font-weight: 600; }
    .domains .domains-term-menu .domains-term-total { text-align: right; }
}

/* Suggestions: available names only, in a dense grid. A tile waits as an empty placeholder in its own place. */
.domains .domains-register-tiles { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 20rem), 1fr)); gap: .5rem;
    margin: 1.5rem 0 0; padding: 0; list-style: none; }
.domains .domains-tile, .domains .domains-tile form { display: grid; margin: 0; border-radius: .5rem; }
.domains .domains-tile[hidden] { display: none; }
.domains .domains-register-failed:not([hidden]) { display: flex; flex-wrap: wrap; align-items: center; gap: .75rem; margin: 1rem 0 0; }
.domains .domains-tile:not(:has(form)) { min-height: 3.625rem; border: 1px solid var(--e-line); background: color-mix(in srgb, var(--e-panel) 50%, transparent); }
.domains .domains-tile__add { display: flex; align-items: center; justify-content: space-between; gap: .75rem; min-height: 3.625rem;
    padding: .5rem .875rem; border: 1px solid var(--e-line); border-radius: inherit; background: var(--e-panel); color: var(--e-fg); font: inherit;
    text-align: left; cursor: pointer; transition: border-color .15s; }
.domains .domains-tile__add:hover { border-color: var(--e-accent); }
.domains .domains-tile__add:focus-visible { outline: 2px solid var(--e-accent); outline-offset: 2px; }
.domains .domains-tile__name { min-width: 0; overflow-wrap: anywhere; font-family: var(--e-mono); font-size: .9375rem; color: var(--e-muted); }
.domains .domains-tile__name .domains-tld { color: var(--e-fg); font-weight: 700; }
.domains .domains-tile__price { flex: none; text-align: right; font-variant-numeric: tabular-nums; line-height: 1.25rem; }
.domains .domains-tile__price strong { display: block; font-size: 1rem; font-weight: 700; }
.domains .domains-tile__price small { display: block; font-size: .75rem; color: var(--e-muted); }
@media (prefers-reduced-motion: no-preference) {
    .domains .domains-tile:not(:has(form)) { animation: domains-tile-wait 1.4s ease-in-out infinite alternate; }
    @keyframes domains-tile-wait { to { opacity: .45; } }
}
