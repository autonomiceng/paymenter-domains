/* Registration results share their column sizes with the header, then stack inside the available width. */
.domains.domains-registration :is(.domains-search-label, .domains-searchbar, .domains-endings),
.domains .domains-price-search .domains-searchbar { max-width: 45rem; }
.domains .domains-search-label { display: flex; align-items: center; justify-content: space-between; gap: .75rem; font-size: .875rem; }
.domains .domains-search-label label { font-weight: 600; }
.domains .domains-search-label a:not(:hover), .domains.domains-registration .domains-store-head > a:not(:hover) { text-decoration: none; }
.domains .domains-price-filter { display: flex; flex-wrap: wrap; align-items: center; gap: .75rem; }
.domains .domains-price-filter .domains-input { width: min(18rem, 100%); }
.domains.domains-registration .domains-fine { margin-top: .75rem; }
.domains.domains-registration [data-register-none] { margin-top: 1rem; }
.domains .domains-register-results {
    container-type: inline-size;
    --register-columns: minmax(0, 2fr) minmax(0, .9fr) minmax(0, .75fr) minmax(0, 1.2fr) minmax(8rem, .8fr);
}
.domains .domains-register-results :is(.domains-register-columns, .domains-result) {
    display: grid; grid-template-columns: var(--register-columns); gap: .375rem 1.25rem; padding-inline: 1.25rem;
}
.domains .domains-register-columns { padding-block: .5rem; color: var(--e-muted); font-size: .8125rem; }
.domains .domains-register-results .domains-result {
    grid-template-areas: "name years total renewal action" "status years total renewal action" "note note note note note";
    align-items: start; padding-block: 1rem; border-top: 1px solid var(--e-line);
}
.domains .domains-register-results .domains-result:has(.domains-btn--primary) { background: color-mix(in srgb, var(--e-bg) 40%, transparent); }
.domains .domains-register-results .domains-result__name { grid-area: name; font-family: var(--e-mono); font-weight: 400; letter-spacing: 0; }
.domains .domains-register-results .domains-result__name .domains-tld { color: inherit; font-weight: 700; }
.domains .domains-register-results .domains-result__status { grid-area: status; }
.domains .domains-register-results .domains-result__price { grid-area: total; }
.domains .domains-register-results .domains-result__price small { margin-top: .25rem; }
.domains .domains-register-results .domains-result__action { grid-area: action; align-self: start; justify-content: stretch; width: auto; min-width: 0; }
.domains .domains-register-results .domains-result__action:has(> *) { width: 100%; }
.domains .domains-register-results .domains-result__action:not(:has(> *)) { display: none; }
.domains .domains-register-results .domains-result__note { grid-area: note; }
.domains .domains-register-years { grid-area: years; }
.domains .domains-register-years .domains-input { min-height: 2.5rem; }
.domains .domains-register-renewal { grid-area: renewal; }
.domains .domains-register-for { display: none; }
@container (min-width: 49.001rem) {
    .domains .domains-register-years > :is(label, span) { position: absolute; clip-path: inset(50%); }
}
@container (max-width: 49rem) {
    .domains .domains-register-results .domains-register-columns { display: none; }
    .domains .domains-register-results .domains-result {
        grid-template: "name name" "status action" "total total" "note note" / minmax(0, 1fr) minmax(0, 1fr);
    }
    .domains .domains-register-results .domains-result:has(.domains-register-years) {
        grid-template-areas: "name name" "status status" "total total" "renewal renewal" "years action" "note note";
    }
    .domains .domains-register-columns + .domains-result { border-top: 0; }
    .domains .domains-register-results .domains-result__price { text-align: left; }
    .domains .domains-register-results .domains-result:has(.domains-register-years) .domains-result__action { align-self: end; }
    .domains .domains-register-for { display: inline; }
    .domains .domains-register-renewal { color: var(--e-muted); }
    .domains .domains-register-years > :is(label, span) { display: block; color: var(--e-muted); font-size: .8125rem; }
    .domains .domains-register-years > div { min-height: 2.75rem; display: flex; align-items: center; }
    .domains .domains-register-years .domains-input { min-height: 2.75rem; }
}
