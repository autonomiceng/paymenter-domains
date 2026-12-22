@use('Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay')
{{-- MIT, Copyright (c) 2026 Autonomic Engineering. Settings rows for $caps (customer.settings-row): label with help, current value as a State or On/Off, one action. Editors open in a dialog; risky toggles confirm in one. --}}
@php $show = $domain->actions['show']; $initial = \Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::initialRead($domain); @endphp
@php $fills = \Paymenter\Extensions\Servers\Domains\Presentation\Missing::fills(...); $value = \Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Value::class; $st = \Paymenter\Extensions\Servers\Domains\Presentation\State::class; $plain = \Paymenter\Extensions\Servers\Domains\Presentation\Plain::class; $customer = \Paymenter\Extensions\Servers\Domains\Presentation\Reader::Customer; @endphp
{{-- The page hint already gives the read time; a row says As of only when its own time differs. --}}
@php $instant = static fn ($at) => $at === null ? null : ($at instanceof \DateTimeInterface ? $at->getTimestamp() : (is_numeric($at) ? (int) $at : strtotime((string) $at))); $asOf = static fn ($at) => $at && $instant($at) !== $instant($readAt ?? null); @endphp
@php $caps ??= array_values(array_diff(array_keys($domain->management), ['auto_renew_off'])); @endphp
@foreach ($caps as $cap)
@continue($cap === 'privacy' && !\Paymenter\Extensions\Servers\Domains\Presentation\PrivacyVisibility::SHOWN)
@php
    $section = $domain->management[$cap] ?? null;
    $departurePaused = $domain->departureSuspected && in_array($cap, ['lock','auth_code_email','contacts','nameservers','ds'], true);
    $pausedState = $cap === 'ds' ? (($section['records'] ?? null) === null ? null : (bool) $section['records']) : ($section['state'] ?? null);
    $retry = $section['retry'] ?? null;
    $confirmStep = $retry && ($retry['confirm'] ?? false) ? $retry['action'] : null;
    $failed = session('domains_failed_form');
    $editUrl = $show.'?edit='.$cap.'#edit-'.$cap;
    $editOpen = $section !== null && (request()->query('edit') === $cap || $retry !== null
        || ($failed !== null && in_array($failed, array_filter([$section['url'] ?? null, ...array_values($section['actions'] ?? [])]), true)));
    $records = $section['records'] ?? null;
    $inventory = $cap === 'dns' ? \Paymenter\Extensions\Servers\Domains\Presentation\RecordFamilies::dnsInventory($section ?? []) : [];
    $reportsTtl = collect($inventory)->contains(fn ($record) => isset($record['ttl']));
    $label = $cap === 'auth_code_email' ? 'Email auth code' : ($section['label'] ?? 'Nameservers');
    $state = $section['state'] ?? null;
    // Stopped reads need our team, so they promise no time. When the page notice says so, with the one Contact support, the rows stay quiet.
    $waits = \Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::checkHeld($domain) ? (\Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::readHeldSaid($notice ?? null) ? null : \Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::TEAM_CHECK) : $fills('within a day');
    $dsRefusal = $section['off'] ?? false;
    $familyLabel = !$dsRefusal && isset($section['family']) && empty($section['family']['limited']) && !($section['family_only'] ?? false) && !($cap === 'nameservers' && !($section['current'] ?? []) && ($section['family']['state'] ?? null) === 'unknown');
    // The family status beside the label says Missing, Checking or Partial. A full read shows no status, so the value says what was found.
    $familyState = $familyLabel ? ($section['family']['state'] ?? null) : null;
    // While the demo registrar is paused, synced values are unknown: nothing to do until it resumes.
    $paused = $domain->syncPaused && in_array($cap, ['nameservers', 'dns', 'srv', 'glue', 'ds', 'lock', 'privacy'], true);
    // Until the first registrar read finishes, a row that says Checking has nothing current to change. Its action shows, turned off; the page notice says why.
    // A row whose family label says Checking counts too, even when it already shows the values we sent at registration.
    $checking = $initial && (match ($cap) { 'nameservers' => !($section['current'] ?? []), 'glue', 'ds' => $records === null, 'lock', 'privacy' => $state === null, 'contacts' => !$domain->owner, default => false }
        || ($familyState === 'unknown' && (($section['family']['initial_read_pending'] ?? false) || ($section['family']['read_checking'] ?? false))));
    if ($cap === 'privacy' && $section !== null) {
        $annual = MoneyDisplay::perYear($section['price']);
        $labels = ['privacy_enable' => 'Turn on', 'privacy_disable' => 'Turn off', 'privacy_purchase' => $section['free'] ? 'Turn on' : 'Add for '.$annual, 'privacy_renew' => 'Renew for '.$annual];
        $pick = static fn (array $keys) => array_intersect_key($section['actions'], array_flip(array_slice(array_values(array_filter($keys, fn ($key) => isset($section['actions'][$key]))), 0, 1)));
        $privacyActions = match (true) {
            $state === true => $pick(['privacy_disable', 'privacy_renew']),
            $state === false => $pick($section['free'] ? ['privacy_enable', 'privacy_purchase'] : ['privacy_purchase', 'privacy_enable']),
            default => $section['actions'],
        };
    }
    $display = !$paused && !$departurePaused && (!empty($section['family']['read_failed']) || !empty($section['family']['limited'])) ? $section['family'] : null;
    if (!$paused && !$departurePaused && ($recordFamilies['read_failed'] ?? false) && in_array($cap,['lock','privacy'],true)) {
        $display = ['kind'=>$cap,'state'=>'unknown','read_failed'=>true,'confirmed'=>$recordFamilies['switches'][$cap==='lock'?'locked':$cap]??null];
    }
@endphp
@continue($section === null && !($cap === 'nameservers' && $domain->syncPaused))
<x-domains::customer.settings-row :id="$cap" :label="$label" :help="array_key_exists($cap, \Paymenter\Extensions\Servers\Domains\Presentation\OwnerHelp::SECTIONS)" :help-note="$inventory && !$reportsTtl ? 'The registrar doesn’t report TTLs for these records.' : null" :pending="$section['progress']['pending'] ?? false">
<x-slot:status>@if (!$display && $familyLabel && !$departurePaused)@include('domains::management.record-family-status',['family'=>$section['family']])@endif
@if (!$departurePaused && ($section['progress'] ?? null) && !$section['progress']['pending'] && !($section['progress']['accepted'] ?? false))<span @class(['domains-sub', 'domains-tone-text-err' => ($section['progress']['tone'] ?? null) === 'err']) role="status">{{ $section['progress']['text'] }}@if ($section['progress']['support'] ?? false)@include('domains::partials.contact-support', ['before' => ' '])@endif</span>@endif</x-slot:status>
@if ($section['unavailable'] ?? false)
<span class="domains-row__v">
@if ($cap === 'srv')
@forelse ($records ?? [] as $record)
<span class="domains-sub domains-mono">_{{ $record['service'] }}._{{ $record['protocol'] }} SRV {{ $record['priority'] }} {{ $record['weight'] }} {{ $record['port'] }} {{ $record['target'] }}</span>
@empty
{{ $records === null ? $value::state($st::NotReadYet, $customer) : '0 records' }}
@endforelse
@else
<span id="departure-dns-stopped">DNS hosting ended at transfer<span class="domains-sub">{{ $domain->dnsNotice }}</span></span>
@endif
</span>
<span class="domains-row__a"><button class="domains-btn domains-btn--secondary domains-btn--sm" type="button" aria-label="Edit {{ $label }}" aria-disabled="true" aria-describedby="departure-dns-stopped">Edit</button></span>
@elseif ($departurePaused)
<span class="domains-row__v">@if ($cap === 'nameservers')@include('domains::management.nameserver-list', ['servers' => $section['current'] ?? []])@elseif ($cap === 'contacts'){{ $domain->owner['name'] ?? 'Not read yet' }}@if ($domain->owner)<span class="domains-sub">{{ $domain->owner['email'] }}</span>@endif @elseif ($cap === 'auth_code_email'){{ $section['route'] }}@else{{ $pausedState === null ? $value::state($st::NotReadYet, $customer) : $value::plain($pausedState ? $plain::On : $plain::Off) }}@endif<span class="domains-sub" id="departure-{{ $cap }}-pause">Paused while we check this domain.</span></span>
<span class="domains-row__a"><button class="domains-btn domains-btn--secondary domains-btn--sm" type="button" aria-disabled="true" aria-describedby="departure-{{ $cap }}-pause">{{ match($cap) { 'lock' => $state === true ? 'Turn off' : 'Turn on', 'auth_code_email' => 'Email code', 'ds' => 'Add DS record', default => 'Edit' } }}</button></span>
@elseif (!$display && ($section['family_only'] ?? false) && !($section['off'] ?? false) && !($section['progress']['pending'] ?? false))
<span class="domains-row__v">@if ($cap === 'glue' && empty($section['family']['limited']))@if ($section['family']['hosts'] ?? [])@include('domains::management.nameserver-list', ['servers' => $section['family']['hosts']])@elseif (($section['family']['state'] ?? null) === 'partial')<span class="domains-muted">No glue records known here</span>@endif @endif @include('domains::management.record-family-status',['family'=>$section['family'],'asValue'=>true])</span>
@elseif ($section['progress']['pending'] ?? false)
<span class="domains-row__v">
@if ($cap==='ds' && isset($section['progress']['state']))<strong data-ds-state>{{ $section['progress']['state'] }}</strong>@endif
@if ($display)@include('domains::management.record-family-status',['family'=>$display])
@elseif (!$paused && $cap === 'nameservers' && ($section['current'] ?? []))
@include('domains::management.nameserver-list', ['servers' => $section['current']])
@endif
<span @class(['domains-checking' => ($section['progress']['tone'] ?? null) !== 'warning', 'domains-tone-text-warn' => ($section['progress']['tone'] ?? null) === 'warning', 'domains-sub' => ($section['progress']['tone'] ?? null) === 'warning' && !$paused && $cap === 'nameservers' && ($section['current'] ?? [])]) role="status" data-management-pending="{{ $cap }}" data-operation="{{ $section['progress']['id'] }}">{{ $section['progress']['text'] }}</span>
</span>
@else
@if ($display)
<span class="domains-row__v">@include('domains::management.record-family-status',['family'=>$display])</span>
@elseif ($paused)
<span class="domains-row__v"><x-domains::customer.unread :cause="$fills('when sync resumes')" /></span>
@elseif ($cap === 'nameservers')
<span class="domains-row__v">@if (!($section['current'] ?? []) && \Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::initialRead($domain)){{ $value::state($st::Checking, $customer) }}@elseif (!($section['current'] ?? []))<x-domains::customer.unread :cause="$waits" :calm="$waits === null" />@else @include('domains::management.nameserver-list', ['servers' => $section['current']])@endif</span>
@elseif ($dsRefusal)
<span class="domains-row__v">@if ($records !== null && ($section['family']['state'] ?? null) !== 'unsupported'){{ $value::plain($records ? $plain::On : $plain::Off) }}@elseif (isset($section['family']))@include('domains::management.record-family-status',['family'=>$section['family']])@else{{ $value::state($st::NotReadYet, $customer) }}@endif</span>
@elseif (in_array($cap, ['dns', 'srv']))
@php $total = isset($section['inventory']) ? count($inventory) : ($records === null ? 0 : count($records) + count($section['fixed'] ?? [])); @endphp
<span class="domains-row__v">@if ($records === null && $familyState === 'unknown')@elseif ($records === null && ($section['family']['state'] ?? null) === 'unknown'){{ $value::state($st::Checking, $customer) }}@elseif ($records === null)@if ($initial){{ $value::state($st::Checking, $customer) }}@else <x-domains::customer.unread :cause="$waits" :calm="$waits === null" />@endif@else{{ $total }} {{ $total === 1 ? 'record' : 'records' }}@if (!$familyLabel && $asOf($section['asOf'] ?? null))<span class="domains-sub">As of @include('domains::partials.moment', ['at' => $section['asOf'], 'dateOnly' => true])</span>@endif@endif @if ($records !== null && !$section['actions'] && !$inventory)<span class="domains-sub">You can’t change DNS records here yet.@include('domains::partials.contact-support', ['before' => ' ', 'after' => ' for a change.'])</span>@endif</span>{{-- Read but not changeable here: why, once, with the next step. --}}
@elseif (in_array($cap, ['glue', 'ds']))
<span class="domains-row__v">@if ($records === null && $familyState === 'unknown')@elseif ($records === null && ($section['family']['state'] ?? null) === 'unknown'){{ $value::state($st::Checking, $customer) }}@elseif ($records === null)@if ($initial){{ $value::state($st::Checking, $customer) }}@else <x-domains::customer.unread :cause="$waits" :calm="$waits === null" />@endif@elseif ($cap === 'glue' && $records)@include('domains::management.nameserver-list', ['servers' => array_column($records, 'host')])@if (!$familyLabel && $asOf($section['asOf'] ?? null))<span class="domains-sub">As of @include('domains::partials.moment', ['at' => $section['asOf'], 'dateOnly' => true])</span>@endif @elseif ($cap === 'glue')@if ($familyState !== 'complete')<span class="domains-muted">No glue records known here</span>@else 0 records @endif @elseif (!$records){{ $value::plain($plain::Off) }}@else{{ $value::plain($plain::On, 'Key tag '.$records[0]['key_tag']) }}@endif@foreach ($section['warnings'] ?? [] as $warning)<span class="domains-sub domains-tone-warn">{{ $warning }}</span>@endforeach</span>
@elseif ($cap === 'lock')
<span class="domains-row__v">@if ($state === null)@if ($initial){{ $value::state($st::Checking, $customer) }}@else <x-domains::customer.unread :cause="$waits" :calm="$waits === null" />@endif@else{{ $value::plain($state ? $plain::On : $plain::Off) }}@endif@if (isset($section['transferFrom'])) <span class="domains-sub">{{ $section['transferFrom'] }}</span>@endif</span>
@elseif ($cap === 'privacy')
<span class="domains-row__v">@if ($state === null)@if ($initial){{ $value::state($st::Checking, $customer) }}@else <x-domains::customer.unread :cause="$waits" :calm="$waits === null" />@endif@else{{ $value::plain($state ? $plain::On : $plain::Off) }}@endif</span>
@elseif ($cap === 'contacts')
<span class="domains-row__v">@if ($domain->owner){{ $domain->owner['name'] }} <span class="domains-sub">{{ $domain->owner['email'] }}</span>@elseif ($initial){{ $value::state($st::Checking, $customer) }}@else {{ $value::state($st::NotSet, $customer, 'Add them with Edit.') }}@endif</span>
@elseif ($cap === 'auth_code_email')
<span class="domains-row__v"><span class="domains-card__v" @if ($section['progress']['accepted'] ?? false) role="status" @endif>{{ ($section['progress']['accepted'] ?? false) ? $section['progress']['text'] : $section['route'] }}</span> @if (isset($section['progress']['again']) && !isset($section['transferHeld'])) <span class="domains-sub">Another email can be requested at @include('domains::partials.moment', ['at' => $section['progress']['again']]).</span>@endif @if (isset($section['transferFrom'])) <span class="domains-sub">{{ $section['transferFrom'] }}</span>@endif</span>
@endif
@if (!$paused)
@if ($cap === 'nameservers')
@if ($checking && $section['actions'])
<span class="domains-row__a"><button class="domains-a domains-linkbtn" type="button" aria-disabled="true" disabled>Edit</button></span>
@elseif ($section['actions'])
<span class="domains-row__a"><a class="domains-a" data-dialog-open href="{{ $editUrl }}" aria-label="Edit nameservers">Edit</a></span>
@php
    $currentServers = collect($section['current'] ?? [])->sort(SORT_NATURAL | SORT_FLAG_CASE)->values()->all();
    $nsValue = $confirmStep === 'nameservers' ? $retry['values']['nameservers'] : implode("\n", $currentServers);
@endphp
@component('domains::management.owner-edit', ['id' => $cap, 'title' => 'Edit nameservers', 'open' => $editOpen, 'cancel' => $show, 'buttons' => true, 'headerClose' => true])
<form method="POST" action="{{ $section['url'] }}" class="domains-owner-form" data-confirm data-nameservers-max="{{ $section['max'] }}" @if ($section['letterEnding'] ?? false) data-nameservers-letter-ending="1" @endif @if ($section['defaults'] ?? false) data-default-servers="{{ implode("\n", $section['defaultServers'] ?? []) }}" @endif>
@include('domains::partials.form-key', ['action' => 'nameservers'])
@if (!($section['defaults'] ?? false))<p class="domains-hint">{{ $section['defaultError'] ?? \Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementNameservers::MISSING }}</p>@endif
@include('domains::partials.nameservers', ['id' => 'domains-ns', 'max' => $section['max'], 'required' => true, 'useOld' => $failed === $section['url'], 'value' => $nsValue, 'placeholder' => "ns1.example.com\nns2.example.com", 'fieldLabel' => 'Nameservers', 'autofocus' => true, 'hint' => 'One per line, 2 to '.$section['max'].', like ns1.example.com.'])
@if ($section['defaults'] ?? false)
<button type="submit" name="fill_site_default" value="1" formnovalidate class="domains-btn domains-btn--secondary" data-fill-defaults>Use {{ \Paymenter\Extensions\Servers\Domains\Dns\CompanyLabels::nameservers() }}</button>
@endif
@include('domains::management.edit-buttons', ['open' => $editOpen, 'cancel' => $show, 'label' => 'Save'])
@include('domains::management.owner-confirm', ['id' => 'nameservers', 'open' => $confirmStep === 'nameservers', 'cancel' => $show.'?edit=nameservers#edit-nameservers', 'title' => 'Change nameservers?', 'tone' => 'primary', 'button' => 'Change nameservers',
    'facts' => [['label' => 'Current', 'value' => $currentServers], ['label' => 'New', 'slot' => 'nameservers', 'value' => preg_split('/\R/', trim($nsValue), -1, PREG_SPLIT_NO_EMPTY)]],
    'risk' => \Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementForms::NAMESERVERS_RISK])
</form>
@endcomponent
@endif
@elseif ($dsRefusal)
<span class="domains-row__a domains-help" data-help><button class="domains-btn domains-btn--secondary" type="button" aria-disabled="true" aria-describedby="ds-refusal" aria-expanded="false" aria-controls="ds-refusal">Add DS record</button>
<span class="domains-help-pop" id="ds-refusal">{{ $section['reason'] }}</span></span>
@elseif (in_array($cap, ['dns', 'srv']))
@if ($records !== null && $section['actions'])
<span class="domains-row__a"><a class="domains-a" data-dialog-open href="{{ $editUrl }}" aria-label="Edit {{ $label }}">Edit</a></span>
@component('domains::management.owner-edit', ['id' => $cap, 'title' => $label, 'open' => $editOpen, 'cancel' => $show, 'buttons' => true])@include('domains::management.owner-dns')@endcomponent
@endif
@elseif (in_array($cap, ['glue', 'ds']))
@if ($checking && ($section['actions'] ?? []))
<span class="domains-row__a"><button class="domains-a domains-linkbtn" type="button" aria-disabled="true" disabled>{{ $cap === 'glue' ? 'Manage' : 'Add DS record' }}</button></span>
@elseif ($section['actions'] ?? [])
<span class="domains-row__a"><a class="domains-a" data-dialog-open href="{{ $editUrl }}">{{ $cap === 'glue' ? 'Manage' : ($records && isset($section['actions']['ds_delete']) ? 'Remove' : 'Add DS record') }}</a></span>
@php($addsDs = $cap === 'ds' && isset($section['actions']['ds_add']))
@component('domains::management.owner-edit', ['id' => $cap, 'title' => $label, 'open' => $editOpen, 'cancel' => $show, 'buttons' => $addsDs, 'headerClose' => $addsDs])@include('domains::management.owner-'.$cap)@endcomponent
@endif
@elseif ($cap === 'lock')
@if (isset($section['transferHeld']))
<span class="domains-row__a"><button class="domains-a domains-linkbtn" type="button" aria-describedby="transfer-hold" aria-disabled="true" disabled>{{ $state === null ? 'Change' : 'Turn off' }}</button></span>
@elseif ($checking && $section['actions'])
<span class="domains-row__a"><button class="domains-a domains-linkbtn" type="button" aria-disabled="true" disabled>Change</button></span>
@elseif ($section['actions'])
@php($lockRisk = \Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementForms::lockRisk($domain->name, $section['transferOutDate'] ?? null))
@if ($state === null)
<span class="domains-row__a"><a class="domains-a" data-dialog-open href="{{ $editUrl }}">Change</a></span>
@php($lockOff = $confirmStep === 'lock' || ($failed === $section['url'] && old('locked') === '0'))
@component('domains::management.owner-edit', ['id' => $cap, 'title' => $label, 'open' => $editOpen, 'cancel' => $show, 'buttons' => true])
<form method="POST" action="{{ $section['url'] }}" class="domains-owner-form" data-confirm data-confirm-when="lock-off">
@include('domains::partials.form-key', ['action' => 'lock'])
<label for="domains-lock" class="domains-label">Transfer lock</label><select id="domains-lock" name="locked" class="domains-input"><option value="1">On</option><option value="0" @selected($lockOff)>Off</option></select>
@include('domains::management.edit-buttons', ['open' => $editOpen, 'cancel' => $show, 'label' => 'Save'])
@include('domains::management.owner-confirm', ['id' => 'lock', 'open' => $confirmStep === 'lock', 'cancel' => $show, 'title' => 'Turn off transfer lock?', 'button' => 'Turn off',
    'risk' => $lockRisk])
</form>
@endcomponent
@else
<span class="domains-row__a"><button type="submit" form="form-lock" class="domains-a domains-linkbtn">{{ $state ? 'Turn off' : 'Turn on' }}</button></span>
<form id="form-lock" method="POST" action="{{ $section['url'] }}" class="domains-owner-form" @if ($state) data-confirm @endif>
@include('domains::partials.form-key', ['action' => 'lock'])
<input type="hidden" name="locked" value="{{ $state ? '0' : '1' }}">
@if ($state)@include('domains::management.owner-confirm', ['id' => 'lock', 'open' => $confirmStep === 'lock', 'cancel' => $show, 'title' => 'Turn off transfer lock?', 'button' => 'Turn off',
    'risk' => $lockRisk])@endif
</form>
@endif
@endif
@elseif ($cap === 'privacy')
@if ($checking && $privacyActions)
<span class="domains-row__a"><button class="domains-a domains-linkbtn" type="button" aria-disabled="true" disabled>{{ $section['free'] ? 'Turn on' : 'Add' }}</button></span>
@elseif ($privacyActions)
<span class="domains-row__a">@foreach ($privacyActions as $action => $url)<form method="POST" action="{{ $url }}" class="domains-owner-form domains-inline">@include('domains::partials.form-key')<button class="domains-a domains-linkbtn" type="submit">{{ $labels[$action] }}</button></form>@endforeach</span>
@endif
@elseif ($cap === 'contacts')
@if ($checking && $section['actions'])
<span class="domains-row__a"><button class="domains-a domains-linkbtn" type="button" aria-disabled="true" disabled>Edit</button></span>
@elseif ($section['actions'])
<span class="domains-row__a"><a class="domains-a" data-dialog-open href="{{ $editUrl }}" aria-label="Edit contacts">Edit</a></span>
@component('domains::management.owner-edit', ['id' => $cap, 'title' => $label, 'open' => $editOpen, 'cancel' => $show, 'buttons' => true])
@php($action = 'contacts')
@php($contactFailed = $failed === $section['actions'][$action])
<form method="POST" action="{{ $section['actions'][$action] }}" class="domains-owner-form">
@include('domains::partials.form-key')
<input type="hidden" name="opened_contacts_digest" value="{{ $section['digest'] ?? '' }}">
<p class="domains-hint">Used for every contact on this domain.</p>
@include('domains::partials.contact', ['prefix' => 'contact', 'values' => $section['saved'], 'useOld' => $contactFailed, 'errors' => $contactFailed ? $errors : new \Illuminate\Support\ViewErrorBag, 'idPrefix' => $action, 'section' => 'owner-'.$action, 'stateRequired' => $section['staged'], 'limits' => $section['limits'] ?? null])
<p class="domains-hint">{{ \Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementForms::CONTACTS_RISK }}</p>
@include('domains::management.edit-buttons', ['open' => $editOpen, 'cancel' => $show, 'label' => 'Save'])
</form>
@endcomponent
@endif
@elseif ($cap === 'auth_code_email')
@if (isset($section['transferHeld']))
<span class="domains-row__a"><button class="domains-a domains-linkbtn" type="button" aria-describedby="transfer-hold" aria-disabled="true" disabled>Email code</button></span>
@elseif ($section['actions'])
<span class="domains-row__a"><button type="submit" form="form-auth_code_email" class="domains-a domains-linkbtn">Email code</button></span>
<form id="form-auth_code_email" method="POST" action="{{ $section['url'] }}" class="domains-owner-form" data-confirm>
@include('domains::partials.form-key', ['action' => 'auth_code_email'])
@include('domains::management.owner-confirm', ['id' => 'auth_code_email', 'open' => $confirmStep === 'auth_code_email', 'cancel' => $show, 'title' => 'Email the auth code?', 'button' => 'Email auth code', 'tone' => 'primary',
    'risk' => $section['route']])
</form>
@endif
@endif
@endif
@endif
@if ($cap==='ds' && ($departurePaused || ($section['off']??false)))<span class="domains-row__v">@if ($section['records'] ?? [])<span class="domains-sub">Observed DS records</span>@foreach ($section['records'] as $ds)<span class="domains-sub domains-mono">Key tag {{ $ds['key_tag'] }}, algorithm {{ $ds['algorithm'] }}, digest type {{ $ds['digest_type'] }}: {{ $ds['digest'] }}</span>@endforeach @endif</span>@endif
@if ($cap==='dns' && $domain->dnsNotice && empty($section['unavailable']))<span class="domains-row__v domains-row__full domains-sub">{{ $domain->dnsNotice }}</span>@endif
@if ($inventory)<div class="domains-row__v domains-row__full">@include('domains::management.dns-inventory')</div>@endif
@if (!$departurePaused && ($section['waiting'] ?? null))<span class="domains-row__v domains-row__full domains-sub" role="status" data-management-waiting="{{ $cap }}">{{ $section['waiting'] }}</span>@endif
</x-domains::customer.settings-row>
@endforeach
