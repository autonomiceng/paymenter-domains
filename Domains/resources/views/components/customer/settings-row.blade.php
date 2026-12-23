{{-- MIT, Copyright (c) 2026 Autonomic Engineering. One setting on the domain page, the customer side of Panel\SettingsRow: the label with its "?"
     (help) and any read status under it (status), then the value and the action column. The row keeps the setting's id for links and polls, and
     its key and what it opens now (DomainSheet), as the staff row does. --}}
@props(['id', 'label', 'help' => false, 'pending' => false, 'status' => null, 'opens' => null])
<li @class(['domains-row', 'domains-row--pending' => $pending]) id="{{ $id }}" data-piece="settings-row" data-domains-key="{{ strtr($id, '-', '_') }}" @if ($opens !== null) data-domains-opens="{{ $opens }}" @endif><span class="domains-row__l">{{ $label }}@if ($help)@include('domains::partials.help', ['id' => $id, 'label' => $label])@endif{{ $status }}</span>
{{ $slot }}
</li>
