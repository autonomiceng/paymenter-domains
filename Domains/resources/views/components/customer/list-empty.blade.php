{{-- MIT, Copyright (c) 2026 Autonomic Engineering. An empty list (DESIGN.md Panels, Tables, Empty): one line that says what is
     missing, then the next step as the slot. No icon. A list that has never had rows shows it alone; a tab or search without rows
     keeps its column heads and holds it as the one row. --}}
@props(['text'])
<p class="domains-list-empty" data-piece="list-empty" {{ $attributes }}>{{ $text }}@if (trim((string) $slot) !== ''){{ ' ' }}{{ $slot }}@endif</p>
