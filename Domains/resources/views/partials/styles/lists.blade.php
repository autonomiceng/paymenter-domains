{{-- MIT, Copyright (c) 2026 Autonomic Engineering. Toolbar, tabs and pager, record editors, the domains list and its tags. Part of partials/styles, in its order. --}}
{{-- Toolbar, tabs and pager --}}
.domains .domains-toolbar { display: flex; flex-wrap: wrap; align-items: center; gap: 0 1.5rem; min-height: 3.5rem; padding: 0 1.25rem; border-bottom: 1px solid var(--e-line); }
.domains .domains-toolbar .domains-tabs { align-self: stretch; border-bottom: 0; }
.domains .domains-toolbar .domains-tab { padding-block: 0; }
.domains .domains-tabs { display: flex; flex: 1; gap: 1.5rem; min-width: 0; border-bottom: 1px solid var(--e-line); overflow-x: auto; scrollbar-width: none; }
.domains .domains-tab { display: inline-flex; flex-shrink: 0; align-items: center; justify-content: center; gap: .5rem; min-width: 2.75rem; padding: .5625rem 0; font-size: .875rem; font-weight: 500; color: var(--e-muted); white-space: nowrap; }
.domains .domains-tab:hover, .domains .domains-tab[aria-current="true"] { color: var(--e-fg); }
.domains .domains-tab[aria-current="true"] { box-shadow: inset 0 -2px 0 var(--e-accent); }
{{-- The filled count pill every panel tab row uses (DESIGN.md Panels, Tabs); the current tab's pill is a step brighter.
   Muted text moves a little toward the foreground so the small count keeps 4.5:1 on the fill in both themes. --}}
.domains .domains-tab small { min-width: 1.25rem; height: 1.25rem; padding: 0 .375rem; border-radius: 999px; background: color-mix(in srgb, var(--e-fg) 8%, transparent); font-size: .75rem; font-weight: 500; line-height: 1.25rem; font-variant-numeric: tabular-nums; text-align: center; color: color-mix(in srgb, var(--e-muted) 85%, var(--e-fg)); }
.domains .domains-tab[aria-current="true"] small { background: color-mix(in srgb, var(--e-fg) 14%, transparent); color: var(--e-fg); }
.domains .domains-foot { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .75rem; min-height: 3.5rem; padding: .625rem 1.25rem; border-top: 1px solid var(--e-line); font-size: .8125rem; color: var(--fg-3, var(--e-muted)); }
.domains .domains-per { display: inline-flex; align-items: center; gap: .5rem; white-space: nowrap; }
.domains .domains-per .domains-input { width: auto; min-height: 1.875rem; }
.domains .domains-pages { display: inline-flex; gap: .125rem; }
.domains .domains-pages > * { display: grid; place-items: center; min-width: 1.875rem; height: 1.875rem; }
.domains .domains-pages a:hover, .domains .domains-pages a[aria-current] { color: var(--e-fg); }
.domains .domains-pages a[aria-current] { box-shadow: inset 0 -2px 0 var(--e-accent); }
@media (max-width: 639px) {
    .domains :is(.domains-toolbar, .domains-foot, .domains-list-empty) { padding-inline: 1rem; }
    .domains .domains-toolbar .domains-tabs { flex-basis: calc(100% + 2rem); min-height: 3rem; margin-inline: -1rem; padding-inline: 1rem; border-bottom: 1px solid var(--e-line); }
    .domains .domains-pages > * { min-width: 2.75rem; height: 2.75rem; }
}
.domains .domains-filter { position: relative; width: 16rem; max-width: 100%; margin-block: .75rem; }
.domains .domains-filter .domains-input { width: 100%; min-height: 2rem; padding-block: 0; padding-left: 2rem; background: var(--e-bg); }
.domains .domains-filter svg { position: absolute; left: .625rem; top: 50%; width: .875rem; height: .875rem; transform: translateY(-50%); fill: none; stroke: var(--e-muted); stroke-width: 1.5; stroke-linecap: round; pointer-events: none; }
@media (max-width: 639px) { .domains .domains-filter { flex-basis: 100%; } }

{{-- Record editors share the table overflow and input focus rules. --}}
.domains .domains-dns-row { display: grid; grid-template-columns: minmax(0, 5fr) 4.5rem minmax(0, 6fr) 4rem; gap: .25rem 1rem; align-items: center; min-height: 3.25rem; padding: .625rem 1.5rem; border-top: 1px solid var(--e-line); font-size: .875rem; }
.domains .domains-dns-row > :last-child { text-align: end; }
.domains .domains-dns-head { min-height: 2.25rem; padding-block: .375rem; color: var(--e-muted); font-size: .78125rem; }
.domains .domains-dns-row--pending { box-shadow: inset 2px 0 var(--e-accent); }
.domains .domains-dns-row .domains-btn[aria-disabled="true"] { opacity: .45; }
.domains .domains-dns-state { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: .25rem 1.5rem; align-items: center; padding: 1.125rem 1.5rem; font-size: .9375rem; line-height: 1.5rem; }
.domains .domains-dns-state .domains-panel-st { font-weight: 600; vertical-align: bottom; }
.domains .domains-dns-state [data-management-waiting] { grid-column: 1 / -1; }
.domains .domains-dns-read { display: flex; flex-wrap: wrap; align-items: center; gap: .25rem 1rem; font-size: .875rem; }
.domains .domains-dns-read:only-child { grid-column: 1 / -1; }
.domains .domains-dns-state:not(:has(*)) { display: none; }
{{-- Previous and new nameservers, one name per line: side by side, one under the other on a phone. --}}
.domains .domains-dns-servers { grid-column: 1 / -1; display: grid; grid-template-columns: repeat(2, minmax(0, max-content)); gap: .875rem 3.5rem; margin-top: .75rem; }
.domains .domains-dns-servers dt { margin-bottom: .25rem; font-size: .8125rem; color: var(--e-muted); }
.domains .domains-dns-none { padding: .875rem 1.5rem 1.375rem; border-top: 1px solid var(--e-line); font-size: .875rem; color: var(--e-muted); }
.domains .domains-dns-removal { padding-inline: 1.5rem; border-top: 1px solid var(--e-line); font-size: .875rem; line-height: 1.375rem; }
.domains .domains-dns-removal summary { display: flex; justify-content: space-between; align-items: center; gap: 1rem; min-height: 3.25rem; cursor: pointer; list-style: none; font-weight: 600; }
.domains .domains-dns-removal summary::-webkit-details-marker { display: none; }
.domains .domains-dns-removal summary::after { content: ""; width: .5rem; height: .5rem; flex: none; margin-inline-end: .25rem; border: solid currentColor; border-width: 0 1.5px 1.5px 0; transform: rotate(45deg); }
.domains .domains-dns-removal[open] summary::after { transform: rotate(225deg); }
.domains .domains-dns-removal summary:focus-visible { outline-offset: -2px; }
.domains .domains-dns-removal > div { display: grid; gap: .75rem; padding-bottom: 1.25rem; color: var(--e-muted); }
.domains .domains-dns-removal li { display: flex; align-items: baseline; gap: .75rem; }
.domains .domains-dns-removal li span { color: var(--e-fg); }
.domains .domains-dns-form { padding: 1.125rem 1.5rem 1.25rem; border-top: 1px solid var(--e-line); background: color-mix(in srgb, var(--e-accent) 4%, transparent); }
.domains .domains-dns-form h2 { margin-bottom: .875rem; font-size: .9375rem; font-weight: 600; }
.domains .domains-dns-form > :is(.domains-error, [data-dns-comparison]) { margin: 0 0 .875rem; }
.domains .domains-dns-grid { display: grid; grid-template-columns: repeat(12, minmax(0, 1fr)); gap: .875rem 1rem; align-items: start; }
.domains .domains-dns-grid > div { grid-column: span var(--w); }
.domains .domains-dns-form .domains-error { font-size: .8125rem; line-height: 1.1875rem; font-weight: 400; }
.domains .domains-dns-name { min-height: 1.125rem; color: var(--e-fg); overflow-wrap: anywhere; } {{-- Its place is kept while empty, so the form does not jump. --}}
.domains .domains-dns-grid:has(option[value=iodef]:checked) [data-caa-hint=issue], .domains .domains-dns-grid:not(:has(option[value=iodef]:checked)) [data-caa-hint=iodef] { display: none; }
.domains .domains-dns-grid textarea { min-height: 2.5rem; line-height: 1.375rem; resize: none; overflow-wrap: anywhere; }
.domains .domains-dns-form .domains-buttons { justify-content: flex-end; margin-top: 1.125rem; }
.domains .domains-dns-delete { margin-inline-end: auto; }
.domains .domains-dns-form .domains-dns-delete { color: var(--e-err); border-color: color-mix(in srgb, var(--e-err) 55%, transparent); }
@media (max-width: 639px) {
    .domains .domains-dns-head { display: none; }
    .domains .domains-dns-row { grid-template-columns: minmax(0, 1fr) auto; padding: .75rem 1rem; }
    .domains .domains-dns-row > :nth-child(2) { text-align: end; color: var(--e-muted); }
    .domains .domains-dns-state { grid-template-columns: minmax(0, 1fr); padding-inline: 1rem; }
    .domains .domains-dns-servers { grid-template-columns: minmax(0, 1fr); }
    .domains :is(.domains-dns-form, .domains-dns-none, .domains-dns-removal) { padding-inline: 1rem; }
    .domains .domains-dns-grid > div { grid-column: 1 / -1; }
    .domains .domains-dns-grid > .domains-dns-half { grid-column: span 6; }
    .domains .domains-dns-grid > .domains-dns-third { grid-column: span 4; }
    .domains .domains-dns-form .domains-input { min-height: 2.75rem; }
}
.domains .domains-record-card { border: 1px solid var(--e-line); border-radius: .5rem; padding: .75rem 1rem; margin-block: .75rem; }
.domains #history td[data-label="Change"] { overflow-wrap: normal; }
.domains #history td[data-label="Date"] { white-space: nowrap; }
.domains .domains-record-value { white-space: nowrap; overflow-wrap: normal; overflow-x: auto; max-width: 100%; }
.domains .domains-wrap { overflow-wrap:anywhere; word-break:normal; white-space:normal; }
{{-- Domains list: the whole row opens the domain; a fix link inside a cell stays clickable above it. --}}
.domains .domains-linkrow { position:relative; }
.domains .domains-row-link::after { content:""; position:absolute; inset:0; }
.domains .domains-row-link:focus-visible { outline:none; }
.domains .domains-linkrow:is(:hover, :focus-within) td { background: color-mix(in srgb, var(--e-accent) 10%, transparent); }
{{-- Keep cell actions above the stretched domain link. --}}
.domains .domains-linkrow :is(.domains-missing__fix, .domains-btn, .domains-a) { position:relative; z-index:1; }
.domains .domains-list .domains-btn { display:flex; width:fit-content; margin-top:.375rem; }
.domains .domains-list .domains-domain { font-family: var(--e-mono); font-weight:500; text-decoration:none; }
.domains .domains-list .domains-domain:hover { text-decoration:underline; }
.domains .domains-list td { vertical-align:top; }
.domains .domains-cell-main { display:block; }
.domains .domains-cell-sub, .domains .domains-list .domains-missing__cause, .domains .domains-list .domains-missing__fix { display:block; margin:.2rem 0 0; font-size:.75rem; color:var(--e-muted); }
.domains .domains-list .domains-missing__fix { color:var(--e-accent); }
.domains .domains-cell-sub .domains-missing { font-weight:500; }
.domains .domains-tone-text-warn { color: var(--e-warn); }
.domains .domains-tone-text-err { color: var(--e-err); }
.domains .domains-edit--behind { visibility: hidden; }
.domains .domains-edit--behind [data-confirm-dialog] { visibility: visible; }
.domains .domains-badge { white-space:normal; }
{{-- A record's Delete stays one word in the narrow last column. --}}
.domains .domains-missing { display:inline-flex; align-items:center; gap:.375rem; color: var(--e-err); font-weight:600; }
.domains .domains-missing--calm { color:var(--e-muted); font-weight:500; }
.domains .domains-missing__cause { margin-inline-start:.5rem; color:var(--e-muted); }
.domains .domains-missing__fix { margin-inline-start:.5rem; white-space:nowrap; }
{{-- Demo tag: a neutral tag. Wraps as one unit after the name. The Test variant has the same shape. --}}
.domains .domains-demo-tag { display: inline-flex; align-items:center; height:18px; padding:0 6px; margin-inline-start:8px; border-radius:4px;
    font-size:11px; font-weight:500; line-height:1; white-space: nowrap; vertical-align:2px; cursor:help; }
@include('domains::partials.demo-tag-colors')
.domains a:focus-visible,.domains summary:focus-visible { outline:2px solid var(--e-accent);outline-offset:3px; }
.domains fieldset{min-width:0}.domains .domains-checkbox{overflow-wrap:anywhere}
.domains .domains-list-pay{display:flex;align-items:center;gap:.75rem;margin-top:.375rem}
.domains-name-cell{min-width:11rem}.domains-name-cell .domains-domain{display:inline-block}
@media(max-width:719px){.domains-stackable .domains-name-cell{min-width:0;grid-column:1}.domains-stackable td.domains-cell-wide{grid-column:1/-1}.domains-list td.domains-end{grid-column:2;grid-row:1}}
