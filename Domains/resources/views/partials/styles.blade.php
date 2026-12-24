{{-- Adapted from Enom 444f31c; MIT, Copyright (c) 2026 Autonomic Engineering. --}}
@once
<style>
/* ---------- Client area ---------- */
.domains {
    --e-fg: hsl(var(--color-base));
    --e-muted: hsl(var(--color-muted));
    --e-line: hsl(var(--color-neutral));
    --e-bg: hsl(var(--color-background));
    --e-panel: hsl(var(--color-background-secondary));
    --e-accent: hsl(var(--color-primary));
    --e-field: var(--e-panel);
    --e-ok: color-mix(in srgb, hsl(var(--color-success)) 70%, black);
    --e-prog: color-mix(in srgb, hsl(var(--color-info)) 75%, black);
    --e-warn: color-mix(in srgb, hsl(var(--color-warning)) 78%, black);
    --e-err: color-mix(in srgb, hsl(var(--color-error)) 80%, black);
    --e-mono: var(--font-mono, ui-monospace, SFMono-Regular, Menlo, Consolas, monospace);
    max-width: 72rem; margin-inline: auto; color: var(--e-fg); overflow-wrap: anywhere;
}
/* The host page sets the width and alignment: beside a signed-in sidebar that is the whole column, left aligned like the
   dashboard; a guest page keeps the host's centred container. The wrapper never centres or caps itself. */
.domains { max-width: none; margin-inline: 0; }
.dark .domains {
    --e-ok: color-mix(in srgb, hsl(var(--color-success)) 80%, white);
    --e-prog: color-mix(in srgb, hsl(var(--color-info)) 80%, white);
    --e-warn: color-mix(in srgb, hsl(var(--color-warning)) 85%, white);
    --e-err: color-mix(in srgb, hsl(var(--color-error)) 82%, white);
}
/* Text on filled buttons. A theme's own --on-primary or --on-danger wins (for example, a host theme that sets --on-primary).
   Otherwise the text is black or white, whichever contrasts more with the fill. Both give the same ratio at
   relative luminance sqrt(.0525) - .05 = .1791287848; round(up) turns the distance from it into exactly 0 or 1,
   never a grey in between, so the pick is always at least 4.58:1. A theme's inverted text colour is
   not used: stock Paymenter dark sets it to grey. Hover moves the fill away from the text, never toward it.
   Without relative colours or round() the text is black (AA on stock Paymenter fills) and hover keeps the fill. */
.domains, .domains-dialog {
    --e-danger: hsl(var(--color-error));
    --e-on-accent: var(--on-primary, #000);
    --e-on-danger: var(--on-danger, #000);
    --e-accent-hover: var(--e-accent);
    --e-danger-hover: var(--e-danger);
}
.domains-dialog { --e-accent: hsl(var(--color-primary)); }
@supports (color: color(from red srgb-linear round(up, r, 1) g b)) {
    .domains, .domains-dialog {
        --e-on-accent: var(--on-primary, color(from var(--e-accent) srgb-linear
            round(up, .1791287848 - (.2126 * r + .7152 * g + .0722 * b), 1)
            round(up, .1791287848 - (.2126 * r + .7152 * g + .0722 * b), 1)
            round(up, .1791287848 - (.2126 * r + .7152 * g + .0722 * b), 1) / 1));
        --e-on-danger: var(--on-danger, color(from var(--e-danger) srgb-linear
            round(up, .1791287848 - (.2126 * r + .7152 * g + .0722 * b), 1)
            round(up, .1791287848 - (.2126 * r + .7152 * g + .0722 * b), 1)
            round(up, .1791287848 - (.2126 * r + .7152 * g + .0722 * b), 1) / 1));
        --e-accent-hover: color-mix(in srgb, var(--e-accent) 85%, color(from var(--e-on-accent) srgb-linear
            round(up, .1791287848 - (.2126 * r + .7152 * g + .0722 * b), 1)
            round(up, .1791287848 - (.2126 * r + .7152 * g + .0722 * b), 1)
            round(up, .1791287848 - (.2126 * r + .7152 * g + .0722 * b), 1) / 1));
        --e-danger-hover: color-mix(in srgb, var(--e-danger) 85%, color(from var(--e-on-danger) srgb-linear
            round(up, .1791287848 - (.2126 * r + .7152 * g + .0722 * b), 1)
            round(up, .1791287848 - (.2126 * r + .7152 * g + .0722 * b), 1)
            round(up, .1791287848 - (.2126 * r + .7152 * g + .0722 * b), 1) / 1));
    }
}
.domains [hidden] { display: none !important; }
.domains > * + * { margin-top: 1.5rem; }
/* Each view's style tag comes first, so the first thing shown starts at the top like the host page's own title. */
.domains > style:first-child + * { margin-top: 0; }
.domains :is(a, button, input, select, textarea, summary):focus-visible { outline: 2px solid var(--e-accent); outline-offset: 2px; }
.domains .domains-i { width: 1rem; height: 1rem; flex: none; }
.domains .domains-muted { color: var(--e-muted); }
.domains .domains-small { font-size: .8125rem; line-height: 1.25rem; }
.domains .domains-num { font-variant-numeric: tabular-nums; }
.domains .domains-nowrap { white-space: nowrap; }
.domains .domains-a { color: var(--e-accent); font-weight: 500; text-decoration: underline; text-underline-offset: 3px; }
/* Standalone action links stay plain until hovered (domains-a--alone marks one in markup); links inside a sentence are underlined. */
.domains .domains-a--alone { text-decoration: none; }
.domains .domains-row__a .domains-a:has(.domains-i) { display: inline-flex; align-items: center; gap: .375rem; }
.domains .domains-row__a .domains-a, .domains .domains-card dd > .domains-a, .domains .domains-card__a .domains-a, .domains .domains-linkbtn { text-decoration: none; }
.domains .domains-a:hover { text-decoration: underline; }
@media (pointer: coarse), (max-width: 639px) { .domains .domains-row__a .domains-a, .domains .domains-card__a .domains-a, .domains .domains-linkbtn { display: inline-flex; align-items: center; min-height: 2.75rem; } }
.domains .domains-row__a .domains-a:hover { text-decoration: none; }
.domains .domains-back { display: inline-flex; align-items: center; gap: .25rem; font-size: .875rem; color: var(--e-muted); min-height: 2rem; }
.domains .domains-back:hover { color: var(--e-fg); }
.domains .domains-stack > * + * { margin-top: 1rem; }
.domains .domains-row { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem .75rem; }
.domains-sr, .domains .domains-sr, .domains .domains-choice__more > .domains-label { position: absolute !important; width: 1px !important; height: 1px !important; padding: 0 !important; margin: -1px !important; border: 0 !important; overflow: hidden !important; clip: rect(0 0 0 0) !important; clip-path: inset(50%) !important; white-space: nowrap !important; }

/* Page header */
.domains .domains-head { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 1rem; }
.domains .domains-title { font-family: var(--font-display, inherit); font-size: 1.75rem; line-height: 2.25rem; font-weight: 600; letter-spacing: -.015em; }
.domains .domains-lede { margin-top: .25rem; color: var(--e-muted); font-size: .9375rem; max-width: 60ch; }
.domains h2.domains-h2 { font-size: .9375rem; font-weight: 600; line-height: 1.5rem; }
.domains h3.domains-h3 { font-size: .9375rem; font-weight: 600; }

@media (max-width: 639px) { .domains .domains-head > .domains-btn--ghost { margin-left: -.5rem; } }
/* Phones: a long domain name stays a two-line-at-most title above its controls, not an oversized heading. */
@media (max-width: 639px) { .domains .domains-ph .domains-title { font-size: 1.375rem; line-height: 1.875rem; } }

/* Buttons */
/* Border-box, as the app's base styles already set: one-line buttons keep their min-height; the padding gives a label that must wrap room. */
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

/* Panels and sections */
.domains .domains-panel { --e-field: var(--e-bg); background: var(--e-panel); border: 1px solid var(--e-line); border-radius: .5rem; }
.domains .domains-section { padding: 1.25rem 1.5rem; }
.domains .domains-section + .domains-section { border-top: 1px solid var(--e-line); }
@media (max-width: 639px) { .domains .domains-section { padding: 1rem; } }

/* Badges */
.domains .domains-badge { display: inline-flex; align-items: center; gap: .375rem; padding: .125rem .625rem; border-radius: 999px; font-size: .75rem;
    font-weight: 700; line-height: 1.25rem; white-space: nowrap; color: var(--e-muted); background: color-mix(in srgb, currentColor 13%, transparent); }
.domains .domains-badge::before { content: ""; width: .375rem; height: .375rem; border-radius: 50%; background: currentColor; }
.domains .domains-pill-reason { display: block; margin-top: .25rem; font-size: .75rem; line-height: 1rem; color: var(--e-muted); }
.domains .domains-tone-ok { color: var(--e-ok); }
.domains .domains-tone-prog { color: var(--e-prog); }
.domains .domains-tone-warn { color: var(--e-warn); }
.domains .domains-tone-err { color: var(--e-err); }
.domains .domains-tone-off { color: var(--e-muted); }
/* Status: one hexagon, its shape and tone say what the word says. */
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

/* Panel pieces on customer pages: the same Value, Trace and head pieces staff pages draw (data-piece), with the same marks.
   A State's tone comes from data-domains-tone: ok, off, prog, warn, err. The word is --fg, grey when off, amber and red for warn and err. */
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
/* A step that has not started yet has no state: its name is quiet. */
.domains .domains-trace li:not([data-domains-tone]) > div > b { font-weight: 400; color: var(--e-muted); }
.domains .domains-panel-sub { font-size: .75rem; line-height: 1.125rem; font-weight: 400; color: var(--e-muted); }
.domains .domains-panel-fact[data-domains-fact="host"], .domains .domains-panel-fact[data-domains-fact="code"] { font-family: var(--e-mono); }
.domains [data-domains-fact="host"] .domains-panel-sub { font-family: var(--font-sans, sans-serif); }
.domains .domains-panel-fact[data-domains-fact="money"], .domains .domains-panel-fact[data-domains-fact="count"] { font-variant-numeric: tabular-nums; }
/* Page head: crumbs or back link, the title with the page's actions, then the one status line. */
.domains .domains-head--page { display: block; }
@media (max-width: 639px) { .domains .domains-head--page .domains-title { font-size: 1.5rem; line-height: 2rem; } }
.domains .domains-head-main { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 1rem; }
.domains .domains-head-back { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; }
.domains .domains-head-line { margin-top: .375rem; }
/* The domain page's slots: one strip of facts under the title, a hairline between two on the same line (the clip hides the first one's). */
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
    /* A long line wraps in its own half, so it never squeezes the slot beside it. */
    .domains .domains-slots { display: grid; grid-template-columns: fit-content(50%) minmax(0, 1fr); column-gap: 1rem; }
    .domains .domains-slots > div::before { content: none; }
    .domains .domains-slots > [data-domains-key="invoice"]:nth-child(odd):last-child { grid-column: 1 / -1; overflow-wrap: anywhere; }
    .domains .domains-slots-actions { order: 1; flex-wrap: wrap; margin-top: .5rem; }
    .domains .domains-ns-list .domains-ns-ip { display: block; margin: 0; }
    .domains .domains-ns-list > span:has(.domains-ns-ip) + span { margin-top: .5rem; }
}
/* Empty list: one line and the next step, left aligned inside the list's surface. */
.domains .domains-list-empty { padding: 1.5rem 1.25rem; color: var(--e-muted); }
/* Notices */
.domains .domains-notice { display: flex; align-items: flex-start; gap: .75rem; padding: .875rem 1rem; border-radius: .5rem; font-size: .875rem; line-height: 1.375rem;
    border: 1px solid var(--tone, var(--e-prog)); background: transparent; }
.domains .domains-notice > svg { width: 1.25rem; height: 1.25rem; flex: none; color: var(--tone, var(--e-prog)); margin-top: .0625rem; }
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

/* Forms */
.domains .domains-label { display: block; font-size: .8125rem; font-weight: 600; margin-bottom: .375rem; }
.domains .domains-label .domains-opt { font-weight: 400; color: var(--e-muted); }
.domains .domains-input { display: block; width: 100%; min-height: 2.625rem; padding: .5rem .75rem; font-size: .875rem; line-height: 1.5rem; color: var(--e-fg);
    background: var(--e-field); border: 1px solid var(--line-control, var(--e-line)); border-radius: .375rem; transition: border-color .15s, box-shadow .15s; }
.domains textarea.domains-input { min-height: 6.5rem; resize: vertical; }
.domains select.domains-input { appearance: none; padding-right: 2.25rem;
    background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='%23888'%3E%3Cpath d='M12 15.6 6.4 10l1.4-1.4 4.2 4.2 4.2-4.2 1.4 1.4z'/%3E%3C/svg%3E");
    background-repeat: no-repeat; background-position: right .5rem center; background-size: 1.25rem; }
.domains .domains-input::placeholder { color: var(--e-muted); opacity: .8; }
.domains .domains-input:focus { outline: none; border-color: var(--e-accent); box-shadow: 0 0 0 3px hsl(var(--color-primary) / .18); }
.domains .domains-input:focus-visible { outline: 2px solid var(--e-accent); outline-offset: 2px; }
@media (pointer: coarse), (max-width: 639px) {
    .domains .domains-edit .domains-input, .domains [data-us] .domains-input { min-height: 2.75rem; }
}
.domains .domains-input[aria-invalid="true"] { border-color: var(--e-err); }
.domains .domains-input:disabled { opacity: .55; }
.domains .domains-hint { font-size: .75rem; line-height: 1.125rem; color: var(--e-muted); margin-top: .375rem; }
.domains .domains-error { font-size: .75rem; line-height: 1.125rem; color: var(--e-err); margin-top: .375rem; font-weight: 600; }
.domains .domains-order-contact [x-cloak] { display: none !important; }
.domains .domains-order-contact .domains-panel__h { font-family: var(--font-display, inherit); line-height: 1.5rem; word-spacing: .1em; }
.domains .domains-contact-body { padding: 0 1.5rem 1rem; }
.domains .domains-order-contact [data-us] { border-top: 1px solid var(--e-line); }
.domains [data-us] :is(.domains-label, .domains-input) { font-size: .84375rem; line-height: 1.1875rem; }
.domains [data-us] select.domains-input { padding-inline: .5rem 1.75rem; background-position: right .25rem center; }
.domains .domains-contact-head { display: flex; align-items: center; justify-content: space-between; gap: 1rem; }
.domains .domains-contact-head button { flex: none; font-family: var(--font-sans, inherit); font-weight: 500; }
.domains .domains-contact-summary address { display: grid; font-style: normal; overflow-wrap: anywhere; }
.domains .domains-fields { display: grid; gap: 1rem; grid-template-columns: repeat(2, minmax(0, 1fr)); }
.domains .domains-fields .domains-span { grid-column: 1 / -1; }
.domains .domains-contact-edit { min-width: 0; margin: 0; padding: 0; border: 0; }
.domains .domains-contact-edit[aria-busy="true"] { cursor: progress; }
/* Phone: the calling code sits in the field's left edge; label and messages span the row. */
.domains .domains-phone { display: grid; grid-template-columns: auto minmax(0, 1fr); align-content: start; }
.domains .domains-phone > :not(.domains-phone__code, .domains-input), .domains .domains-phone__code[hidden] + .domains-input { grid-column: 1 / -1; }
.domains .domains-phone__code { display: flex; align-items: center; padding: 0 .75rem; font-size: .875rem; color: var(--e-muted);
    background: var(--e-field); border: 1px solid var(--e-line); border-right: 0; border-radius: .375rem 0 0 .375rem; }
.domains .domains-phone__code[hidden] { display: none; }
.domains .domains-phone__code:not([hidden]) + .domains-input { border-top-left-radius: 0; border-bottom-left-radius: 0; }
@media (max-width: 639px) { .domains .domains-fields { grid-template-columns: minmax(0, 1fr); } }
.domains .domains-checkbox { display: flex; align-items: flex-start; gap: .625rem; font-size: .875rem; cursor: pointer; padding-block: .25rem; }
.domains .domains-checkbox input { width: 1.125rem; height: 1.125rem; flex: none; margin-top: .125rem; accent-color: var(--e-accent); }
.domains input[type="checkbox"] { color-scheme: light; }
.dark .domains input[type="checkbox"] { color-scheme: dark; }

/* Tables */
.domains .domains-tablewrap { overflow-x: auto; }
.domains table.domains-tbl { width: 100%; border-collapse: separate; border-spacing: 0; font-size: .875rem; }
.domains .domains-tbl th { text-align: left; font-weight: 600; font-size: .75rem; color: var(--e-muted); padding: .625rem 1rem; border-bottom: 1px solid var(--e-line); white-space: nowrap; }
.domains .domains-tbl th a { display: inline-flex; align-items: center; gap: .25rem; color: inherit; }
.domains .domains-tbl th a:hover, .domains .domains-tbl th[aria-sort$="ending"] a { color: var(--e-fg); }
.domains .domains-tbl th a svg { width: .625rem; height: .875rem; fill: none; stroke: currentColor; stroke-width: 1.5; stroke-linecap: round; stroke-linejoin: round; opacity: .55; }
.domains .domains-tbl th[aria-sort$="ending"] a svg { opacity: 1; }
.domains .domains-tbl th[aria-sort="ascending"] .down, .domains .domains-tbl th[aria-sort="descending"] .up { display: none; }
/* The customer list keeps the host's list measures: 1040px wide, 36px heads at 12.5px, the name 42% so Status starts at one place, 20px from the edges. */
.domains:has(> [data-piece="table"]) { max-width: 65rem; }
.domains .domains-list th { height: 2.25rem; padding-block: 0; font-size: .78125rem; font-weight: 500; color: var(--fg-3, var(--e-muted)); }
/* Every column but the last has its share, so a tab, a search or one row leaves each where Current has it. */
.domains .domains-list th:first-child { width: 42%; }
.domains .domains-list th:nth-child(2) { width: 23.1%; }
.domains .domains-list th:nth-child(3) { width: 18.4%; }
@media (min-width: 640px) { .domains .domains-list :is(th, td):first-child { padding-left: 1.25rem; } }
/* A tab or search without rows: the heads stay and the one row is the empty line, its link quiet as in the host's lists. */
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
    .domains .domains-list td[data-label] { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); column-gap: .5rem; }
    .domains .domains-list td[data-label]::before { grid-column: 1; grid-row: 1 / span 2; }
    .domains .domains-list td[data-label] > * { grid-column: 2; min-width: 0; text-align: right; }
    .domains .domains-list td[data-label] > :is(.domains-status, .domains-btn) { justify-self: end; }
    .domains .domains-list td[data-label] > .domains-panel-val { justify-items: end; }
    .domains .domains-list td[data-label]:not(:has(*)) { display: none; }
}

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
.domains .domains-result { display: grid; grid-template-columns: minmax(12rem, 1fr) max-content 12rem 9.5rem; align-items: center; gap: .5rem 1.25rem; padding: 1rem 1.25rem; }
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
.domains .domains-result__price { text-align: right; font-variant-numeric: tabular-nums; line-height: 1.25rem; }
.domains .domains-result__price strong { font-size: 1rem; }
.domains .domains-result__price small { display: block; font-size: .75rem; color: var(--e-muted); }
.domains .domains-result__action { display: flex; justify-content: flex-end; }
.domains .domains-result__action > * { display: flex; }
.domains .domains-result__action form { width: 100%; flex-direction: column; gap: .5rem; }
.domains .domains-result__action select { width: 100%; min-width: 0; font-size: .8125rem; }
.domains .domains-result__action .domains-retry { flex-direction: column; align-items: flex-end; gap: .25rem; }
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
    .domains .domains-result__price { text-align: left; }
    .domains .domains-result__status { grid-column: 1; grid-row: 2; }
    .domains .domains-result__price { grid-column: 1; grid-row: 3; }
    .domains .domains-result__price:empty { display: none; }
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

.domains .domains-result { grid-template-columns: minmax(0, 1fr) max-content 12rem minmax(9.5rem, max-content); }
.domains .domains-result__action:has(select) { width: 13rem; }
.domains .domains-result__price, .domains .domains-result__status, .domains .domains-result__action { min-width: 0; }
.domains .domains-result__price { overflow-wrap: anywhere; }
@media (max-width: 959px) { .domains .domains-result { grid-template-columns: minmax(0, 1fr) auto; } }
@media (max-width: 959px) {
    .domains .domains-result__action:has(select) { grid-column: 1 / -1; grid-row: 4; width: 100%; }
    .domains .domains-result__action:has(select) form { flex-direction: column; }
    .domains .domains-result__action select { flex: 1; }
    .domains .domains-result__action:has(select) .domains-btn { width: 100%; }
}
@include('domains::storefront.styles')
@media (prefers-reduced-motion: reduce) { .domains * { transition: none !important; animation: none !important; } }
/* Owner forms retain the approved management layout. */
.domains .domains-owner-form { display: grid; gap: .75rem; max-width: 38rem; margin-top: 1rem; }
.domains .domains-owner-form .domains-btn { justify-self: start; }
.domains .domains-section > p { margin-block: .5rem; }
.domains .domains-title, .domains .domains-back { overflow-wrap: anywhere; }
.domains .domains-checkbox { align-items: start; }
.domains .domains-checkbox input { margin-top: .25rem; flex: none; }

.domains .domains-facts { display: grid; grid-template-columns: repeat(auto-fit, minmax(13rem, 1fr)); }
.domains .domains-facts { padding-block: .5rem; }
.domains .domains-facts:not(:last-child) { border-bottom: 1px solid var(--e-line); }
.domains .domains-fact { padding: .875rem 1.5rem; }
@media (max-width: 639px) { .domains .domains-facts { grid-template-columns: repeat(2, minmax(0, 1fr)); } .domains .domains-fact { padding: .75rem 1rem; } }
.domains .domains-after-expiry .domains-fact { padding-inline: 1.25rem; }
@media (max-width: 639px) { .domains .domains-after-expiry .domains-facts { grid-template-columns: minmax(0, 1fr); } }
/* Columns as wide as their text need, so the emails line fits. */
@media (min-width: 960px) { .domains .domains-after-expiry .domains-facts { grid: auto / auto-flow auto; } }
.domains .domains-fact dt { font-size: .8125rem; color: var(--e-muted); }
.domains .domains-fact dd { margin-top: .25rem; font-size: 1rem; font-weight: 700; }
.domains .domains-fact dd small { display: block; font-size: .8125rem; font-weight: 400; color: var(--e-muted); margin-top: .125rem; }
.domains ol.domains-steps2 { counter-reset: s; display: grid; gap: .625rem; font-size: .875rem; }
.domains ol.domains-steps2 li { counter-increment: s; display: flex; gap: .75rem; align-items: baseline; }
.domains ol.domains-steps2 li::before { content: counter(s); flex: none; width: 1.375rem; height: 1.375rem; border-radius: 50%; display: inline-grid; place-items: center;
    font-size: .75rem; font-weight: 700; background: hsl(var(--color-primary) / .12); color: var(--e-accent); }

/* Dialog */
.domains-dialog { margin: auto; max-height: calc(100vh - 2rem); border: 0; padding: 0; border-radius: .75rem; width: min(28rem, calc(100vw - 2rem)); background: hsl(var(--color-background-secondary)); color: hsl(var(--color-base));
    box-shadow: 0 24px 60px rgb(0 0 0 / .35); }
.domains-dialog::backdrop { background: rgb(0 0 0 / .55); }
.domains-dialog form { padding: 1.5rem; }
.domains-dialog h2 { font-size: 1.125rem; font-weight: 700; }
.domains-dialog p { margin-top: .5rem; font-size: .9375rem; line-height: 1.5rem; color: hsl(var(--color-muted)); }
.domains-dialog .domains-btn { display: inline-flex; align-items: center; justify-content: center; min-height: 2.5rem; padding: 0 1rem; border-radius: .375rem; font-size: .875rem; font-weight: 600; cursor: pointer; border: 1px solid transparent; }
.domains-dialog .domains-btn--secondary { background: transparent; border-color: hsl(var(--color-neutral)); color: hsl(var(--color-base)); }
.domains-dialog .domains-btn--primary { background: var(--e-accent); color: var(--e-on-accent); }
.domains-dialog .domains-btn--primary:is(:hover, :focus-visible) { background: var(--e-accent-hover); box-shadow: 0 0 14px hsl(var(--color-primary) / .35); }
.domains-dialog .domains-btn--danger { background: var(--e-danger); color: var(--e-on-danger); }
.domains-dialog .domains-btn--danger:hover { background: var(--e-danger-hover); }
.domains-dialog :focus-visible { outline: 2px solid hsl(var(--color-primary)); outline-offset: 2px; }

@media (prefers-reduced-motion: reduce) {
    .domains *, .domains-dialog { transition: none !important; animation: none !important; }
}

/* Toolbar, tabs and pager */
.domains .domains-toolbar { display: flex; flex-wrap: wrap; align-items: center; gap: 0 1.5rem; min-height: 3.5rem; padding: 0 1.25rem; border-bottom: 1px solid var(--e-line); }
.domains .domains-toolbar .domains-tabs { align-self: stretch; border-bottom: 0; }
.domains .domains-toolbar .domains-tab { padding-block: 0; }
.domains .domains-tabs { display: flex; flex: 1; gap: 1.5rem; min-width: 0; border-bottom: 1px solid var(--e-line); overflow-x: auto; scrollbar-width: none; }
.domains .domains-tab { display: inline-flex; flex-shrink: 0; align-items: center; justify-content: center; gap: .5rem; min-width: 2.75rem; padding: .5625rem 0; font-size: .875rem; font-weight: 500; color: var(--e-muted); white-space: nowrap; }
.domains .domains-tab:hover, .domains .domains-tab[aria-current="true"] { color: var(--e-fg); }
.domains .domains-tab[aria-current="true"] { box-shadow: inset 0 -2px 0 var(--e-accent); }
/* The filled count pill every panel tab row uses (DESIGN.md Panels, Tabs); the current tab's pill is a step brighter.
   Muted text moves a little toward the foreground so the small count keeps 4.5:1 on the fill in both themes. */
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

/* Record editors share the table overflow and input focus rules. */
.domains .domains-dns-row { display: grid; grid-template-columns: minmax(0, 5fr) 4.5rem minmax(0, 6fr) 4rem; gap: .25rem 1rem; align-items: center; min-height: 3.25rem; padding: .625rem 1.5rem; border-top: 1px solid var(--e-line); font-size: .875rem; }
.domains .domains-dns-row > :last-child { text-align: end; }
.domains .domains-dns-head { min-height: 2.25rem; padding-block: .375rem; color: var(--e-muted); font-size: .78125rem; }
.domains .domains-dns-row--pending { box-shadow: inset 2px 0 var(--e-accent); }
.domains .domains-dns-row .domains-btn[aria-disabled="true"] { opacity: .45; }
.domains .domains-dns-state { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: .25rem 1.5rem; align-items: center; padding: 1.125rem 1.5rem; font-size: .9375rem; line-height: 1.5rem; }
.domains .domains-dns-state .domains-panel-st { font-weight: 600; vertical-align: bottom; }
.domains .domains-dns-state p a { white-space: nowrap; } .domains .domains-dns-state:not(:has(*)) { display: none; }
/* Previous and new nameservers, one name per line: side by side, one under the other on a phone. */
.domains .domains-dns-servers { grid-column: 1 / -1; display: grid; grid-template-columns: repeat(2, max-content); gap: .875rem 3.5rem; margin-top: .75rem; }
.domains .domains-dns-servers dt { margin-bottom: .25rem; font-size: .8125rem; color: var(--e-muted); }
.domains .domains-dns-none { padding: .875rem 1.5rem 1.375rem; border-top: 1px solid var(--e-line); font-size: .875rem; color: var(--e-muted); }
.domains .domains-dns-form { padding: 1.125rem 1.5rem 1.25rem; border-top: 1px solid var(--e-line); background: color-mix(in srgb, var(--e-accent) 4%, transparent); }
.domains .domains-dns-form h2 { margin-bottom: .875rem; font-size: .9375rem; font-weight: 600; }
.domains .domains-dns-form > .domains-error { margin: 0 0 .875rem; }
.domains .domains-dns-grid { display: grid; grid-template-columns: repeat(12, minmax(0, 1fr)); gap: .875rem 1rem; align-items: start; }
.domains .domains-dns-grid > div { grid-column: span var(--w); }
.domains .domains-dns-grid .domains-label { font-weight: 400; color: var(--e-muted); }
.domains .domains-dns-form .domains-error { font-size: .8125rem; line-height: 1.1875rem; font-weight: 400; }
.domains .domains-dns-name { min-height: 1.125rem; color: var(--e-fg); overflow-wrap: anywhere; } /* Its place is kept while empty, so the form does not jump. */
.domains .domains-dns-grid:has(option[value=iodef]:checked) [data-caa-hint=issue], .domains .domains-dns-grid:not(:has(option[value=iodef]:checked)) [data-caa-hint=iodef] { display: none; }
.domains .domains-dns-grid textarea { min-height: 2.625rem; resize: none; overflow-wrap: anywhere; }
.domains .domains-dns-form .domains-buttons { justify-content: flex-end; margin-top: 1.125rem; }
.domains .domains-dns-delete { margin-inline-end: auto; }
.domains .domains-dns-form .domains-dns-delete { color: var(--e-err); border-color: color-mix(in srgb, var(--e-err) 55%, transparent); }
@media (max-width: 639px) {
    .domains .domains-dns-head { display: none; }
    .domains .domains-dns-row { grid-template-columns: minmax(0, 1fr) auto; padding: .75rem 1rem; }
    .domains .domains-dns-row > :nth-child(2) { text-align: end; color: var(--e-muted); }
    .domains .domains-dns-state { grid-template-columns: minmax(0, 1fr); padding-inline: 1rem; }
    .domains .domains-dns-servers { grid-template-columns: minmax(0, 1fr); }
    .domains :is(.domains-dns-form, .domains-dns-none) { padding-inline: 1rem; }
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
/* Domains list: the whole row opens the domain; a fix link inside a cell stays clickable above it. */
.domains .domains-linkrow { position:relative; }
.domains .domains-row-link::after { content:""; position:absolute; inset:0; }
.domains .domains-row-link:focus-visible { outline:none; }
.domains .domains-linkrow:is(:hover, :focus-within) td { background: color-mix(in srgb, var(--e-accent) 10%, transparent); }
/* Keep cell actions above the stretched domain link. */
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
/* A record's Delete stays one word in the narrow last column. */
.domains .domains-missing { display:inline-flex; align-items:center; gap:.375rem; color: var(--e-err); font-weight:600; }
.domains .domains-missing--calm { color:var(--e-muted); font-weight:500; }
.domains .domains-missing__cause { margin-inline-start:.5rem; color:var(--e-muted); }
.domains .domains-missing__fix { margin-inline-start:.5rem; white-space:nowrap; }
/* Demo tag: a neutral tag. Wraps as one unit after the name. The Test variant has the same shape. */
.domains .domains-demo-tag { display: inline-flex; align-items:center; height:18px; padding:0 6px; margin-inline-start:8px; border-radius:4px;
    font-size:11px; font-weight:500; line-height:1; white-space: nowrap; vertical-align:2px; cursor:help; }
@include('domains::partials.demo-tag-colors')
.domains a:focus-visible,.domains summary:focus-visible { outline:2px solid var(--e-accent);outline-offset:3px; }
.domains fieldset{min-width:0}.domains .domains-checkbox{overflow-wrap:anywhere}
.domains-name-cell{min-width:11rem}.domains-name-cell .domains-domain{display:inline-block}
@media(max-width:719px){.domains-stackable .domains-name-cell{min-width:0;grid-column:1}.domains-stackable td.domains-cell-wide{grid-column:1/-1}.domains-list td.domains-end{grid-column:2;grid-row:1}}
/* Confirm step: a modal with script, an inline panel without. */
.domains .domains-buttons { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; }
.domains .domains-confirm { width: min(30rem, calc(100vw - 2rem)); max-height: calc(100dvh - 2rem); margin: auto; padding: 1.5rem; border: 1px solid var(--e-line); border-radius: .75rem;
    background: var(--e-panel); color: var(--e-fg); box-shadow: 0 24px 60px rgb(0 0 0 / .35); overflow: auto; }
.domains .domains-confirm::backdrop { background: rgb(0 0 0 / .55); }
.domains .domains-confirm:not(:modal) { position: static; width: auto; max-width: 38rem; margin: .25rem 0 0; box-shadow: none; border-color: var(--e-warn); }
.domains :is(.domains-confirm, .domains-confirm > form) > p { margin-top: .75rem; font-size: .875rem; }
.domains .domains-confirm__facts { display: grid; gap: .625rem; margin-top: .75rem; font-size: .875rem; }
.domains .domains-confirm__facts dt { font-size: .8125rem; color: var(--e-muted); }
.domains .domains-confirm__facts dd { margin: .125rem 0 0; }
.domains .domains-confirm__facts dd span { display: block; font-weight: 600; }
.domains .domains-confirm .domains-buttons { margin-top: 1.25rem; justify-content:flex-end; }
.domains .domains-dialog-sheet { padding: 0; border-radius: .5rem; }
.domains .domains-dialog-sheet > .domains-owner-form { gap: 0; margin: 0; max-width: none; }
.domains .domains-dialog-sheet > .domains-edit__heading { padding: 1rem 1.25rem; font-family: var(--font-display, inherit); }
.domains .domains-edit__heading { display: flex; align-items: flex-start; justify-content: space-between; gap: .75rem; }
.domains .domains-edit__heading h3 { margin: 0; overflow-wrap: anywhere; }
.domains .domains-edit__dismiss { display: inline-grid; place-items: center; flex: none; width: 2rem; height: 2rem; padding: 0; border: 0; border-radius: .375rem; background: transparent; color: var(--e-muted); font: inherit; text-decoration: none; cursor: pointer; }
.domains .domains-edit__dismiss:hover { color: var(--e-fg); }
@media (pointer: coarse), (max-width: 639px) {
    .domains .domains-edit__dismiss { width: 44px; height: 44px; }
}

.domains .domains-dialog-sheet form > .domains-hint { margin:.75rem 0 0; padding:0 1.25rem; }

@media (prefers-reduced-motion: no-preference) { .domains .domains-confirm:modal { animation: domains-confirm-in .15s ease-out; } }
@keyframes domains-confirm-in { from { opacity: 0; transform: translateY(.5rem); } }
/* Help popovers and the help page */
.domains .domains-help-btn { display: inline-grid; place-items: center; inline-size: 1.5rem; block-size: 1.5rem; flex: none; border: 1px solid var(--e-line); border-radius: 999px; background: transparent; color: var(--e-muted); font-size: .8125rem; font-weight: 700; line-height: 1; cursor: help; }
.domains .domains-help-btn:hover, .domains .domains-help-btn[aria-expanded="true"] { color: var(--e-fg); border-color: var(--e-accent); }
.domains .domains-help-btn:focus-visible { outline: 2px solid var(--e-accent); outline-offset: 2px; }
/* Phones: the help button is a full 44px box drawn as the same 24px ring; negative margins keep the row height. */
@media (pointer: coarse), (max-width: 639px) { .domains .domains-help-btn { inline-size: 2.75rem; block-size: 2.75rem; margin: -10px -10px -10px -6px; border-color: transparent; background: radial-gradient(circle, transparent 11px, var(--e-line) 11px, var(--e-line) 12px, transparent 12.5px); }
  .domains .domains-help-btn:focus-visible { outline-offset: -8px; } /* Around the drawn circle, not the touch area. */
  .domains .domains-help-btn:hover, .domains .domains-help-btn[aria-expanded="true"] { border-color: transparent; background: radial-gradient(circle, transparent 11px, var(--e-accent) 11px, var(--e-accent) 12px, transparent 12.5px); } }
.domains .domains-help-pop { white-space: normal; display: none; box-sizing: border-box; position: absolute; z-index: 20; top: 100%; left: 0; margin-top: .375rem; inline-size: max-content; max-inline-size: min(22rem, 100%); padding: .625rem .75rem; border: 1px solid var(--e-line); border-radius: .5rem; background: var(--e-panel); color: var(--e-fg); box-shadow: 0 .5rem 1.5rem rgb(0 0 0 / .25); font-size: .875rem; font-weight: 400; line-height: 1.375rem; }
.domains .domains-row__a .domains-help-pop { top: calc(100% - .25rem); left: auto; right: 1.5rem; max-inline-size: min(20rem, 100% - 2rem); }
/* Above its mark where the screen has room (client-script), so it covers none of the lines it explains. */
.domains .domains-help[data-above] .domains-help-pop { top: auto; bottom: 100%; margin: 0 0 .375rem; }
/* Under a slot the help opens in the page flow and moves what follows down. Its negative margin keeps the slot as wide as its value. */
.domains .domains-slots .domains-help .domains-help-pop { position: relative; inset: auto; inline-size: min(22rem, 100vw - 2rem); max-inline-size: none; margin: .375rem calc(-1 * min(22rem, 100vw - 2rem)) .25rem 0; box-shadow: none; }
.domains .domains-help[data-open] .domains-help-pop, .domains .domains-help:not([data-ready]):is(:hover, :focus-within) .domains-help-pop { display: block; }
@media (prefers-reduced-motion: no-preference) { .domains .domains-help[data-open] .domains-help-pop { animation: domains-confirm-in .12s ease-out; } }
.domains .domains-help-toc { list-style: none; padding: 0; display: flex; flex-wrap: wrap; gap: .5rem 1.25rem; margin-top: .5rem; }
.domains .domains-prose h2 { margin-top: 1.75rem; scroll-margin-top: 5rem; }
.domains .domains-prose h2:first-child { margin-top: 0; }
.domains .domains-help-nav { padding-bottom: 1.25rem; border-bottom: 1px solid var(--e-line); }
.domains .domains-help-nav + h2 { margin-top: 1.25rem; }
.domains .domains-prose p, .domains .domains-prose ul:not(.domains-help-toc) { margin-top: .625rem; max-width: 42rem; }
.domains .domains-prose ul:not(.domains-help-toc) { padding-left: 1.25rem; list-style: disc; }
.domains .domains-prose ul:not(.domains-help-toc) li + li { margin-top: .25rem; }
/* ---------- Domain page ---------- */
.domains .domains-crumb { font-size: .8125rem; color: var(--e-muted); margin-bottom: .5rem; }
.domains .domains-crumb a { color: var(--e-muted); text-decoration: none; }
@media (pointer: coarse), (max-width: 639px) {
    .domains .domains-crumb a { position: relative; display: inline-flex; align-items: center; min-height: 44px; }
    .domains .domains-crumb a::after { content: ""; position: absolute; inset: 0 min(0px, (100% - 44px) / 2); }
}
.domains .domains-crumb__sep { display: inline-block; width: .875rem; height: .875rem; margin: 0 .125rem; vertical-align: -2px; }
.domains .domains-transfer { max-width: 36rem; }
.domains .domains-crumb a:hover { color: var(--e-fg); }
.domains .domains-mono { font-family: var(--e-mono); }
.domains .domains-ph { position: relative; display: flex; flex-wrap: wrap; align-items: center; gap: .375rem .75rem; margin-bottom: 1.25rem; }
.domains .domains-ph > h1 { flex-basis: 100%; }
/* The head status uses the head-size mark. */
.domains .domains-ph .domains-status::before { width: 18px; height: 20px; }
.domains h1.domains-mono { font-size: clamp(1.125rem, 5vw, 1.5rem); line-height: 1.5; font-weight: 600; overflow-wrap: anywhere; }
.domains .domains-ph ~ .domains-notice, .domains .domains-head--page ~ .domains-notice { align-items: center; margin-bottom: 1.5rem; }
.domains .domains-transfer-request { --tone: var(--e-line); margin-block: 1rem; }
.domains .domains-transfer-request .domains-notice__tx > * + * { margin-top: .5rem; }
.domains .domains-notice__tx { flex: 1; }
/* A notice starts with the state mark of its tone, the same hexagon as every status. */
.domains .domains-notice__mark { display: inline-flex; flex: none; margin-top: .1875rem; }
.domains .domains-notice__mark::before { content: ""; display: block; }
/* A notice about one section is a plain row at its top: the mark and one sentence, no box. */
.domains .domains-notice--sec { padding: .75rem 1.5rem; border: 0; border-top: 1px solid var(--e-line); border-radius: 0; font-size: inherit; }
@media (max-width: 639px) { .domains .domains-notice--sec { padding-inline: 1rem; } }
@media (max-width: 719px) {
    .domains .domains-ph ~ .domains-notice, .domains .domains-head--page ~ .domains-notice { display: grid; grid-template-columns: auto minmax(0, 1fr); align-items: start; }
    .domains .domains-ph ~ .domains-notice > a, .domains .domains-head--page ~ .domains-notice > a { grid-column: 2; justify-self: start; }
}
.domains .domains-cols { display: grid; grid-template-columns: minmax(0, 1fr) 372px; gap: 2.25rem; align-items: start; }
.domains .domains-sheet { --e-field: var(--e-bg); min-width: 0; background: var(--e-panel); border: 1px solid var(--e-line); border-radius: .5rem; }
.domains .domains-sheet > .domains-panel { background: none; border: 0; border-radius: 0; }
.domains .domains-sheet > .domains-panel + .domains-panel { border-top: 1px solid var(--e-line); }
.domains :is(.domains-sheet, .domains-order-contact) .domains-panel__h { padding: 1.125rem 1.5rem .625rem; border-bottom: 0; }
.domains .domains-sheet .domains-panel__b { padding: 0; }
/* Prose or steps inside a sheet section line up with its heading and rows. */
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
/* The text keeps its column when a step has no mark. */
.domains .domains-trace li > div { grid-column: 2; }
/* A customer step with no state has no mark, so the line runs through it. */
.domains .domains-trace[data-piece="trace"] li:not([data-domains-tone])::before { top: 0; }
.domains .domains-trace li > .domains-status { height: 16px; margin-top: .125rem; }
.domains .domains-trace li > .domains-status::before { content: ""; display: block; }
.domains .domains-panel__h { padding: 1rem 1.25rem; border-bottom: 1px solid var(--e-line); }
.domains .domains-panel__h h2, .domains .domains-card, .domains .domains-card dd { margin: 0; }
.domains .domains-rows { list-style: none; margin: 0; padding: 0; }
.domains .domains-panel__b { padding: 1rem 1.25rem; }
.domains .domains-rows > .domains-row { position: relative; display: grid; grid-template-columns: 9.75rem minmax(0, 1fr) auto; column-gap: 1rem; align-items: center; min-height: 2.75rem; padding: .5rem 1.5rem; border-top: 1px solid var(--e-line); }
/* Waiting on the registrar: the faint info tint and edge staff see on the same row. The page reloads when it finishes. */
.domains .domains-rows > .domains-row--pending { background: color-mix(in srgb, var(--e-prog) 5%, transparent); box-shadow: inset 2px 0 var(--e-prog); }
.domains .domains-row > form { display: contents; }
.domains .domains-row > dialog, .domains .domains-row > form > dialog { grid-column: 1 / -1; }
.domains .domains-row__l { display: inline-flex; flex-wrap: wrap; align-items: center; gap: .375rem; font-size: .8125rem; font-weight: 500; color: var(--e-muted); overflow-wrap: normal; }
.domains .domains-row__l > .domains-sub { flex-basis: 100%; margin-top: 0; overflow-wrap: anywhere; }
.domains .domains-row__v { min-width: 0; font-weight: 500; overflow-wrap: anywhere; }
.domains .domains-rows > .domains-row > .domains-row__full { grid-column: 1 / -1; margin-top: .5rem; }
.domains .domains-tablewrap:has(.domains-dns-inventory) { container-type: inline-size; }
.domains .domains-dns-inventory :is(th, td) { padding: .5rem .75rem; text-align: left; overflow-wrap: normal; }
.domains .domains-dns-txt { white-space: break-spaces; }
.domains .domains-dns-inventory td.domains-cell-wide { overflow-wrap: anywhere; } /* A value with no dot or colon (a DKIM key) wraps instead of widening the table. */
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
/* A row without a value: the action stays at the end, on the label's line. */
.domains .domains-rows > .domains-row > .domains-row__l + .domains-row__a { grid-column: 2 / -1; }
/* Every row action is one small outlined button, whether it edits in place, opens a page or adds hosting. */
.domains .domains-row__a :is(.domains-a, .domains-btn) { display: inline-flex; align-items: center; min-height: 2rem; padding: 0 .75rem; border: 1px solid var(--e-line); border-radius: .375rem; background: transparent; color: var(--e-fg); font-size: .8125rem; font-weight: 500; white-space: nowrap; box-shadow: none; }
/* The DNS records row: one line per place that keeps records, with its state and its own button. Only the place in use reads at full strength. */
.domains .domains-places { grid-column: 2 / -1; display: grid; margin: 0; padding: 0; list-style: none; }
.domains .domains-places > li { display: grid; grid-template-columns: minmax(0, 12.5rem) minmax(0, 1fr) auto; column-gap: 1rem; align-items: center; min-height: 2.75rem; padding-block: .375rem; }
.domains .domains-places > li + li { border-top: 1px dashed var(--e-line); }
/* The Nameservers choice: only the chosen set shows what it needs and what the switch costs, and a refusal always shows. */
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
.domains .domains-sub { display: block; margin-top: .1875rem; font-size: .75rem; font-weight: 400; color: var(--e-muted); }
.domains .domains-linkbtn { padding: 0; border: 0; background: none; font: inherit; cursor: pointer; }
.domains .domains-linkbtn:is(:disabled, [aria-disabled="true"]) { opacity: .5; cursor: not-allowed; }
.domains .domains-inline { display: inline; margin: 0; }
.domains .domains-card > div { position: relative; display: flex; flex-wrap: wrap; justify-content: space-between; gap: .25rem .75rem; padding: .5rem 0; border-bottom: 1px solid var(--e-line); }
.domains .domains-card > div:last-child { border-bottom: 0; }
.domains .domains-card dt { display: inline-flex; align-items: center; gap: .375rem; font-size: .8125rem; font-weight: 500; color: var(--e-muted); overflow-wrap: normal; }
.domains .domains-card dd { flex: 1 1 7rem; min-width: 0; text-align: right; font-weight: 500; }
.domains .domains-card__a { display: flex; justify-content: flex-end; margin-top: .125rem; }
/* On the sheet the same facts read as rows: label, value, action. */
.domains .domains-sheet .domains-card > div { display: grid; grid-template-columns: 9.75rem minmax(0, 1fr); gap: 0 1rem; align-items: center; min-height: 2.75rem; padding: .5rem 1.5rem; border-top: 1px solid var(--e-line); border-bottom: 0; }
/* Renewal and Settings labels: one size and weight, as in the mock. */
.domains .domains-sheet .domains-card dt, .domains .domains-sheet .domains-row__l { font-size: inherit; font-weight: 400; }
.domains .domains-ns-list { display: flex; flex-direction: column; gap: 2px; font-size: .8125rem; overflow-wrap: anywhere; }
.domains .domains-ns-ip { margin-inline-start: .75rem; color: var(--e-muted); }
.domains .domains-sheet .domains-card dd { display: grid; grid-template-columns: minmax(0, 1fr) auto; column-gap: 1rem; align-items: center; text-align: left; font-weight: 400; }
.domains .domains-sheet .domains-card dd > * { grid-column: 1; }
.domains .domains-sheet .domains-card dd > .domains-card__a { grid-column: 2; grid-row: 1 / span 3; margin-top: 0; }
.domains .domains-missing__line { display: inline-flex; flex-wrap: wrap; align-items: center; justify-content: flex-end; gap: .25rem .375rem; }
.domains .domains-missing__line .domains-missing__fix { margin-inline-start: 0; }
.domains .domains-card .domains-missing__fix { font-size: .8125rem; }
@media (min-width: 640px) {
  .domains .domains-missing__line { flex-wrap: nowrap; white-space: nowrap; }
}
.domains .domains-edit { width: min(40rem, calc(100vw - 2rem)); }
.domains .domains-edit:not(:modal) { max-width: none; }
.domains .domains-edit__close { display: flex; justify-content: flex-end; margin-top: .75rem; }
/* A removal sits apart from Cancel and the primary. */
.domains .domains-edit__remove { margin-inline-end: auto; }
@media (max-width: 639px) {
    .domains .domains-edit__buttons:has(.domains-edit__remove) { display: grid; grid-template-columns: 1fr auto auto; }
    .domains .domains-edit__remove { grid-column: 1 / -1; justify-self: start; }
    .domains .domains-edit__remove + * { grid-column: 2; }
}
.domains .domains-glue { margin-top: 1.25rem; }
/* With several records each has its own buttons, so only the last row is the dialog's bar. */
.domains .domains-edit:modal .domains-glue:not(:last-of-type) .domains-edit__buttons { position: static; margin: 0; padding: 0; border-top: 0; }
/* Cancel and the primary stay in view at the bottom of a scrolling dialog. */
.domains .domains-edit .domains-edit__buttons { justify-content: flex-end; margin-top: 1.25rem; }
.domains .domains-edit:modal .domains-edit__buttons { position: sticky; bottom: -1.5rem; z-index: 1; margin: 1.25rem -1.5rem -1.5rem; padding: .875rem 1.5rem; border-top: 1px solid var(--e-line); background: var(--e-panel); }
.domains .domains-edit.domains-dialog-sheet .domains-edit__buttons { bottom: 0; margin: 0; padding: .875rem 1.25rem; border-top: 1px solid var(--e-line); }
.domains .domains-dialog-sheet .domains-card > div { padding: .5rem 1.25rem; }
.domains .domains-dialog-sheet form > .domains-hint:last-of-type { margin-bottom: .75rem; }
.domains .domains-dialog-sheet .domains-sub:empty { display: none; }
/* A record grid gets the room its columns need on a wide screen; below 720px it stacks, one record per block. */
.domains .domains-cols:not(:has(> .domains-rail)) { grid-template-columns: minmax(0, 1fr); }
@media (max-width: 1100px) { .domains .domains-cols { grid-template-columns: minmax(0, 1fr); } }
@media (max-width: 639px) {
    .domains .domains-sheet .domains-panel__h { padding-inline: 1rem; }
    .domains .domains-rows > .domains-row { grid-template-columns: minmax(0, 1fr) auto; padding: .5rem 1rem; }
    .domains .domains-row__l { grid-column: 1 / -1; }
    /* As in the mock, a row's action sits beside its label and status. Top-aligned, so a tall value (contacts, a nameserver list) doesn't pull it down. */
    .domains .domains-rows > .domains-row:has(> .domains-row__a) > .domains-row__l { grid-column: 1; }
    .domains .domains-rows > .domains-row > .domains-row__a { grid-column: 2; grid-row: 1 / span 2; align-self: start; }
    .domains .domains-rows > .domains-row > .domains-row__l + .domains-row__a { grid-row: 1; align-self: center; }
    .domains .domains-places { grid-column: 1 / -1; }
    .domains .domains-places > li { grid-template-columns: minmax(0, 1fr) auto; }
    .domains .domains-places > li > :nth-child(2) { grid-area: 2 / 1; }
    .domains .domains-places > li > .domains-row__a { grid-area: 1 / 2 / span 2; }
    .domains .domains-sheet .domains-card > div { grid-template-columns: minmax(0, 1fr); padding: .5rem 1rem; }
    /* Two controls beside a value leave it a sliver on a phone: the value and its line take the full width, the controls follow. */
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
</style>
@endonce
