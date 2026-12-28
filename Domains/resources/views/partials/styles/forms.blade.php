{{-- MIT, Copyright (c) 2026 Autonomic Engineering. Fields, labels, checkboxes and the contact form. Part of partials/styles, in its order. --}}
{{-- Forms --}}
.domains .domains-label { display: block; font-size: .8125rem; font-weight: 500; margin-bottom: .375rem; color: var(--e-muted); }
.domains .domains-input { display: block; width: 100%; min-height: 2.5rem; padding: .5rem .75rem; font-size: .875rem; line-height: 1.25rem; color: var(--e-fg);
    background: var(--e-field); border: 1px solid var(--line-control, var(--e-line)); border-radius: .375rem; transition: border-color .15s, box-shadow .15s; }
.domains .domains-secret { position: relative; }
.domains .domains-secret .domains-input { padding-right: 3rem; }
.domains .domains-secret button { position: absolute; inset: 0 0 0 auto; width: 2.75rem; display: flex; align-items: center; justify-content: center; color: var(--e-muted); border-radius: .375rem; }
.domains .domains-secret button:hover { color: var(--e-fg); }
.domains .domains-secret .domains-i { width: 1.25rem; height: 1.25rem; }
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
{{-- Phone: the calling code sits in the field's left edge; label and messages span the row. --}}
.domains .domains-phone { display: grid; grid-template-columns: auto minmax(0, 1fr); align-content: start; }
.domains .domains-phone > :not(.domains-phone__code, .domains-input), .domains .domains-phone__code[hidden] + .domains-input { grid-column: 1 / -1; }
.domains .domains-phone__code { display: flex; align-items: center; padding: 0 .75rem; font-size: .875rem; color: var(--e-muted);
    background: var(--e-field); border: 1px solid var(--e-line); border-right: 0; border-radius: .375rem 0 0 .375rem; }
.domains .domains-phone__code[hidden] { display: none; }
.domains .domains-phone__code:not([hidden]) + .domains-input { border-top-left-radius: 0; border-bottom-left-radius: 0; }
@media (max-width: 639px) { .domains .domains-fields { grid-template-columns: minmax(0, 1fr); } }
.domains .domains-checkbox { display: flex; align-items: flex-start; gap: .625rem; font-size: .875rem; cursor: pointer; padding-block: .25rem; }
.domains .domains-checkbox input { width: 1.125rem; height: 1.125rem; flex: none; margin-top: .25rem; accent-color: var(--e-accent); }
.domains input[type="checkbox"] { color-scheme: light; }
.dark .domains input[type="checkbox"] { color-scheme: dark; }
