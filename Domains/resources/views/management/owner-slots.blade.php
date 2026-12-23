{{-- MIT, Copyright (c) 2026 Autonomic Engineering. The slots under a domain's title: what it is, until when, at what price and, once issued, its renewal invoice (DomainPage::slots). Only the status has a mark and a colour. --}}
@if ($state ?? null)<div><dt>Status</dt><dd>{{ $state }}</dd></div>@endif
@foreach (\Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::slots($domain, $summary ?? null, $support) as $label => $slot)
<div @class(['domains-slots__wide' => $slot['wide'] ?? false])><dt>{{ $slot['label'] ?? $label }}</dt><dd>@if ($slot['missing'] ?? false)<x-domains::customer.unread :cause="$slot['cause']" :fix="$slot['fix'] ?? null" :calm="$slot['calm'] ?? false" />@elseif ($slot['url'] ?? null)<a class="domains-a domains-a--alone" href="{{ $slot['url'] }}">{{ $slot['value'] }}</a>@else{{ $slot['value'] }}@endif
@if (!($slot['missing'] ?? false) && (($slot['note'] ?? null) || ($slot['support'] ?? false)))<span class="domains-sub">{{ $slot['note'] ?? '' }}@isset($slot['at']) @include('domains::partials.moment', ['at' => $slot['at']]).@endisset @if ($slot['support'] ?? false)@include('domains::partials.contact-support')@endif</span>@endif</dd></div>
@endforeach
