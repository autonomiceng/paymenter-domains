{{-- MIT, Copyright (c) 2026 Autonomic Engineering. A domain's DNS records: one list, one record edited at a time. $form is the open record form: key, row, errors, said (why we refused it), failed (how the save ended: DnsPage::ending), delete. $said: the refusal when no form comes back. --}}
@use('Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementProgress')
@use('Paymenter\Extensions\Servers\Domains\Management\Records\DnsRecord')
@use('Paymenter\Extensions\Servers\Domains\Management\Records\OwnerRecords')
@use('Paymenter\Extensions\Servers\Domains\Presentation\DsState')
@use('Paymenter\Extensions\Servers\Domains\Presentation\RequestStatus')
@php
    $domain = $page->domain; $here = $domain->management['dns']['url']; $saved = $page->saved; $moving = $page->moving; $state = $saved ? ($switch === 'failed' && $saved['wait'] === null ? 'failed' : $saved['state']) : null; $count = $page->partial ? null : count($page->list);
    $title = $saved ? 'Saved DNS records' : 'DNS records'; $busy = $page->sending || $moving; $blocked = $domain->management['dns']['blocked'] ?? false;
    // A change that may have reached the registrar leaves nobody sure which nameservers answer.
    $sent = isset($moving['new']); $servers = $sent ? $moving : $saved;
@endphp
@component('layouts.app', ['title' => $title, 'sidebar' => true])
<div class="container mt-14"><div class="domains">
@include('domains::partials.styles')
<x-domains::customer.head :title="$title" :crumbs="[['Domains', route('domains.domains.index')], [$domain->name, $domain->actions['show']]]" :demo="$domain->demo" :test="$domain->testEnvironment" :store="$storeMode">
<x-slot:actions>@unless ($form || $blocked)<a class="domains-btn domains-btn--{{ $saved && !$busy ? 'primary' : 'secondary' }} domains-btn--sm" @if ($page->editable && !$page->full) href="{{ $here }}?add=1" @else aria-disabled="true" @endif>Add record</a>@endunless</x-slot:actions>
</x-domains::customer.head>
<div class="domains-sheet" data-piece="sheet">
<section class="domains-panel" aria-label="DNS records">
<div class="domains-dns-state" data-domains-key="dns" data-domains-state="{{ $moving ? 'moving' : ($state ?? 'in_use') }}">
@if ($blocked)<p>Stop forwarding to edit DNS records.</p>
@if (!empty($domain->management['forwarding']['actions']))<a class="domains-a" href="{{ $domain->actions['show'] }}?edit=stop-forwarding#confirm-forwarding">Stop forwarding</a>@endif
@elseif ($moving)<p>@include('domains::management.pending', ['setting' => 'nameservers', 'progress' => $moving])</p>
@elseif (!$saved)<p><span class="domains-panel-st" data-domains-tone="ok">In use</span></p>
@else<p><span class="domains-panel-st" data-domains-tone="muted">Not in use.</span>
@if ($state === 'ds')<a class="domains-a" href="{{ $domain->actions['show'] }}#ds">Remove all DS records</a> in DNSSEC before switching nameservers.
@elseif (in_array($state, ['wait', 'unread'], true))@include('domains::partials.ticket-text', ['text' => DsState::waitText($saved['wait'])])
@elseif ($state === 'failed')<span class="domains-tone-text-err" role="alert">The nameservers weren’t changed. Try again{{ '' }}@include('domains::partials.contact-support', ['before' => ', or ', 'supportLabel' => 'open a ticket']).</span>
@elseif ($state === 'unconfirmed')<span class="domains-tone-text-err" role="alert">{{ RequestStatus::NOT_CONFIRMED.ManagementProgress::CHECK_FIRST }}</span>
@else Records saved here do nothing until you switch to them.@endif</p>@endif
@if ($saved && !$form && !$moving)<a class="domains-btn domains-btn--secondary domains-btn--sm" @if ($saved['ready']) href="{{ $here }}?switch=1#switch-nameservers" data-dialog-open @else aria-disabled="true" @endif>{{ match ($count) { null => 'Switch nameservers', 0 => 'Switch with no records', 1 => 'Switch to this record', default => 'Switch to these records' } }}</a>@endif
@if ($servers)
@foreach (['wide', 'fold'] as $place)
@if ($place === 'fold')<details class="domains-more domains-dns-fold"><summary>{{ $sent ? ($servers['now'] ? 'Previous and new nameservers' : 'New nameservers') : 'Current and new nameservers' }}</summary>@endif
<dl class="domains-dns-servers">@foreach (array_filter([$sent ? 'Previous nameservers' : 'Nameservers in use now' => $servers['now'], ($servers['free'] ?? true) ? 'New nameservers, free' : 'New nameservers' => $servers['new']]) as $label => $names)<dt>{{ $label }}</dt><dd>@foreach ($names as $server)<span class="domains-mono">{{ $server }}</span>@endforeach</dd>@endforeach</dl>
@if ($place === 'fold')</details>@endif
@endforeach
@endif
</div>
@if ($page->partial)<p class="domains-dns-none">We couldn’t check SRV records. Try again{{ '' }}@include('domains::partials.contact-support', ['before' => ', or ', 'supportLabel' => 'open a ticket']).</p>@endif
@if ($saved['ready'] ?? false)
<dialog class="domains-confirm" id="switch-nameservers" aria-labelledby="switch-nameservers-title" @if ($switch === 'ask') open @endif>
<form method="POST" action="{{ $here }}">
@include('domains::partials.form-key', ['action' => 'dns'])
<input type="hidden" name="do" value="switch"><input type="hidden" name="digest" value="{{ $page->digest }}">
<h3 id="switch-nameservers-title" class="domains-h3">{{ match ($count) { null => 'Switch nameservers?', 0 => 'Switch with no records?', 1 => 'Switch to this record?', default => 'Switch to these '.$count.' records?' } }}</h3>
<p>{{ $count !== 0 ? 'Your website or email may stop working if records are missing.' : 'Your website and email won’t work until you add records here.' }}</p>
<div class="domains-buttons">
@if ($switch === 'ask')<a class="domains-btn domains-btn--secondary" href="{{ $here }}">Cancel</a>@else<button type="button" class="domains-btn domains-btn--secondary" data-dialog-close autofocus>Cancel</button>@endif
<button type="submit" class="domains-btn domains-btn--primary">Switch nameservers</button>
</div>
</form>
</dialog>
@endif
@isset($said)<p class="domains-dns-none" role="alert"><span class="domains-tone-text-err">{{ $said }}</span></p>@endisset
{{-- A new record, or one whose row now shows a change that is not finished. --}}
@if ($form && !in_array($form['key'], array_column($page->list, 'key'), true))@include('domains::management.dns-form')@endif
@if ($page->list)
<div role="table" aria-label="DNS records">
<div class="domains-dns-row domains-dns-head" role="row"><span role="columnheader">Name</span><span role="columnheader">Type</span><span role="columnheader">Value</span><span role="columnheader"><span class="domains-sr">Edit</span></span></div>
@foreach ($page->list as $item)
@if ($form && $form['key'] === $item['key'])<div role="row"><div role="cell">@include('domains::management.dns-form')</div></div>@continue @endif
@php [$value, $detail] = $page::value($item['row']); $owner = DnsRecord::owner($item['row']); $sending = $item['sending'] ?? false; @endphp
<div @class(['domains-dns-row', 'domains-dns-row--pending' => $sending]) role="row" data-domains-key="{{ $item['key'] }}">
<span role="cell">@if ($owner !== ''){{ $owner }}<span class="domains-muted">.{{ $domain->name }}</span>@else{{ $domain->name }}@endif</span>
<span role="cell">{{ $item['row']['type'] }}</span>
<span role="cell">{{ $value }}@if ($detail)<span class="domains-sub">{{ $detail }}</span>@endif @if ($sending)<span class="domains-sub">@include('domains::management.pending', ['setting' => 'dns', 'progress' => $page->sending])</span>@endif</span>
<span role="cell">@if (!$blocked && $item['action'] && !$sending)<a class="domains-btn domains-btn--secondary domains-btn--sm" @if ($page->editable) href="{{ $here }}?edit={{ $item['key'] }}#record" @else aria-disabled="true" @endif aria-label="Edit {{ $item['row']['type'] }} record {{ $owner === '' ? $domain->name : $owner }}">Edit</a>@endif</span>
</div>
@endforeach
</div>
@elseif (!$page->partial)
<p class="domains-dns-none">No records.</p>
@endif
@if ($page->full)<p class="domains-dns-none">{{ OwnerRecords::FULL }}</p>@endif
</section>
</div>
@include('domains::partials.client-script')
{{-- The poll reloads the page, which would lose what is typed. --}}
@unless ($form)@include('domains::management.management-poll')@endunless
</div></div>
@endcomponent
