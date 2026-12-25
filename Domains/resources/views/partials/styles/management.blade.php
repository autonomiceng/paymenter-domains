{{-- MIT, Copyright (c) 2026 Autonomic Engineering. Owner forms, facts, numbered steps and the action dialog. Part of partials/styles, in its order. --}}
@media (prefers-reduced-motion: reduce) { .domains * { transition: none !important; animation: none !important; } }
/* Owner forms retain the approved management layout. */
.domains .domains-owner-form { display: grid; gap: .75rem; max-width: 38rem; margin-top: 1rem; }
.domains .domains-owner-form .domains-btn { justify-self: start; }
.domains .domains-section > p { margin-block: .5rem; }
.domains .domains-title, .domains .domains-back { overflow-wrap: anywhere; }

.domains .domains-facts { display: grid; grid-template-columns: repeat(auto-fit, minmax(13rem, 1fr)); padding-block: .5rem; }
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
