{{-- MIT, Copyright (c) 2026 Autonomic Engineering. Tables, and how their rows stack on a phone. Part of partials/styles, in its order. --}}
{{-- Tables --}}
.domains > .domains-head--page + [data-piece="table"] { margin-top: 2rem; }
.domains .domains-tablewrap { overflow-x: auto; }
.domains table.domains-tbl { width: 100%; border-collapse: separate; border-spacing: 0; font-size: .875rem; }
.domains .domains-tbl th { text-align: left; font-weight: 600; font-size: .75rem; color: var(--e-muted); padding: .625rem 1rem; border-bottom: 1px solid var(--e-line); white-space: nowrap; }
.domains .domains-tbl th a { display: inline-flex; align-items: center; gap: .25rem; color: inherit; }
.domains .domains-tbl th a:hover, .domains .domains-tbl th[aria-sort$="ending"] a { color: var(--e-fg); }
.domains .domains-tbl th a svg { width: .625rem; height: .875rem; fill: none; stroke: currentColor; stroke-width: 1.5; stroke-linecap: round; stroke-linejoin: round; opacity: .55; }
.domains .domains-tbl th[aria-sort$="ending"] a svg { opacity: 1; }
.domains .domains-tbl th[aria-sort="ascending"] .down, .domains .domains-tbl th[aria-sort="descending"] .up { display: none; }
{{-- The customer list keeps the host's list measures: 1040px wide, 36px heads at 12.5px, the name 42% so Status starts at one place, 20px from the edges. --}}
.domains:has(> [data-piece="table"]) { max-width: 65rem; }
.domains .domains-list th { height: 2.25rem; padding-block: 0; font-size: .78125rem; font-weight: 500; color: var(--fg-3, var(--e-muted)); }
{{-- Every column but the last has its share, so a tab, a search or one row leaves each where Current has it. --}}
.domains .domains-list th:first-child { width: 42%; }
.domains .domains-list th:nth-child(2):not(:last-child) { width: 23.1%; }
.domains .domains-list th:nth-child(3) { width: 18.4%; }
@media (min-width: 640px) { .domains .domains-list :is(th, td):first-child { padding-left: 1.25rem; } }
{{-- A tab or search without rows: the heads stay and the one row is the empty line, its link quiet as in the host's lists. --}}
.domains .domains-list tr > .domains-list-none, .domains .domains-list tr:hover > .domains-list-none { padding: 0; background: none; }
.domains .domains-list-none .domains-a { font-size: .8125rem; }
.domains .domains-list-none .domains-a:not(:hover) { text-decoration: none; }
.domains .domains-tbl td { padding: .875rem 1rem; border-bottom: 1px solid var(--e-line); vertical-align: middle; }
.domains .domains-tbl tbody tr:last-child td { border-bottom: 0; }
.domains .domains-tbl tbody tr:hover td { background: color-mix(in srgb, var(--e-line) 22%, transparent); }
.domains .domains-tbl .domains-end { text-align: right; }
.domains .domains-domain, .domains .domains-num .domains-domain { font-variant-numeric: normal; }
.domains .domains-domain { font-weight: 700; letter-spacing: -.005em; color: var(--e-fg); }
.domains a.domains-domain:hover { color: var(--e-accent); }
@media (max-width: 719px) {
    .domains table.domains-tbl.domains-stackable, .domains .domains-stackable tbody { display: block; }
    .domains .domains-stackable thead { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); }
    .domains .domains-list thead, .domains .domains-list td:empty { display: none; }
    .domains .domains-list-none .domains-list-empty { padding: 0; }
    .domains .domains-stackable tr { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: .375rem .75rem; padding: .875rem 1rem; border-bottom: 1px solid var(--e-line); }
    .domains .domains-stackable tbody tr:last-child { border-bottom: 0; }
    .domains .domains-stackable td { display: block; padding: 0; border: 0; }
    .domains .domains-stackable tbody tr:hover td { background: none; }
    .domains .domains-stackable td[data-label]::before { content: attr(data-label) " "; color: var(--e-muted); font-size: .75rem; }
    .domains .domains-stackable .domains-cell-wide { grid-column: 1 / -1; }
    .domains .domains-stackable .domains-end { text-align: left; }
    .domains .domains-head-actions { flex-wrap: nowrap; gap: .5rem; }
    .domains .domains-head-actions .domains-btn { min-width: 0; padding-inline: .625rem; font-size: .8125rem; }
    {{-- The host's phone row: the name, then the status opposite its dates. --}}
    .domains .domains-list tr { grid-template-columns: minmax(min-content, 1fr) auto; gap: .25rem .5rem; padding-block: .75rem; }
    .domains .domains-list .domains-name-cell { grid-column: 1 / -1; }
    .domains .domains-list td[data-label] { display: flex; flex-wrap: wrap; align-items: baseline; justify-content: flex-end; gap: 0 .375rem; grid-column: 2; text-align: right; }
    .domains .domains-list td[data-label="Status"] { display: block; grid-column: 1; grid-row: 2 / span 2; text-align: left; }
    .domains .domains-list td[data-label="Status"]::before { content: none; }
    .domains .domains-list .domains-panel-st { white-space: nowrap; }
    .domains .domains-list td[data-label]:not([data-label="Status"]) > .domains-panel-val { display: flex; flex-wrap: wrap; justify-content: flex-end; align-items: baseline; gap: 0 .375rem; }
    .domains .domains-list td[data-label] :is(.domains-panel-sub, .domains-cell-sub) { margin: 0; font-size: .8125rem; }
    .domains .domains-list td[data-label="Status"] :is(.domains-panel-sub, .domains-cell-sub) { margin-top: .1875rem; }
    .domains .domains-list td[data-label]::before { font-size: .8125rem; }
    .domains .domains-list td[data-label]:not(:has(*)) { display: none; }
}
