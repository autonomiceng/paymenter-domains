{{-- MIT, Copyright (c) 2026 Autonomic Engineering. A domain's DNS records: one list, one record edited at a time. $form is the open record form: key, row, errors, said (why we refused it), failed (how the save ended: DnsPage::ending), delete. $said: the refusal when no form comes back. --}}
@use('Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementForms')
@use('Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementProgress')
@use('Paymenter\Extensions\Servers\Domains\Management\Records\DnsRecord')
@use('Paymenter\Extensions\Servers\Domains\Management\Records\OwnerRecords')
@use('Paymenter\Extensions\Servers\Domains\Presentation\DsState')
@use('Paymenter\Extensions\Servers\Domains\Presentation\RequestStatus')
@php
    $checking ??= false; $readFailed ??= false;
    // Show the comparison in place of the current record. The draft keeps the original key.
    $position = $form['key'] ?? null;
    $conflict = $position !== null && !$page->entry($position) && !$readFailed;
    $matches = $conflict ? $page->matches($form['set'] ?? '') : [];
    $currentRecord = count($matches) === 1 ? $matches[0] : null;
    $position = $currentRecord['key'] ?? $position;
    $domain = $page->domain; $here = $domain->management['dns']['url']; $saved = $page->saved; $moving = $page->moving; $state = $saved ? ($switch === 'failed' && $saved['wait'] === null ? 'failed' : $saved['state']) : null; $count = $page->partial ? null : count($page->list);
    $checkUrl = $here.'?'.http_build_query(['check' => 1] + ($intent ?? []));
    $retryUrl = empty($intent) ? $here : $here.'?'.http_build_query($intent);
    $title = $saved ? 'Saved DNS records' : 'DNS records'; $busy = $page->sending || $moving; $blocked = $domain->management['dns']['blocked'] ?? false;
    // A change that may have reached the registrar leaves nobody sure which nameservers answer.
    $sent = isset($moving['new']);
    // The registry lists another registrar: the records stay here to copy (OwnedDomains::offeredSettings).
    $left = !empty($domain->management['dns']['unavailable']);
    // Why records can't be added or edited, in one line under the state. Without a reason to give, the page has no buttons.
    $stopped = match (true) { $form || $blocked => null, $left => 'DNS hosting ended at transfer. '.$domain->dnsNotice, $busy => OwnerRecords::BUSY,
        $page->editable => $page->full ? OwnerRecords::FULL : null, default => collect($domain->management)->pluck('resumes')->filter()->first() };
@endphp
@component('layouts.app', ['title' => $domain->name.' - '.$title, 'sidebar' => true])
<div class="container mt-14"><div class="domains" data-dns-page="{{ $page->digest }}">
@include('domains::partials.styles')
<x-domains::customer.head :title="$title" :crumbs="[['Domains', route('domains.domains.index')], [$domain->name, $domain->actions['show']]]" :demo="$domain->demo" :test="$domain->testEnvironment" :store="$storeMode">
<x-slot:actions>@if (!$form && !$blocked && $page->types(null) && ($page->editable || $stopped))<a class="domains-btn domains-btn--{{ $saved && !$busy ? 'primary' : 'secondary' }} domains-btn--sm" @if ($page->editable && !$page->full) href="{{ $here }}?add=1" @else aria-disabled="true" aria-describedby="dns-stopped" @endif>Add record</a>@endif</x-slot:actions>
</x-domains::customer.head>
@if ($saved && !$moving && !$blocked)
<x-domains::customer.notice tone="warn" :action="$form || !$saved['ready'] && $saved['wait'] === null && !$stopped ? null : ['label' => 'Change nameservers', 'url' => $saved['ready'] ? $here.'?switch=1'.(empty($saved['readOnSwitch']) ? '#confirm-nameservers' : '') : null, 'button' => true, 'tone' => 'secondary', 'dialog' => empty($saved['readOnSwitch'])]">{{ $switch === 'changed' ? OwnerRecords::SWITCH_CHANGED : OwnerRecords::SAVED_EFFECT }}</x-domains::customer.notice>
@endif
@if (($saved['ready'] ?? false) && (empty($saved['readOnSwitch']) || $switch === 'ask'))
{{-- The same confirm step as the Nameservers editor on the domain page. --}}
<form method="POST" action="{{ $here }}" data-confirm data-dns-switch>
@include('domains::partials.form-key', ['action' => 'dns'])
<input type="hidden" name="do" value="switch"><input type="hidden" name="digest" value="{{ $page->digest }}">
@include('domains::management.owner-confirm', ['id' => 'nameservers', 'open' => $switch === 'ask', 'cancel' => $here, 'title' => 'Change nameservers?', 'tone' => 'primary', 'button' => 'Change nameservers',
    'facts' => [['label' => 'Current', 'value' => $saved['now']], ['label' => 'New', 'value' => $saved['new']]], 'risk' => ManagementForms::ownRisk($count)])
</form>
@endif
<div class="domains-sheet" data-piece="sheet">
<section class="domains-panel" aria-label="DNS records">
<div class="domains-dns-state" data-domains-key="dns" data-domains-state="{{ $left ? 'ended' : ($moving ? 'moving' : ($state ?? 'in_use')) }}">
@if ($blocked)<p>Stop forwarding to edit DNS records.</p>
@if (!empty($domain->management['forwarding']['actions']))<a class="domains-a" href="{{ $domain->actions['show'] }}?edit=stop-forwarding#confirm-forwarding">Stop forwarding</a>@endif
@elseif ($moving)<p>@include('domains::management.pending', ['setting' => 'nameservers', 'progress' => $moving])</p>
@elseif (!$saved && !$left)<p><span class="domains-panel-st" data-domains-tone="ok">In use</span></p>
@elseif ($state === 'ds')<p><a class="domains-a" href="{{ $domain->actions['show'] }}#ds">Remove all DS records</a> in DNSSEC before switching nameservers.</p>
@elseif (in_array($state, ['wait', 'unread'], true))<p>@include('domains::partials.ticket-text', ['text' => DsState::waitText($saved['wait'])])</p>
@elseif ($state === 'failed')<p><span class="domains-tone-text-err" role="alert">The nameservers weren’t changed. Try again{{ '' }}@include('domains::partials.contact-support', ['before' => ', or ', 'supportLabel' => 'open a ticket']).</span></p>
@elseif ($state === 'unconfirmed')<p><span class="domains-tone-text-err" role="alert">{{ RequestStatus::NOT_CONFIRMED.ManagementProgress::CHECK_FIRST }}</span></p>
@endif
@include('domains::management.dns-read')
@if ($stopped)<p id="dns-stopped" data-management-waiting="dns">{{ $stopped }}</p>@endif
@if ($sent)
<dl class="domains-dns-servers">@foreach (array_filter(['Previous nameservers' => $moving['now'], $moving['free'] ? 'New nameservers, free' : 'New nameservers' => $moving['new']]) as $label => $names)<div><dt>{{ $label }}</dt><dd>@include('domains::management.nameserver-list', ['servers' => $names])</dd></div>@endforeach</dl>
@endif
</div>
@if (!$readFailed && !$checking && $page->partial)
<p class="domains-dns-none"><span class="domains-tone-text-err">{{ $page->hostsUnread() ? 'We could only check SRV records.' : 'We couldn’t check SRV records.' }}</span>
@if (!$form && !empty($saved['readOnSwitch']))<a class="domains-a" href="{{ $retryUrl }}">Try again</a>{{ '' }}@include('domains::partials.contact-support', ['before' => ', or ', 'supportLabel' => 'open a ticket']).
@elseif (!$form)@include('domains::partials.contact-support', ['supportLabel' => 'Open a ticket', 'after' => '.'])@endif</p>
@endif
@isset($said)<p class="domains-dns-none" role="alert"><span class="domains-tone-text-err">{{ $said }}</span></p>@endisset
{{-- A new record, or one whose row now shows a change that is not finished. --}}
@if ($form && !in_array($position, array_column($page->list, 'key'), true))@include('domains::management.dns-form')@endif
@if ($page->list || $form)
<div role="table" aria-label="DNS records">
<div class="domains-dns-row domains-dns-head" role="row"><span role="columnheader">Name</span><span role="columnheader">Type</span><span role="columnheader">Value</span><span role="columnheader"><span class="domains-sr">Edit</span></span></div>
@foreach ($page->list as $item)
@if ($form && $position === $item['key'])<div role="row"><div role="cell">@include('domains::management.dns-form')</div></div>@continue @endif
@php [$value, $detail] = $page::value($item['row']); $owner = DnsRecord::owner($item['row']); $sending = $item['sending'] ?? false; @endphp
<div @class(['domains-dns-row', 'domains-dns-row--pending' => $sending]) role="row" data-domains-key="{{ $item['key'] }}" @if (!$form && !$checking) data-dns-set="{{ $page::recordSet($item['row']) }}" @endif @if ($sending && request()->integer('sent') === $page->sending['id']) tabindex="-1" data-dns-saved @endif>
<span role="cell">@if ($owner !== ''){{ $owner }}<span class="domains-muted">.{{ $domain->name }}</span>@else{{ $domain->name }}@endif</span>
<span role="cell">{{ $item['row']['type'] }}</span>
<span role="cell">{{ $value }}@if ($detail)<span class="domains-sub">{{ $detail }}</span>@endif @if ($sending)<span class="domains-sub">@include('domains::management.pending', ['setting' => 'dns', 'progress' => $page->sending])</span>@endif</span>
<span role="cell">@if (!$form && (!$page->unsupported() || $item['action'] === 'srv') && !$blocked && $item['action'] && !$sending && ($page->editable || $stopped))<a class="domains-btn domains-btn--secondary domains-btn--sm" @if ($page->editable) href="{{ $here }}?edit={{ $item['key'] }}#record" @else aria-disabled="true" aria-describedby="dns-stopped" @endif aria-label="Edit {{ $item['row']['type'] }} record {{ $owner === '' ? $domain->name : $owner }}">Edit</a>@endif</span>
</div>
@endforeach
</div>
@elseif (!$page->partial)
<p class="domains-dns-none">No records.</p>
@endif
@if ($page->unsupported() && $page->editable && !$form)
@php $remove = array_filter($page->list, static fn(array $item) => $item['action'] === 'dns' && !empty($item['row']['unsupported'])); @endphp
<details class="domains-dns-removal">
<summary>Remove unsupported records to edit the others</summary>
<div>
@if (isset($page->types(null)['SRV']))<p>You can edit SRV records separately.</p>@endif
<ul>
@foreach ($remove as $item)
<li>{{ $item['row']['type'] }} <span>{{ ltrim(DnsRecord::owner($item['row']).'.'.$domain->name, '.') }}</span></li>
@endforeach
</ul>
<p>All other records stay. Services that rely on {{ count($remove) === 1 ? 'this record' : 'these records' }} may stop working.</p>
<form method="POST" action="{{ $here }}">
@include('domains::partials.form-key', ['action' => 'dns'])
<input type="hidden" name="do" value="remove_unsupported"><input type="hidden" name="digest" value="{{ $page->digest }}">
<button class="domains-btn domains-btn--outline-danger" type="submit">Remove {{ count($remove) }} {{ count($remove) === 1 ? 'record' : 'records' }}</button>
</form>
</div>
</details>
@endif
</section>
</div>
@include('domains::partials.client-script')
@if ($checking)@include('domains::management.dns-check')@endif
{{-- The poll reloads the page, which would lose what is typed. --}}
@unless ($form)@include('domains::management.management-poll')@endunless
</div></div>
@endcomponent
