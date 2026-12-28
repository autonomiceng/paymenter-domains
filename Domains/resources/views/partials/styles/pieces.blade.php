{{-- MIT, Copyright (c) 2026 Autonomic Engineering. Page head, buttons, panels, status marks, slots and notices. Part of partials/styles, in its order. --}}
{{-- Page header --}}
.domains .domains-head { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 1rem; }
.domains .domains-title { font-family: var(--font-display, inherit); font-size: 1.75rem; line-height: 2.25rem; font-weight: 600; letter-spacing: -.015em; }
.domains .domains-lede { margin-top: .25rem; color: var(--e-muted); font-size: .9375rem; max-width: 60ch; }
.domains h2.domains-h2 { font-size: .9375rem; font-weight: 600; line-height: 1.5rem; }
.domains h3.domains-h3 { font-size: .9375rem; font-weight: 600; }


{{-- Buttons --}}
{{-- Border-box, as the app's base styles already set: one-line buttons keep their min-height; the padding gives a label that must wrap room. --}}
.domains .domains-btn { display: inline-flex; align-items: center; justify-content: center; gap: .5rem; box-sizing: border-box; min-height: 2.5rem; max-width: 100%; padding: .375rem 1rem;
    border-radius: .375rem; border: 1px solid transparent; font-size: .875rem; font-weight: 600; line-height: max(1.25rem, 1.4em); text-align: center; overflow-wrap: break-word;
    cursor: pointer; transition: background-color .15s, border-color .15s, color .15s; text-decoration: none; }
.domains .domains-btn--primary { background: var(--e-accent); color: var(--e-on-accent); transition: background-color .15s, box-shadow .15s; }
.domains .domains-btn--primary:is(:hover, :focus-visible) { background: var(--e-accent-hover); box-shadow: 0 0 14px hsl(var(--color-primary) / .35); }
.domains .domains-btn--secondary { background: var(--e-panel); border-color: var(--e-line); color: var(--e-fg); }
.domains .domains-panel .domains-btn--secondary { background: var(--e-bg); }
.domains .domains-btn--secondary:hover { border-color: color-mix(in srgb, var(--e-fg) 30%, var(--e-line)); }
.domains .domains-btn--ghost { background: transparent; color: var(--e-accent); padding-inline: .5rem; }
.domains .domains-btn--ghost:hover { background: hsl(var(--color-primary) / .08); }
.domains .domains-btn--outline-danger { background: var(--e-panel); color: var(--e-err); border-color: color-mix(in srgb, var(--e-err) 60%, transparent); }
.domains .domains-btn--outline-danger:hover { border-color: var(--e-err); }
.domains .domains-btn--danger { background: var(--e-danger); color: var(--e-on-danger); }
.domains .domains-btn--danger:hover { background: var(--e-danger-hover); }
.domains .domains-btn--sm { min-height: 2rem; padding: 0 .75rem; font-size: .8125rem; }
.domains .domains-btn:disabled, .domains .domains-btn[aria-disabled="true"] { opacity: .5; cursor: not-allowed; }
@media (pointer: coarse), (max-width: 639px) { .domains .domains-btn, .domains .domains-btn--sm { min-height: 2.75rem; } }

{{-- Panels and sections --}}
.domains .domains-panel { --e-field: var(--e-bg); background: var(--e-panel); border: 1px solid var(--e-line); border-radius: .5rem; }
.domains .domains-section { padding: 1.25rem 1.5rem; }
.domains .domains-section + .domains-section { border-top: 1px solid var(--e-line); }
@media (max-width: 639px) { .domains .domains-section { padding: 1rem; } }

{{-- Badges --}}
.domains .domains-badge { display: inline-flex; align-items: center; gap: .375rem; padding: .125rem .625rem; border-radius: 999px; font-size: .75rem;
    font-weight: 700; line-height: 1.25rem; white-space: nowrap; color: var(--e-muted); background: color-mix(in srgb, currentColor 13%, transparent); }
.domains .domains-badge::before { content: ""; width: .375rem; height: .375rem; border-radius: 50%; background: currentColor; }
.domains .domains-pill-reason { display: block; margin-top: .25rem; font-size: .75rem; line-height: 1rem; color: var(--e-muted); }
.domains .domains-tone-ok { color: var(--e-ok); }
.domains .domains-tone-prog { color: var(--e-prog); }
.domains .domains-tone-warn { color: var(--e-warn); }
.domains .domains-tone-err { color: var(--e-err); }
.domains .domains-tone-off { color: var(--e-muted); }
{{-- Status: one hexagon, its shape and tone say what the word says. --}}
.domains .domains-status { gap: .4375rem; padding: 0; border-radius: 0; font-size: inherit; font-weight: 500; line-height: inherit; background: none; --domains-mark: var(--e-muted); }
.domains .domains-status::before { width: 14px; height: 16px; flex: none; border-radius: 0; background: var(--domains-mark);
    mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 18'%3E%3Cpath d='M8 1 15 5v8l-7 4-7-4V5z' fill='none' stroke='black' stroke-width='1.4' stroke-linejoin='round'/%3E%3Cpath d='M5.6 9h4.8' stroke='black' stroke-width='1.7' stroke-linecap='round'/%3E%3C/svg%3E") center / contain no-repeat; }
.domains .domains-status.domains-tone-ok { color: var(--e-fg); --domains-mark: var(--e-ok); }
.domains .domains-status.domains-tone-prog { --domains-mark: var(--e-prog); }
.domains .domains-status.domains-tone-warn { --domains-mark: var(--e-warn); }
.domains .domains-status.domains-tone-err { --domains-mark: var(--e-err); }
.domains .domains-status.domains-tone-ok::before { mask-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 18'%3E%3Cmask id='m'%3E%3Crect width='16' height='18' fill='white'/%3E%3Cpath d='M4.9 9.3 7 11.4l4.1-4.7' fill='none' stroke='black' stroke-width='1.7' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/mask%3E%3Cpath mask='url(%23m)' d='M8 1 15 5v8l-7 4-7-4V5z' stroke='black' stroke-width='1.4' stroke-linejoin='round'/%3E%3C/svg%3E"); }
.domains .domains-status.domains-tone-prog::before { mask-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 18'%3E%3Cpath d='M8 1 15 5v8l-7 4-7-4V5z' fill='none' stroke='black' stroke-width='1.4' stroke-linejoin='round'/%3E%3Ccircle cx='8' cy='9' r='2'/%3E%3C/svg%3E"); }
.domains .domains-status.domains-tone-warn::before { mask-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 18'%3E%3Cmask id='m'%3E%3Crect width='16' height='18' fill='white'/%3E%3Cpath d='M8 5.4v4.2' stroke='black' stroke-width='1.7' stroke-linecap='round'/%3E%3Ccircle cx='8' cy='12.4' r='1.1'/%3E%3C/mask%3E%3Cpath mask='url(%23m)' d='M8 1 15 5v8l-7 4-7-4V5z' stroke='black' stroke-width='1.4' stroke-linejoin='round'/%3E%3C/svg%3E"); }
.domains .domains-status.domains-tone-err::before { mask-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 18'%3E%3Cmask id='m'%3E%3Crect width='16' height='18' fill='white'/%3E%3Cpath d='M5.7 6.7l4.6 4.6M10.3 6.7l-4.6 4.6' stroke='black' stroke-width='1.7' stroke-linecap='round'/%3E%3C/mask%3E%3Cpath mask='url(%23m)' d='M8 1 15 5v8l-7 4-7-4V5z' stroke='black' stroke-width='1.4' stroke-linejoin='round'/%3E%3C/svg%3E"); }

{{-- Panel pieces on customer pages: the same Value, Trace and head pieces staff pages draw (data-piece), with the same marks.
   A State's tone comes from data-domains-tone: ok, off, prog, warn, err. The word is --fg, grey when off, amber and red for warn and err. --}}
.domains .domains-panel-val { display: grid; justify-items: start; gap: .1875rem; min-width: 0; }
.domains .domains-panel-st, .domains .domains-trace-mark { --domains-mark: var(--e-muted); }
.domains .domains-panel-st { display: inline-flex; align-items: center; gap: .4375rem; font-weight: 500; color: var(--e-fg); }
.domains .domains-panel-st::before, .domains .domains-trace-mark::before { content: ""; width: 14px; height: 16px; flex: none; background: var(--domains-mark); mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 18'%3E%3Cpath d='M8 1 15 5v8l-7 4-7-4V5z' fill='none' stroke='black' stroke-width='1.4' stroke-linejoin='round'/%3E%3Cpath d='M5.6 9h4.8' stroke='black' stroke-width='1.7' stroke-linecap='round'/%3E%3C/svg%3E") center / contain no-repeat; }
.domains [data-domains-tone="off"] > .domains-trace-mark, .domains .domains-panel-st[data-domains-tone="off"] { color: var(--e-muted); }
.domains .domains-panel-st[data-domains-tone="ok"], .domains [data-domains-tone="ok"] > .domains-trace-mark { --domains-mark: var(--e-ok); }
.domains .domains-panel-st[data-domains-tone="prog"], .domains [data-domains-tone="prog"] > .domains-trace-mark { --domains-mark: var(--e-prog); }
.domains .domains-panel-st[data-domains-tone="warn"], .domains [data-domains-tone="warn"] > .domains-trace-mark { --domains-mark: var(--e-warn); }
.domains .domains-panel-st[data-domains-tone="err"], .domains [data-domains-tone="err"] > .domains-trace-mark { --domains-mark: var(--e-err); }
.domains .domains-panel-st[data-domains-tone="warn"], .domains [data-domains-tone="warn"] > .domains-trace-word { color: var(--e-warn); }
.domains .domains-panel-st[data-domains-tone="err"], .domains [data-domains-tone="err"] > .domains-trace-word { color: var(--e-err); }
.domains [data-domains-tone="off"] > .domains-trace-word { color: var(--e-muted); }
.domains .domains-panel-st[data-domains-tone="ok"]::before, .domains [data-domains-tone="ok"] > .domains-trace-mark::before { mask-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 18'%3E%3Cmask id='m'%3E%3Crect width='16' height='18' fill='white'/%3E%3Cpath d='M4.9 9.3 7 11.4l4.1-4.7' fill='none' stroke='black' stroke-width='1.7' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/mask%3E%3Cpath mask='url(%23m)' d='M8 1 15 5v8l-7 4-7-4V5z' stroke='black' stroke-width='1.4' stroke-linejoin='round'/%3E%3C/svg%3E"); }
.domains .domains-panel-st[data-domains-tone="prog"]::before, .domains [data-domains-tone="prog"] > .domains-trace-mark::before { mask-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 18'%3E%3Cpath d='M8 1 15 5v8l-7 4-7-4V5z' fill='none' stroke='black' stroke-width='1.4' stroke-linejoin='round'/%3E%3Ccircle cx='8' cy='9' r='2'/%3E%3C/svg%3E"); }
.domains .domains-panel-st[data-domains-tone="warn"]::before, .domains [data-domains-tone="warn"] > .domains-trace-mark::before { mask-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 18'%3E%3Cmask id='m'%3E%3Crect width='16' height='18' fill='white'/%3E%3Cpath d='M8 5.4v4.2' stroke='black' stroke-width='1.7' stroke-linecap='round'/%3E%3Ccircle cx='8' cy='12.4' r='1.1'/%3E%3C/mask%3E%3Cpath mask='url(%23m)' d='M8 1 15 5v8l-7 4-7-4V5z' stroke='black' stroke-width='1.4' stroke-linejoin='round'/%3E%3C/svg%3E"); }
.domains .domains-panel-st[data-domains-tone="err"]::before, .domains [data-domains-tone="err"] > .domains-trace-mark::before { mask-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 18'%3E%3Cmask id='m'%3E%3Crect width='16' height='18' fill='white'/%3E%3Cpath d='M5.7 6.7l4.6 4.6M10.3 6.7l-4.6 4.6' stroke='black' stroke-width='1.7' stroke-linecap='round'/%3E%3C/mask%3E%3Cpath mask='url(%23m)' d='M8 1 15 5v8l-7 4-7-4V5z' stroke='black' stroke-width='1.4' stroke-linejoin='round'/%3E%3C/svg%3E"); }
.domains .domains-head-line .domains-panel-st::before { width: 18px; height: 20px; }
.domains .domains-trace .domains-trace-mark::before { display: block; width: 12px; height: 14px; margin: .125rem auto 0; }
.domains .domains-trace-word { font-weight: 500; white-space: nowrap; }
{{-- A step that has not started yet has no state: its name is quiet. --}}
.domains .domains-trace li:not([data-domains-tone]) > div > b { font-weight: 400; color: var(--e-muted); }
.domains .domains-panel-sub { font-size: .75rem; line-height: 1.125rem; font-weight: 400; color: var(--e-muted); }
.domains .domains-panel-fact[data-domains-fact="host"], .domains .domains-panel-fact[data-domains-fact="code"] { font-family: var(--e-mono); }
{{-- Values kept from an earlier read look as they do after a good one: nameservers as .domains-ns-list, the contact's email as .domains-sub. --}}
.domains .domains-row .domains-panel-fact[data-domains-fact="host"] { font-size: .8125rem; }
.domains #contacts .domains-panel-fact[data-domains-list] > li + li { font-size: .75rem; font-weight: 400; color: var(--e-muted); }
.domains [data-domains-fact="host"] .domains-panel-sub { font-family: var(--font-sans, sans-serif); }
.domains .domains-panel-fact[data-domains-fact="money"], .domains .domains-panel-fact[data-domains-fact="count"] { font-variant-numeric: tabular-nums; }
{{-- Page head: crumbs or back link, the title with the page's actions, then the one status line. --}}
.domains .domains-head--page { display: block; }
@media (max-width: 639px) { .domains .domains-head--page .domains-title { font-size: 1.5rem; line-height: 2rem; } }
.domains .domains-head-main { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 1rem; }
.domains .domains-head-back { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; }
.domains .domains-head-line { margin-top: .375rem; }
{{-- The domain page's slots: one strip of facts under the title, a hairline between two on the same line (the clip hides the first one's). --}}
.domains .domains-head--slots { display: flex; flex-wrap: wrap; align-items: center; gap: .25rem 1rem; }
.domains .domains-head--slots > .domains-crumb { flex: 1 0 100%; }
.domains .domains-head--slots > .domains-head-main { flex: 1 1 auto; }
.domains .domains-head-detail { flex: 1 0 100%; margin: .5rem 0 0; font-size: .875rem; line-height: 1.375rem; overflow-wrap: anywhere; }
.domains .domains-slots-actions { display: flex; align-items: center; gap: 1rem; font-size: .875rem; }
.domains .domains-slots { display: flex; flex: 1 0 100%; flex-wrap: wrap; gap: .75rem 3rem; margin: .375rem 0 0; clip-path: inset(-4px); font-size: .875rem; }
.domains .domains-slots > div { position: relative; }
.domains .domains-slots > div::before { content: ""; position: absolute; inset-block: 0; inset-inline-start: -1.5rem; border-inline-start: 1px solid var(--e-line); }
.domains .domains-slots dt { color: var(--e-muted); font-size: .8125rem; line-height: 1.25rem; }
.domains .domains-slots dd { margin: 0; line-height: 1.75rem; }
.domains .domains-slots .domains-sub { max-width: 17rem; line-height: 1.125rem; }
@media (max-width: 639px) {
    .domains .domains-head--slots > .domains-head-main { flex-basis: 100%; }
    {{-- A long line wraps in its own half, so it never squeezes the slot beside it. --}}
    .domains .domains-slots { display: grid; grid-template-columns: fit-content(50%) minmax(0, 1fr); column-gap: 1rem; }
    .domains .domains-slots > div::before { content: none; }
    .domains .domains-slots > [data-domains-key="invoice"]:nth-child(odd):last-child { grid-column: 1 / -1; overflow-wrap: anywhere; }
    .domains .domains-slots:has([data-domains-key="due"] + [data-domains-key="renew_by"]) > [data-domains-key="auto_pay"] { grid-area: 2 / 2; }
    .domains .domains-slots > [data-domains-key="due"]:has(+ [data-domains-key="renew_by"]) { grid-column: 1; }
    .domains .domains-slots-actions { order: 1; flex-wrap: wrap; margin-top: .5rem; }
    .domains .domains-ns-list .domains-ns-ip { display: block; margin: 0; }
    .domains .domains-ns-list > span:has(.domains-ns-ip) + span { margin-top: .5rem; }
}
{{-- Empty list: one line and the next step, left aligned inside the list's surface. --}}
.domains .domains-list-empty { padding: 1.5rem 1.25rem; color: var(--e-muted); }
{{-- Notices --}}
.domains .domains-notice { display: flex; align-items: flex-start; gap: .75rem; padding: .875rem 1rem; border-radius: .5rem; font-size: .875rem; line-height: 1.375rem;
    border: 1px solid var(--tone, var(--e-prog)); background: transparent; }
.domains .domains-notice--ok { --tone: var(--e-ok); }
.domains .domains-notice--warn { --tone: var(--e-warn); }
.domains .domains-notice--err { --tone: var(--e-err); }
.domains .domains-notice strong { font-weight: 700; }
.domains .domains-notice ul { margin-top: .25rem; }
.domains .domains-notice--cart { display: grid; grid-template-columns: 1.375rem minmax(0, 1fr); column-gap: .75rem; padding: .875rem 1.125rem .875rem .875rem;
    border-radius: .375rem; border-left: 4px solid var(--e-prog); font-size: .9375rem; background: color-mix(in srgb, var(--e-prog) 12%, transparent); }
.dark .domains .domains-notice--cart { background: color-mix(in srgb, var(--e-prog) 9%, transparent); }
.domains .domains-notice__ic { display: grid; place-items: center; width: 1.375rem; height: 1.375rem; border-radius: 50%; background: var(--e-prog); color: var(--e-bg); }
.domains .domains-notice__ic svg { width: 1rem; height: 1rem; fill: none; stroke: currentColor; stroke-width: 2.2; stroke-linecap: round; }
.domains .domains-notice .domains-notice__title { display: block; font: 600 1rem/1.375rem var(--font-display, inherit); }
.domains .domains-notice--cart p { margin-top: .125rem; }
@media (max-width: 40rem) { .domains .domains-notice--cart { padding: .75rem .875rem .75rem .75rem; } }
.domains .domains-https.domains-notice { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: .5rem .75rem; border-top: 0; border-bottom: 1px solid var(--e-line); }
.domains .domains-https p { grid-column: 1 / -1; font-size: .84375rem; line-height: 1.1875rem; } .domains .domains-https p a { white-space: nowrap; } .domains .domains-https p .domains-i { display: inline; vertical-align: -.1875em; margin-left: .125rem; }
.domains .domains-https > a { grid-area: 1 / 2; justify-self: start; display: inline-flex; align-items: center; gap: .25rem; min-height: 1.5rem; font-weight: 500; }
.domains .domains-https > a:not(:hover) { text-decoration: none; }
@media (max-width: 639px), (pointer: coarse) { .domains .domains-https > a { grid-area: auto / 1; min-height: 2.75rem; } }
.domains-was { margin-right: .625rem; color: hsl(var(--color-muted)); font: 400 .9375rem/1 var(--font-sans, inherit); letter-spacing: 0; text-decoration-thickness: 1px; }
.domains .domains-testbar { display: flex; align-items: center; gap: .5rem; padding: .5rem .875rem; font-size: .8125rem; border-radius: .5rem;
    color: var(--e-warn); border: 1px dashed color-mix(in srgb, var(--e-warn) 55%, transparent); background: color-mix(in srgb, var(--e-warn) 7%, transparent); }
.domains .domains-testbar span { color: var(--e-fg); }
