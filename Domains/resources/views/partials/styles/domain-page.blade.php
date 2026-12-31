{{-- MIT, Copyright (c) 2026 Autonomic Engineering. The domain page: its sheet, rows, history, places and editors. Part of partials/styles, in its order. --}}
{{-- ---------- Domain page ---------- --}}
.domains .domains-crumb { font-size: .8125rem; color: var(--e-muted); margin-bottom: .5rem; }
.domains .domains-crumb a { color: var(--e-muted); text-decoration: none; }
@media (pointer: coarse), (max-width: 639px) {
    .domains .domains-crumb a { position: relative; display: inline-flex; align-items: center; min-height: 44px; }
    .domains .domains-crumb a::after { content: ""; position: absolute; inset: 0 min(0px, (100% - 44px) / 2); }
}
.domains .domains-crumb__sep { display: inline-block; width: .875rem; height: .875rem; margin: 0 .125rem; vertical-align: -2px; }
.domains .domains-crumb a:hover { color: var(--e-fg); }
.domains .domains-mono { font-family: var(--e-mono); }
.domains h1.domains-mono { font-size: clamp(1.125rem, 5vw, 1.5rem); line-height: 1.5; font-weight: 600; overflow-wrap: anywhere; }
.domains .domains-head--page ~ .domains-notice { align-items: center; margin-bottom: 1.5rem; }
.domains .domains-transfer-request { --tone: var(--e-line); margin-block: 1rem; }
.domains .domains-transfer-request .domains-notice__tx > * + * { margin-top: .5rem; }
.domains .domains-notice__tx { flex: 1; }
{{-- A notice starts with the state mark of its tone, the same hexagon as every status. --}}
.domains .domains-notice__mark { display: inline-flex; flex: none; margin-top: .1875rem; }
.domains .domains-notice__mark::before { content: ""; display: block; }
{{-- A notice about one section is a plain row at its top: the mark and one sentence, no box. --}}
.domains .domains-notice--sec { padding: .75rem 1.5rem; border: 0; border-top: 1px solid var(--e-line); border-radius: 0; font-size: inherit; }
@media (max-width: 639px) { .domains .domains-notice--sec { padding-inline: 1rem; } }
@media (max-width: 719px) {
    .domains .domains-head--page ~ .domains-notice { display: grid; grid-template-columns: auto minmax(0, 1fr); align-items: start; }
    .domains .domains-head--page ~ .domains-notice > a { grid-column: 2; justify-self: start; }
    .domains .domains-head--page ~ .domains-notice > .domains-btn { justify-self: stretch; }
}
.domains .domains-cols { display: grid; grid-template-columns: minmax(0, 1fr) 372px; gap: 2.25rem; align-items: start; }
.domains .domains-sheet { --e-field: var(--e-bg); min-width: 0; background: var(--e-panel); border: 1px solid var(--e-line); border-radius: .5rem; }
.domains .domains-sheet > .domains-panel { background: none; border: 0; border-radius: 0; }
.domains .domains-sheet > .domains-panel + .domains-panel { border-top: 1px solid var(--e-line); }
.domains :is(.domains-sheet, .domains-order-contact) .domains-panel__h { padding: 1.125rem 1.5rem .625rem; border-bottom: 0; }
.domains .domains-sheet .domains-panel__b { padding: 0; }
{{-- Prose or steps inside a sheet section line up with its heading and rows. --}}
.domains .domains-sec-body { padding: .25rem 1.5rem 1.25rem; }
.domains .domains-sec-body > * + * { margin-top: .875rem; }
@media (max-width: 639px) { .domains .domains-sec-body { padding: .25rem 1rem 1rem; } }
.domains .domains-rail { min-width: 0; }
.domains .domains-rail > .domains-panel { background: none; border: 0; border-radius: 0; }
.domains #domain-order .domains-hint { padding: 0 1.5rem 1.25rem; }
@media (max-width: 639px) { .domains #domain-order .domains-hint { padding-inline: 1rem; } }
.domains .domains-rail .domains-panel__h { display: flex; align-items: baseline; justify-content: space-between; gap: .75rem; padding: 0; margin-bottom: .75rem; border-bottom: 0; }
.domains .domains-trace { list-style: none; margin: 0; padding: 0; font-size: .875rem; }
.domains .domains-trace li { position: relative; display: grid; grid-template-columns: 1rem minmax(0, 1fr) auto; column-gap: .875rem; padding-bottom: 1rem; }
.domains .domains-trace li::before { content: ""; position: absolute; left: .46875rem; top: 1.125rem; bottom: -.125rem; width: 1px; background: var(--e-line); }
.domains .domains-trace li:last-child { padding-bottom: 0; }
.domains .domains-trace li:last-child::before { display: none; }
.domains .domains-trace b { font-weight: 500; }
{{-- A domain's history: what changed reads brighter than who and when. --}}
.domains .domains-history-title { display: block; margin-bottom: 2px; }
.domains .domains-history .domains-panel-step-d { display: block; font-size: .75rem; line-height: 1.125rem; color: var(--fg-3, var(--e-muted)); }
.domains .domains-history .domains-history-line { color: var(--e-muted); overflow-wrap: anywhere; }
.domains .domains-history-older > summary { width: fit-content; margin: .875rem 0 0 1.875rem; font-size: .8125rem; text-decoration: none; cursor: pointer; list-style: none; }
.domains .domains-history-older[open] > summary { display: none; }
.domains .domains-trace:has(+ .domains-history-older[open]) > li:last-child { padding-bottom: 1rem; }
.domains .domains-trace:has(+ .domains-history-older[open]) > li:last-child::before { display: block; }
{{-- The text keeps its column when a step has no mark. --}}
.domains .domains-trace li > div { grid-column: 2; }
{{-- A customer step with no state has no mark, so the line runs through it. --}}
.domains .domains-trace[data-piece="trace"] li:not([data-domains-tone])::before { top: 0; }
.domains .domains-panel__h { padding: 1rem 1.25rem; border-bottom: 1px solid var(--e-line); }
.domains .domains-panel__h h2, .domains .domains-card, .domains .domains-card dd { margin: 0; }
.domains .domains-rows { list-style: none; margin: 0; padding: 0; }
.domains .domains-panel__b { padding: 1rem 1.25rem; }
.domains .domains-rows > .domains-row { position: relative; display: grid; grid-template-columns: 9.75rem minmax(0, 1fr) auto; column-gap: 1rem; align-items: center; min-height: 2.75rem; padding: .5rem 1.5rem; border-top: 1px solid var(--e-line); }
{{-- The cyan edge marks a change waiting on the registrar. The page reloads when it finishes. --}}
.domains .domains-rows > .domains-row--pending { box-shadow: inset 2px 0 var(--e-prog); }
.domains .domains-row > form { display: contents; }
.domains .domains-row > dialog, .domains .domains-row > form > dialog { grid-column: 1 / -1; }
.domains .domains-row__l { display: inline-flex; flex-wrap: wrap; align-items: center; gap: .375rem; font-size: .8125rem; font-weight: 500; color: var(--e-muted); overflow-wrap: normal; }
.domains .domains-row__l > .domains-sub { flex-basis: 100%; margin-top: 0; overflow-wrap: anywhere; }
.domains .domains-row__v { min-width: 0; font-weight: 500; overflow-wrap: anywhere; }
.domains .domains-rows > .domains-row > .domains-row__full { grid-column: 1 / -1; margin-top: .5rem; }
.domains .domains-tablewrap:has(.domains-dns-inventory) { container-type: inline-size; }
.domains .domains-dns-inventory :is(th, td) { padding: .5rem .75rem; text-align: left; overflow-wrap: normal; }
.domains .domains-dns-txt { white-space: break-spaces; }
.domains .domains-dns-inventory td.domains-cell-wide { overflow-wrap: anywhere; } {{-- A value with no dot or colon (a DKIM key) wraps instead of widening the table. --}}
@container (width < 36rem) {
    .domains .domains-dns-inventory :is(th, td) { padding-inline: .375rem; }
}
.domains .domains-tablewrap:has(.domains-dns-inventory):focus-visible { outline: 2px solid var(--e-accent); outline-offset: 2px; }
@media (max-width: 639px) {
    .domains .domains-tablewrap:has(.domains-dns-inventory) { margin-inline: -.75rem; }
    .domains .domains-dns-inventory :is(th, td) { padding-inline: .25rem; }
}
@media (width < 30rem) {
    .domains .domains-tablewrap:has(.domains-dns-inventory) { margin-inline: 0; }
    .domains .domains-dns-inventory, .domains .domains-dns-inventory :is(tbody, tr) { display: block; }
    .domains .domains-dns-inventory thead { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); }
    .domains .domains-dns-inventory tbody tr { padding: .5rem; }
    .domains .domains-dns-inventory tbody tr + tr { border-top: 1px solid var(--e-line); }
    .domains .domains-dns-inventory td { display: flex; align-items: baseline; justify-content: space-between; gap: .75rem; padding: .1875rem 0; border: 0; text-align: right; }
    .domains .domains-dns-inventory td::before { content: attr(data-label); color: var(--e-muted); font: 400 .8125rem var(--font-sans, sans-serif); }
}
.domains .domains-row__a { display: flex; flex-wrap: wrap; justify-content: flex-end; align-items: center; gap: .75rem; font-size: .8125rem; font-weight: 500; }
{{-- A row without a value: the action stays at the end, on the label's line. --}}
.domains .domains-rows > .domains-row > .domains-row__l + .domains-row__a { grid-column: 2 / -1; }
{{-- Every row action is one small outlined button, whether it edits in place, opens a page or adds hosting. --}}
.domains .domains-row__a :is(.domains-a, .domains-btn) { display: inline-flex; align-items: center; min-height: 2rem; padding: 0 .75rem; border: 1px solid var(--e-line); border-radius: .375rem; background: transparent; color: var(--e-fg); font-size: .8125rem; font-weight: 500; white-space: nowrap; box-shadow: none; }
{{-- The DNS records row: one line per place that keeps records, with its state and its own button. Only the place in use reads at full strength. --}}
.domains .domains-places { grid-column: 2 / -1; display: grid; margin: 0; padding: 0; list-style: none; }
.domains .domains-places > li { display: grid; grid-template-columns: minmax(0, 12.5rem) minmax(0, 1fr) auto; column-gap: 1rem; align-items: center; min-height: 2.75rem; padding-block: .375rem; }
.domains .domains-places > li + li { border-top: 1px dashed var(--e-line); }
{{-- The Nameservers choice: only the chosen set shows what it needs and what the switch costs, and a refusal always shows. --}}
.domains .domains-choices { display: grid; min-width: 0; margin: 0; padding: 0; border: 0; }
.domains .domains-choice { display: grid; grid-template-columns: auto minmax(0, 1fr) auto; align-items: center; column-gap: .75rem; min-height: 2.75rem; border-top: 1px solid var(--e-line); cursor: pointer; }
.domains .domains-choices > .domains-choice:first-of-type { border-top: 0; }
.domains .domains-choice input { appearance: none; width: 1.125rem; height: 1.125rem; margin: 0; border: 1.5px solid var(--e-muted); border-radius: 50%; background: transparent; }
.domains .domains-choice input:checked { border-color: var(--e-accent); background: radial-gradient(circle, var(--e-accent) 0 38%, transparent 42%); }
.domains .domains-choice input:focus-visible { outline: 2px solid var(--e-accent); outline-offset: 2px; }
.domains .domains-choice__n { font-weight: 500; }
.domains .domains-choice .domains-muted { font-size: .8125rem; }
.domains .domains-choice__more { display: grid; gap: .5rem; margin: 0 0 .75rem 1.875rem; color: var(--e-muted); font-size: .875rem; }
.domains .domains-choice__more > [data-set-cost] { color: var(--e-fg); }
.domains .domains-choice__more a { font-weight: 500; }
.domains .domains-choice:not(:has(:checked)) + .domains-choice__more:not(:has(> .domains-error)), .domains .domains-choice:not(:has(:checked)) + .domains-choice__more > :not(.domains-error),
.domains .domains-owner-form:has([name="set"][value="registrar"]:checked) [data-set-risk="other"], .domains .domains-owner-form:not(:has([name="set"][value="registrar"]:checked)) [data-set-risk="registrar"] { display: none; }
.domains .domains-row__v .domains-checking.domains-sub { display: flex; align-items: center; gap: .5rem; }
.domains .domains-sub { display: block; margin-top: .1875rem; font-size: .75rem; font-weight: 400; color: var(--e-muted); }
.domains .domains-linkbtn { padding: 0; border: 0; background: none; font: inherit; cursor: pointer; }
.domains .domains-linkbtn:is(:disabled, [aria-disabled="true"]) { opacity: .5; cursor: not-allowed; }
.domains .domains-card > div { position: relative; display: flex; flex-wrap: wrap; justify-content: space-between; gap: .25rem .75rem; padding: .5rem 0; border-bottom: 1px solid var(--e-line); }
.domains .domains-card > div:last-child { border-bottom: 0; }
.domains .domains-card dt { display: inline-flex; align-items: center; gap: .375rem; font-size: .8125rem; font-weight: 500; color: var(--e-muted); overflow-wrap: normal; }
.domains .domains-card dd { flex: 1 1 7rem; min-width: 0; text-align: right; font-weight: 500; }
.domains .domains-card__a { display: flex; justify-content: flex-end; margin-top: .125rem; }
{{-- On the sheet the same facts read as rows: label, value, action. --}}
.domains .domains-sheet .domains-card > div { display: grid; grid-template-columns: 9.75rem minmax(0, 1fr); gap: 0 1rem; align-items: center; min-height: 2.75rem; padding: .5rem 1.5rem; border-top: 1px solid var(--e-line); border-bottom: 0; }
{{-- Renewal and Settings labels: one size and weight, as in the mock. --}}
.domains .domains-sheet .domains-card dt, .domains .domains-sheet .domains-row__l { font-size: inherit; font-weight: 400; }
.domains .domains-ns-list { display: flex; flex-direction: column; gap: 2px; font-size: .8125rem; overflow-wrap: anywhere; }
.domains .domains-ns-ip { margin-inline-start: .75rem; color: var(--e-muted); }
.domains .domains-sheet .domains-card dd { display: grid; grid-template-columns: minmax(0, 1fr) auto; column-gap: 1rem; align-items: center; text-align: left; font-weight: 400; }
.domains .domains-sheet .domains-card dd > * { grid-column: 1; }
.domains .domains-sheet .domains-card dd > .domains-card__a { grid-column: 2; grid-row: 1 / span 3; margin-top: 0; }
.domains .domains-sheet .domains-card dd > .domains-card__v + .domains-card__a { grid-row: 1; }
.domains .domains-missing__line { display: inline-flex; flex-wrap: wrap; align-items: center; justify-content: flex-end; gap: .25rem .375rem; }
.domains .domains-missing__line .domains-missing__fix { margin-inline-start: 0; }
.domains .domains-card .domains-missing__fix { font-size: .8125rem; }
@media (min-width: 640px) {
  .domains .domains-missing__line { flex-wrap: nowrap; white-space: nowrap; }
}
.domains .domains-edit { width: min(40rem, calc(100vw - 2rem)); }
.domains .domains-edit:not(:modal) { max-width: none; }
.domains .domains-edit__close { display: flex; justify-content: flex-end; margin-top: .75rem; }
{{-- A removal sits apart from Cancel and the primary. --}}
.domains .domains-edit__remove { margin-inline-end: auto; }
@media (max-width: 639px) {
    .domains .domains-edit__buttons:has(.domains-edit__remove) { display: grid; grid-template-columns: 1fr auto auto; }
    .domains .domains-edit__remove { grid-column: 1 / -1; justify-self: start; }
    .domains .domains-edit__remove + * { grid-column: 2; }
}
.domains .domains-glue { margin-top: 1.25rem; }
{{-- With several records each has its own buttons, so only the last row is the dialog's bar. --}}
.domains .domains-edit:modal .domains-glue:not(:last-of-type) .domains-edit__buttons { position: static; margin: 0; padding: 0; border-top: 0; }
{{-- Cancel and the primary stay in view at the bottom of a scrolling dialog. --}}
.domains .domains-edit .domains-edit__buttons { justify-content: flex-end; margin-top: 1.25rem; }
.domains .domains-edit:modal .domains-edit__buttons { position: sticky; bottom: -1.5rem; z-index: 1; margin: 1.25rem -1.5rem -1.5rem; padding: .875rem 1.5rem; border-top: 1px solid var(--e-line); background: var(--e-panel); }
.domains .domains-edit.domains-dialog-sheet .domains-edit__buttons { bottom: 0; margin: 0; padding: .875rem 1.25rem; border-top: 1px solid var(--e-line); }
.domains .domains-dialog-sheet .domains-card > div { padding: .5rem 1.25rem; }
.domains .domains-dialog-sheet form > .domains-hint:last-of-type { margin-bottom: .75rem; }
.domains .domains-dialog-sheet .domains-sub:empty { display: none; }
{{-- A record grid gets the room its columns need on a wide screen; below 720px it stacks, one record per block. --}}
.domains .domains-cols:not(:has(> .domains-rail)) { grid-template-columns: minmax(0, 1fr); }
@media (max-width: 1100px) { .domains .domains-cols { grid-template-columns: minmax(0, 1fr); } }
@media (max-width: 639px) {
    .domains .domains-sheet .domains-panel__h { padding-inline: 1rem; }
    .domains .domains-rows > .domains-row { grid-template-columns: minmax(0, 1fr) auto; padding: .5rem 1rem; }
    .domains .domains-row__l { grid-column: 1 / -1; }
    {{-- As in the mock, a row's action sits beside its label and status. Top-aligned, so a tall value (contacts, a nameserver list) doesn't pull it down. --}}
    .domains .domains-rows > .domains-row:has(> .domains-row__a) > .domains-row__l { grid-column: 1; }
    .domains .domains-rows > .domains-row > .domains-row__a { grid-column: 2; grid-row: 1 / span 2; align-self: start; }
    .domains .domains-rows > .domains-row > .domains-row__l + .domains-row__a { grid-row: 1; align-self: center; }
    {{-- An email address needs the whole width to stay on one line, so the button keeps the label's line. --}}
    .domains .domains-rows > #auth_code_email > .domains-row__v { grid-column: 1 / -1; }
    .domains .domains-rows > #auth_code_email > .domains-row__a { grid-row: 1; }
    .domains .domains-places { grid-column: 1 / -1; }
    .domains .domains-places > li { grid-template-columns: minmax(0, 1fr) auto; }
    .domains .domains-places > li > :nth-child(2) { grid-area: 2 / 1; }
    .domains .domains-places > li > .domains-row__a { grid-area: 1 / 2 / span 2; }
    .domains .domains-sheet .domains-card > div { grid-template-columns: minmax(0, 1fr); padding: .5rem 1rem; }
    {{-- Two controls beside a value leave it a sliver on a phone: the value and its line take the full width, the controls follow. --}}
    .domains .domains-sheet .domains-card dd:has(> .domains-card__a > :nth-child(2)) { grid-template-columns: minmax(0, 1fr); }
    .domains .domains-sheet .domains-card dd > .domains-card__a:has(> :nth-child(2)) { grid-column: 1; grid-row: auto; justify-content: flex-start; flex-wrap: wrap; gap: 0 1rem; margin-top: .25rem; }
    .domains .domains-row__a :is(.domains-a, .domains-btn) { min-height: 2.75rem; }
}
.domains-total{display:block;font-size:1.5rem;font-weight:600;line-height:1.25;font-variant-numeric:tabular-nums}
.domains .domains-result__price:empty{display:none}
@media(max-width:639px){
    .domains .domains-dialog-sheet .domains-card>div{display:grid;grid-template-columns:minmax(0,1fr);gap:.25rem}
    .domains .domains-dialog-sheet .domains-card dd { grid-template-columns: minmax(0, 1fr); text-align: left; }
}
