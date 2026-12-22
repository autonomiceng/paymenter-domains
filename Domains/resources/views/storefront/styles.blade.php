.domains.domains-registration .domains-head-main { align-items: center; }
@media (max-width: 639px) {
    .domains.domains-registration .domains-head-main { align-items: flex-start; flex-direction: column; gap: 0; }
}
.domains .domains-price-filter { display: flex; flex-wrap: wrap; align-items: center; gap: .75rem; }
.domains .domains-price-filter .domains-input { width: min(18rem, 100%); }
.domains.domains-registration [data-register-results], .domains.domains-registration [data-register-none] { margin-top: 1.5rem; }
.domains .domains-register-results {
    container: registration / inline-size; border-radius: .5rem;
    --register-columns: fit-content(60%) minmax(6.5rem, 1fr) 7rem 13rem 9.5rem;
}
/* A checked transfer already carries its price. Restore the preview while editing or retrying. */
.domains form:has(+ [data-mode="transfer"]:not([hidden]) [data-state="transferable"]) .domains-endings { display: none; }
.domains .domains-register-results[data-mode="transfer"] {
    container-name: transfer;
    --register-columns: fit-content(50%) minmax(7rem, 1fr) max-content max-content minmax(6.5rem, 9.5rem);
}
.domains .domains-register-results :is(.domains-register-columns, .domains-result) {
    display: grid; grid-template-columns: var(--register-columns); gap: .375rem 1rem; padding-inline: 1.25rem;
}
.domains .domains-register-columns { padding-block: .5rem; color: var(--e-muted); font-size: .8125rem; }
.domains .domains-register-columns > :first-child { grid-column: 1 / 3; }
.domains .domains-register-columns > .domains-end { text-align: right; }
.domains.domains-registration [data-register-results]:focus { outline: none; }
.domains .domains-register-results .domains-result {
    grid-template-areas: "name status years total action";
    align-items: center; padding-block: 1rem;
}
.domains .domains-register-columns + .domains-result { border-top: 1px solid var(--e-line); }
.domains .domains-register-results .domains-result:has(.domains-btn--primary) { background: color-mix(in srgb, var(--e-bg) 40%, transparent); }
.domains .domains-register-results .domains-result__name { grid-area: name; font-family: var(--e-mono); font-weight: 400; letter-spacing: 0; }
.domains .domains-register-results .domains-result__name .domains-tld { color: inherit; font-weight: 700; }
.domains .domains-register-results .domains-result__status { grid-area: status; justify-self: start; }
.domains .domains-register-results .domains-result__price { grid-area: total; justify-self: end; white-space: nowrap; }
.domains .domains-saving--default {
    display: inline-block; padding: .0625rem .4375rem; border-radius: .25rem; white-space: nowrap;
    background: color-mix(in srgb, var(--e-ok) 14%, transparent); color: var(--e-ok);
    font-size: .8125rem; line-height: 1.3125rem; font-weight: 600;
}
.domains .domains-result__price .domains-saving, .domains .domains-term-total .domains-saving { margin-inline-end: .375rem; }
.domains .domains-result:has(.domains-term-menu:open) .domains-result__price .domains-saving { visibility: hidden; }
.domains .domains-register-results .domains-result__action { grid-area: action; justify-content: stretch; width: 100%; min-width: 0; }
.domains .domains-register-results .domains-result__action:not(:has(> *)) { display: none; }
.domains .domains-register-years { grid-area: years; }
@container (width > 55rem) {
    .domains .domains-register-results [data-state="in_cart"]:not(:has(.domains-result__action > *)) .domains-result__status { grid-area: action; justify-self: center; }
}
/* The transfer term is fixed, so its row fits well below the registration menu breakpoint. */
@container transfer (width <= 37rem) {
    .domains .domains-register-results .domains-result {
        display: flex; flex-wrap: wrap; gap: .75rem; padding-inline: 1rem;
    }
    .domains .domains-register-results .domains-result__name { flex: 0 0 auto; max-width: 100%; }
    .domains .domains-register-results .domains-register-years { flex: 1 0 calc(100% - 7rem); }
    .domains .domains-register-results .domains-result__note { width: 100%; }
}
@container registration (width <= 55rem) {
    .domains .domains-register-results .domains-register-columns { display: none; }
    .domains .domains-register-results .domains-result {
        grid-template: "name name" "status action" "total total" / minmax(0, 1fr) minmax(0, 1fr);
    }
    .domains .domains-register-results .domains-result:has(.domains-register-years) {
        display: flex; flex-wrap: wrap; align-items: center; gap: 0 .75rem;
    }
    .domains .domains-register-results :is(.domains-result__name, .domains-result__status, .domains-result__note) { width: 100%; }
    .domains .domains-register-results .domains-result:has(.domains-register-years) > :not(.domains-result__name, .domains-result__note) { margin-top: .75rem; }
    .domains .domains-register-years:has(select) { width: 7rem; }
    .domains .domains-register-columns + .domains-result { border-top: 0; }
    .domains .domains-register-results .domains-result__price { margin-left: auto; text-align: right; }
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
    .domains .domains-term-menu option { display: grid; grid-template-columns: max-content 1fr; align-items: center; column-gap: 1rem; padding: .5rem .75rem;
        border-radius: .375rem; font-size: .875rem; line-height: 1.25rem; font-variant-numeric: tabular-nums; }
    .domains .domains-term-menu option::checkmark { display: none; }
    .domains .domains-term-menu option:is(:hover, :focus-visible) { background: color-mix(in srgb, var(--e-fg) 8%, transparent); outline: none; }
    .domains .domains-term-menu option:checked { background: color-mix(in srgb, var(--e-accent) 16%, transparent); font-weight: 600; }
    .domains .domains-term-menu .domains-term-total { text-align: right; white-space: nowrap; }
}

/* Suggestions: available names only, in a dense grid. A tile waits as an empty placeholder in its own place. */
.domains .domains-register-tiles { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 20rem), 1fr)); gap: .5rem;
    margin: 1.5rem 0 0; padding: 0; list-style: none; }
.domains .domains-tile, .domains .domains-tile form { display: grid; margin: 0; border-radius: .5rem; }
.domains .domains-tile[hidden] { display: none; }
.domains .domains-register-failed:not([hidden]) { display: flex; flex-wrap: wrap; align-items: center; gap: .75rem; margin: 1rem 0 0; }
.domains .domains-tile:not(:has(form)) { min-height: 3.625rem; border: 1px solid var(--e-line); background: color-mix(in srgb, var(--e-panel) 50%, transparent); }
.domains .domains-tile__add { display: grid; grid-template-columns: minmax(0, 1fr) auto; align-items: center; align-content: center; column-gap: .5rem; min-height: 3.625rem;
    padding: .5rem .75rem; border: 1px solid var(--e-line); border-radius: inherit; background: var(--e-panel); color: var(--e-fg); font: inherit;
    text-align: left; cursor: pointer; transition: border-color .15s; }
.domains .domains-tile__add:hover { border-color: var(--e-accent); }
.domains .domains-tile__add:focus-visible { outline: 2px solid var(--e-accent); outline-offset: 2px; }
.domains .domains-tile__name { min-width: 0; overflow-wrap: anywhere; font-family: var(--e-mono); font-size: .9375rem; color: var(--e-muted); }
.domains .domains-tile__name .domains-tld { color: var(--e-fg); font-weight: 700; }
.domains .domains-tile__price { display: contents; text-align: right; font-variant-numeric: tabular-nums; line-height: 1.25rem; }
.domains .domains-tile__price > span { display: flex; flex-wrap: wrap; justify-content: flex-end; gap: .375rem; align-items: center; }
.domains .domains-tile__price strong { font-size: 1rem; font-weight: 700; }
.domains .domains-tile__price small { grid-column: 2; white-space: nowrap; font-size: .75rem; color: var(--e-muted); }
.domains .domains-tile__price .domains-renewal { grid-column: 1 / -1; }
/* The verb reads as a link, underlined while its tile is hovered; a host theme may restyle .domains-tile__verb. */
.domains .domains-tile__verb { grid-area: 2 / 1; font-size: .875rem; text-decoration: underline transparent; text-underline-offset: 2px; min-width: 0; overflow-wrap: anywhere; }
.domains .domains-tile:hover .domains-tile__verb { text-decoration-color: currentColor; }
@media (prefers-reduced-motion: no-preference) {
    .domains .domains-tile:not(:has(form)) { animation: domains-tile-wait 1.4s ease-in-out infinite alternate; }
    @keyframes domains-tile-wait { to { opacity: .45; } }
}

/* The header names the old line once. Each alternative aligns its quote and action in the same columns. */
.domains.domains-replace { max-width: 58.75rem; }
.domains.domains-replace .domains-title { overflow-wrap: anywhere; }
.domains.domains-replace .domains-register-head > a { margin-bottom: .75rem; }
.domains .domains-replace-term { display: flex; justify-content: flex-end; gap: .75rem; align-items: center; margin-bottom: 1rem; color: var(--e-muted); font-size: .875rem; }
.domains .domains-replace-term .domains-input { width: 7rem; }
.domains .domains-replacements { container-type: inline-size; border-radius: .5rem; margin: 0; padding: 0; list-style: none; }
.domains .domains-replacements:not(:has([data-domains-result]:not([hidden]))) { display: none; }
.domains :is(.domains-replace-columns, .domains-replacement) {
    display: grid; grid-template-columns: minmax(0, 1fr) max-content 8rem; align-items: center;
    gap: .375rem 1rem; padding: .75rem 1.25rem;
}
.domains .domains-replace-columns { color: var(--e-muted); font-size: .875rem; }
.domains .domains-replacement { border-top: 1px solid var(--e-line); min-height: 4.25rem; }
.domains .domains-replacement .domains-mono { overflow-wrap: anywhere; font-weight: 600; }
.domains .domains-replacement form { justify-self: end; }
.domains .domains-replace-quote { font-variant-numeric: tabular-nums; text-align: right; }
.domains .domains-replace-price { display: flex; align-items: baseline; justify-content: flex-end; gap: .375rem; }
.domains .domains-replace-quote small { display: block; color: var(--e-muted); font-size: .8125rem; }
@container (width <= 36rem) {
    .domains .domains-replace-columns { display: none; }
    .domains .domains-replacement { grid-template-columns: minmax(0, 1fr) auto; padding: .75rem; column-gap: .5rem; font-size: .875rem; }
    .domains .domains-replacement form { grid-area: 1 / 2 / 3; }
    .domains .domains-replace-quote { text-align: left; }
    .domains .domains-replace-price { flex-wrap: wrap; justify-content: flex-start; }
    .domains .domains-replace-price small { display: inline; white-space: nowrap; }
    .domains .domains-replacement .domains-btn { min-height: 2.75rem; padding-inline: .625rem; }
}
