{{-- MIT, Copyright (c) 2026 Autonomic Engineering. A customer table surface (DESIGN.md Panels, Tables): one box with its toolbar, the
     table or its empty line, then the one pager. Rows stack on phones through domains-stackable on the table itself. --}}
@props(['label', 'toolbar' => null])
<section class="domains-panel" data-piece="table" aria-label="{{ $label }}">@if ($toolbar !== null)<div class="domains-toolbar">{{ $toolbar }}</div>@endif{{ $slot }}</section>
