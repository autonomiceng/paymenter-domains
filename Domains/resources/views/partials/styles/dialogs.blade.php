{{-- MIT, Copyright (c) 2026 Autonomic Engineering. Confirm steps, editors in a dialog, help popovers and the help page. Part of partials/styles, in its order. --}}
{{-- Confirm step: a modal with script, an inline panel without. --}}
.domains .domains-buttons { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; }
.domains .domains-confirm { width: min(30rem, calc(100vw - 2rem)); max-height: calc(100dvh - 2rem); margin: auto; padding: 1.5rem; border: 1px solid var(--e-line); border-radius: .75rem;
    background: var(--e-panel); color: var(--e-fg); box-shadow: 0 24px 60px rgb(0 0 0 / .35); overflow: auto; }
.domains .domains-confirm::backdrop { background: rgb(0 0 0 / .55); }
.domains .domains-confirm:not(:modal) { position: static; width: auto; max-width: 38rem; margin: .25rem 0 0; box-shadow: none; border-color: var(--e-warn); }
.domains [data-dns-switch] .domains-confirm[open]:not(:modal) { margin-block: 1.5rem; }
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
{{-- Help popovers and the help page --}}
.domains .domains-help-btn { display: inline-grid; place-items: center; inline-size: 1.5rem; block-size: 1.5rem; flex: none; border: 1px solid var(--e-line); border-radius: 999px; background: transparent; color: var(--e-muted); font-size: .8125rem; font-weight: 700; line-height: 1; cursor: help; }
.domains .domains-help-btn:hover, .domains .domains-help-btn[aria-expanded="true"] { color: var(--e-fg); border-color: var(--e-accent); }
.domains .domains-help-btn:focus-visible { outline: 2px solid var(--e-accent); outline-offset: 2px; }
{{-- Phones: the help button is a full 44px box drawn as the same 24px ring; negative margins keep the row height. --}}
@media (pointer: coarse), (max-width: 639px) { .domains .domains-help-btn { inline-size: 2.75rem; block-size: 2.75rem; margin: -10px -10px -10px -6px; border-color: transparent; background: radial-gradient(circle, transparent 11px, var(--e-line) 11px, var(--e-line) 12px, transparent 12.5px); }
  .domains .domains-help-btn:focus-visible { outline-offset: -8px; } {{-- Around the drawn circle, not the touch area. --}}
  .domains .domains-help-btn:hover, .domains .domains-help-btn[aria-expanded="true"] { border-color: transparent; background: radial-gradient(circle, transparent 11px, var(--e-accent) 11px, var(--e-accent) 12px, transparent 12.5px); } }
.domains .domains-help-pop { white-space: normal; display: none; box-sizing: border-box; position: absolute; z-index: 20; top: 100%; left: 0; margin-top: .375rem; inline-size: max-content; max-inline-size: min(22rem, 100%); padding: .625rem .75rem; border: 1px solid var(--e-line); border-radius: .5rem; background: var(--e-panel); color: var(--e-fg); box-shadow: 0 .5rem 1.5rem rgb(0 0 0 / .25); font-size: .875rem; font-weight: 400; line-height: 1.375rem; }
.domains .domains-row__a .domains-help-pop { top: calc(100% - .25rem); left: auto; right: 1.5rem; max-inline-size: min(20rem, 100% - 2rem); }
{{-- Above its mark where the screen has room (client-script), so it covers none of the lines it explains. --}}
.domains .domains-help[data-above] .domains-help-pop { top: auto; bottom: 100%; margin: 0 0 .375rem; }
{{-- Under a slot the help opens in the page flow and moves what follows down. Its negative margin keeps the slot as wide as its value. --}}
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
