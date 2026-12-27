{{-- MIT, Copyright (c) 2026 Autonomic Engineering. Colours, type, links and spacing every customer page starts from. Part of partials/styles, in its order. --}}
{{-- ---------- Client area ---------- --}}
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
{{-- The host page sets the width and alignment: beside a signed-in sidebar that is the whole column, left aligned like the
   dashboard; a guest page keeps the host's centred container. The wrapper never centres or caps itself. --}}
.domains { max-width: none; margin-inline: 0; }
.dark .domains {
    --e-ok: color-mix(in srgb, hsl(var(--color-success)) 80%, white);
    --e-prog: color-mix(in srgb, hsl(var(--color-info)) 80%, white);
    --e-warn: color-mix(in srgb, hsl(var(--color-warning)) 85%, white);
    --e-err: color-mix(in srgb, hsl(var(--color-error)) 82%, white);
}
{{-- Text on filled buttons. A theme's own --on-primary or --on-danger wins (for example, a host theme that sets --on-primary).
   Otherwise the text is black or white, whichever contrasts more with the fill. Both give the same ratio at
   relative luminance sqrt(.0525) - .05 = .1791287848; round(up) turns the distance from it into exactly 0 or 1,
   never a grey in between, so the pick is always at least 4.58:1. A theme's inverted text colour is
   not used: stock Paymenter dark sets it to grey. Hover moves the fill away from the text, never toward it.
   Without relative colours or round() the text is black (AA on stock Paymenter fills) and hover keeps the fill. --}}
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
{{-- Each view's style tag comes first, so the first thing shown starts at the top like the host page's own title. --}}
.domains > style:first-child + * { margin-top: 0; }
.domains :is(a, button, input, select, textarea, summary):focus-visible { outline: 2px solid var(--e-accent); outline-offset: 2px; }
.domains .domains-i { width: 1rem; height: 1rem; flex: none; }
.domains .domains-muted { color: var(--e-muted); }
.domains .domains-whole { display: inline-block; max-width: 100%; overflow-wrap: anywhere; } {{-- A name or address moves to the next line whole, and breaks only when wider than one. --}}
.domains .domains-small { font-size: .8125rem; line-height: 1.25rem; }
.domains .domains-num { font-variant-numeric: tabular-nums; }
.domains .domains-nowrap { white-space: nowrap; }
.domains .domains-a { color: var(--e-accent); font-weight: 500; text-decoration: underline; text-underline-offset: 3px; }
{{-- Standalone action links stay plain until hovered (domains-a--alone marks one in markup); links inside a sentence are underlined. --}}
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
