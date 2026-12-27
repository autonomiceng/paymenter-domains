{{-- MIT, Copyright (c) 2026 Autonomic Engineering. Demo and Test tags: one neutral look that takes the skin's secondary text colour, else the page's muted text. Shared by the client stylesheet and inline tags on staff and native pages; both themes set .dark on a parent. --}}
.domains-tag-tip { position:absolute; width:1px; height:1px; overflow:hidden; clip-path:inset(50%); white-space:nowrap; }
{{-- Body font even inside a mono domain-name heading. --}}
.domains-demo-tag { border:1px solid color-mix(in srgb, currentColor 22%, transparent); background:none; color:var(--panel-fg-2, var(--e-muted, var(--gray-500))); font-family:var(--font-sans, system-ui, sans-serif); letter-spacing:0; }
.dark .domains-demo-tag { color:var(--panel-fg-2, var(--e-muted, var(--gray-400))); }
