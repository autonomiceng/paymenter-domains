{{-- MIT, Copyright (c) 2026 Autonomic Engineering. The page notice row (DESIGN.md Panels, Notices): one sentence under the head and
     its one action, after the state mark of its tone (a hexagon, as in every status). $tone is the notice tone (prog, warn, err); $action is [label, url, button] or null.
     A button is primary unless the page has its own ($action['tone']); it can open a dialog ($action['dialog']) and is off without a url. --}}
@props(['tone' => 'prog', 'action' => null, 'variant' => 'page', 'state' => null])
@if ($variant === 'section')
<div class="domains-notice domains-notice--sec" data-piece="notice" role="status" {{ $attributes }}><div class="domains-notice__tx">{{ \Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Value::state($state ?? \Paymenter\Extensions\Servers\Domains\Presentation\State::UnderReview, \Paymenter\Extensions\Servers\Domains\Presentation\Reader::Customer) }}<span class="domains-sub" data-piece="sub">{{ $slot }}</span></div>@if ($action)<a class="domains-a" href="{{ $action['url'] }}">{{ $action['label'] }}</a>@endif</div>
@else
<div class="domains-notice domains-notice--{{ $tone }}" data-piece="notice" @if ($state) data-domains-state="{{ $state->value }}" @endif role="status"><span class="domains-notice__mark domains-status domains-tone-{{ $tone }}" aria-hidden="true"></span><span class="domains-notice__tx">{{ $slot }}</span>@if ($action) <a class="{{ ($action['button'] ?? false) ? 'domains-btn domains-btn--'.($action['tone'] ?? 'primary').' domains-btn--sm' : 'domains-a' }}" @if ($action['url']) href="{{ $action['url'] }}" @else aria-disabled="true" @endif @if ($action['dialog'] ?? false) data-dialog-open @endif>{{ $action['label'] }}</a>@endif</div>
@endif
