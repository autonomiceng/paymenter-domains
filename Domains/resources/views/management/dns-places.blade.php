{{-- MIT, Copyright (c) 2026 Autonomic Engineering. The DNS records row by place (RecordFamilies::places): who keeps records for the domain, the place in use first, each with whether it is in use and its own button.
     One piece for both pages. Staff's lines (Panel\Row::lines) bring what stands under each name and their control; the customer's are worked out here. --}}
@php
    $staff ??= false; $families = \Paymenter\Extensions\Servers\Domains\Presentation\RecordFamilies::class;
    if (!$staff) {
        $idle = $section['idle'] ?? null; $panel = $section['panel'] ?? null;
        $total = isset($section['inventory']) ? count($inventory) : count($records ?? []) + count($section['fixed'] ?? []) + count($inventory);
    }
@endphp
<ul class="domains-places">
@foreach ($places as $place)
@php($used = $place['in_use'])
<li data-domains-place="{{ $place['key'] }}" @if ($used) data-domains-in-use @endif>
<span class="domains-row__v">{{ $place['name'] }}
@if ($staff)@isset($place['under'])<span class="domains-panel-sub" @if ($place['under'] === $families::SUSPENDED) data-domains-tone="warn" @endif>{{ $place['under'] }}</span>@endisset
@elseif ($place['key'] === 'ours' && ($section['family']['suspended'] ?? false))<span class="domains-sub"><span class="domains-tone-text-warn">{{ $families::SUSPENDED }}</span></span>
{{-- Hosting that came after the domain: the nameserver editor opens with our set chosen. Never switched for the customer, whose records may be at the registrar. --}}
@elseif ($place['key'] === 'ours' && ($section['family']['switch'] ?? false) && $sheet->action('nameservers') === 'nameservers' && ($domain->management['nameservers']['defaultServers'] ?? []))<span class="domains-sub"><a class="domains-a" data-dialog-open href="{{ $show }}?edit=nameservers&amp;set=site#edit-nameservers">Use these nameservers</a></span>
@elseif ($place['key'] === 'registrar' && !$used)@isset($idle['count'])<span class="domains-sub">{{ \Paymenter\Extensions\Servers\Domains\Presentation\DomainSheet::saved($idle['count']) }}</span>@endisset
@elseif ($place['key'] === 'registrar' && $display)@include('domains::management.record-family-status', ['family' => $display])
@elseif ($place['key'] === 'registrar' && $records === null && $familyState === 'unknown')
@elseif ($place['key'] === 'registrar' && ($records === null || $partial))@if ($initial || $records === null && ($section['family']['state'] ?? null) === 'unknown'){{ $value::state($st::Checking, $customer) }}@else<x-domains::customer.unread :cause="$waits" />@endif
@elseif ($place['key'] === 'registrar')<span class="domains-sub">{{ $total }} {{ $total === 1 ? 'record' : 'records' }}</span>
{{-- Read but not changeable here: why, once, with the next step. --}}
@if (!$section['actions'] && !$inventory && empty($section['waiting']) && empty($domain->management['forwarding']['progress']['pending']))<span class="domains-sub">You can’t change DNS records here yet.@include('domains::partials.contact-support', ['before' => ' ', 'after' => ' for a change.'])</span>@endif
@endif</span>
<span @class(['domains-panel-st' => $used, 'domains-muted' => !$used]) @if ($used) data-domains-tone="ok" @endif>{{ $used ? $families::IN_USE : $families::NOT_IN_USE }}</span>
<span class="domains-row__a">
@if ($staff){{ $place['control'] ?? '' }}
@elseif ($place['key'] === 'registrar' && $used && $action === 'dns')<a class="domains-a" href="{{ $section['url'] }}" aria-label="Edit {{ $label }}">Edit</a>
@elseif ($place['key'] === 'registrar' && !$used && $idle)<a class="domains-a" href="{{ $idle['url'] }}">{{ $idle['edit'] ? ($idle['count'] === 0 ? 'Add' : 'Edit').' at '.$place['name'] : 'View' }}</a>
@elseif ($place['key'] === 'other')<span class="domains-muted">Edit with your provider</span>
@elseif ($place['key'] === 'ours' && isset($panel['sign_in']) && ($action === 'hosting' || !$used))<form method="POST" action="{{ $panel['sign_in'] }}" target="_blank">@csrf<button class="domains-a domains-linkbtn">{{ $panel['label'] }}<x-ri-external-link-line class="domains-i" aria-hidden="true" /></button></form>
@elseif ($place['key'] === 'ours' && $panel && ($action === 'hosting' || !$used))<a class="domains-a" href="{{ $panel['url'] }}" @if (!empty($panel['target'])) target="{{ $panel['target'] }}" @endif @if (($panel['target'] ?? null) === '_blank') rel="noopener noreferrer" @endif>{{ $panel['label'] }}@if ($panel['external'] ?? false)<x-ri-external-link-line class="domains-i" aria-hidden="true" />@endif</a>
@elseif ($place['key'] === 'ours' && $action === 'support' && !($ticketShown ?? false))@include('domains::partials.contact-support', ['supportLabel' => \Paymenter\Extensions\Servers\Domains\Presentation\Missing::ticket('#')['label']])
@endif
</span>
</li>
@endforeach
</ul>
