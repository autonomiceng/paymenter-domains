{{-- MIT, Copyright (c) 2026 Autonomic Engineering. Settings rows for $caps (customer.settings-row): label with help, current value as a State or On/Off, one action. Editors open in a dialog; risky toggles confirm in one. --}}
@php $show = $domain->actions['show']; $sheet ??= \Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::sheet($domain, $support ?? null); $initial = \Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::initialRead($domain); @endphp
@php $fills = \Paymenter\Extensions\Servers\Domains\Presentation\Missing::fills(...); $value = \Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Value::class; $st = \Paymenter\Extensions\Servers\Domains\Presentation\State::class; $plain = \Paymenter\Extensions\Servers\Domains\Presentation\Plain::class; $customer = \Paymenter\Extensions\Servers\Domains\Presentation\Reader::Customer; @endphp
@foreach ($caps as $cap)
@if ($cap === 'hosting')
<x-domains::customer.hosting><x-dynamic-component component="domain-actions" :domain="$domain->name" /></x-domains::customer.hosting>
@continue
@endif
@php
    $section = $domain->management[$cap] ?? null;
    $departurePaused = $domain->departureSuspected && in_array($cap, \Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::DEPARTURE_PAUSED, true);
    $pausedState = $cap === 'ds' ? (($section['records'] ?? null) === null ? null : (bool) $section['records']) : ($section['state'] ?? null);
    $retry = $section['retry'] ?? null;
    $confirmStep = $retry && ($retry['confirm'] ?? false) ? $retry['action'] : null;
    $failed = session('domains_failed_form');
    $editUrl = $show.'?edit='.$cap.'#edit-'.$cap;
    $editOpen = $section !== null && (request()->query('edit') === $cap || $cap === 'forwarding' && request('edit') === 'stop-forwarding' || $retry !== null
        || ($failed !== null && in_array($failed, array_filter([$section['url'] ?? null, ...array_values($section['actions'] ?? [])]), true)));
    $records = $section['records'] ?? null;
    // SRV records are part of the domain's DNS records, wherever the registrar saves them.
    $partial = $section['partial'] ?? false;
    $inventory = $cap === 'dns' ? \Paymenter\Extensions\Servers\Domains\Presentation\RecordFamilies::dnsInventory($section ?? [], $domain->management['srv']['records'] ?? []) : [];
    // The places that keep the records (RecordFamilies::places), none while the nameservers are unread. A page without a registrar read knows only the registrar's.
    $places = $cap !== 'dns' ? [] : ($section['family']['places'] ?? [['key' => 'registrar', 'name' => $domain->registrar, 'in_use' => !($section['saved'] ?? false)]]);
    $label = $section['label'] ?? 'Nameservers';
    // The names we know from reads (RecordFamilies::read). While changes are paused they are all this row has.
    $lastRead = $section['family']['hosts'] ?? [];
    $servers = $cap === 'nameservers' ? (($section['current'] ?? []) ?: $lastRead) : [];
    // The owner saved here, never the registrar's (RecordFamilies::ON_FILE).
    $registrant = $domain->owner;
    $onFile = !$registrant && ($section['family']['on_file'] ?? false) ? \Paymenter\Extensions\Servers\Domains\Presentation\RecordFamilies::ON_FILE : null;
    // Glue with its addresses: the saved list, else what the last registrar read confirmed.
    $glue = $cap === 'glue' ? array_column($records ?? [], 'ip', 'host') ?: (($section['family']['known_glue'] ?? []) ?: array_fill_keys($lastRead, null)) : [];
    $state = $section['state'] ?? null;
    // Reads that need our team promise no time: the value reads Couldn't read, alone.
    $waits = \Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::checkHeld($domain) ? null : $fills('within a day');
    $familyLabel = isset($section['family']) && empty($section['family']['limited']) && !($section['family_only'] ?? false) && !($cap === 'nameservers' && !($section['current'] ?? []) && ($section['family']['state'] ?? null) === 'unknown');
    // The family status beside the label says Missing, Checking or Partial. A full read shows no status, so the value says what was found.
    $familyState = $familyLabel ? ($section['family']['state'] ?? null) : null;
    // While the demo registrar is paused, synced values are unknown: nothing to do until it resumes.
    $paused = $domain->syncPaused && in_array($cap, \Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::SYNC_PAUSED, true);
    // The one thing this row opens now (DomainSheet). While its first read runs the button shows, turned off.
    $action = $sheet->action($cap);
    $checking = !empty($section['actions']) && \Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::checking($domain, $cap);
    $privacySupport = $cap === 'privacy' ? \Paymenter\Extensions\Servers\Domains\Presentation\Missing::supportUrl() : null;
    $privacyUnknown = $cap === 'privacy' && ($section['progress']['unknown'] ?? false);
    $privacyRefused = $cap === 'privacy' && ($section['progress']['refused'] ?? false);
    if ($cap === 'privacy' && $section !== null) {
        $toggle = $state ? 'privacy_disable' : 'privacy_enable';
    }
    $display = !$paused && !$departurePaused && !empty($section['family']['read_failed']) ? $section['family'] : null;
    if (!$paused && !$departurePaused && ($recordFamilies['read_failed'] ?? false) && in_array($cap,['lock','privacy'],true)) {
        $display = ['kind'=>$cap,'state'=>'unknown','read_failed'=>true,'confirmed'=>$recordFamilies['switches'][$cap==='lock'?'locked':$cap]??null];
    }
    // A refused add names the record it met, so it goes under that record's address while the list shows.
    $met = !$display && !$paused && isset($glue[$section['progress']['host'] ?? '']) ? [$section['progress']['host'] => $section['progress']['text']] : [];
@endphp
@continue($section === null && !($cap === 'nameservers' && $domain->syncPaused))
<x-domains::customer.settings-row :id="$cap" :label="$label" :help="array_key_exists($cap, \Paymenter\Extensions\Servers\Domains\Presentation\OwnerHelp::SECTIONS)" :pending="!($section['progress']['unknown'] ?? false) && ($section['progress']['pending'] ?? false)" :opens="$action">
<x-slot:status>@if (!$display && $familyLabel && !$departurePaused && !(($places || ($section['family']['moving'] ?? false)) && $familyState === 'unsupported'))@include('domains::management.record-family-status',['family'=>$section['family']])@endif
@if ($cap !== 'forwarding' && !($section['progress']['emailStopped'] ?? false) && !$privacyUnknown && !$privacyRefused && !$departurePaused && !$met && ($section['progress'] ?? null) && !$section['progress']['pending'] && !($section['progress']['accepted'] ?? false))<span @class(['domains-sub', 'domains-tone-text-err' => ($section['progress']['tone'] ?? null) === 'err']) role="status">{{ $section['progress']['text'] }}@if ($section['progress']['support'] ?? false)@include('domains::partials.contact-support', ['before' => ' '])@endif</span>@endif</x-slot:status>
@if ($cap === 'forwarding')
@php
    $p = $section['progress'] ?? [];
    $unknown = $p['unknown'] ?? false;
    $waiting = !$unknown && ($p['pending'] ?? false);
    $ticket = ($unknown || ($p['refused'] ?? false)) ? \Paymenter\Extensions\Servers\Domains\Presentation\Missing::supportUrl() : null;
@endphp
<span class="domains-row__v" @if ($unknown) role="status" data-management-pending="forwarding" data-operation="{{ $p['id'] }}" data-unknown @endif>
@if ($unknown && $state !== true)<span class="domains-panel-st" data-domains-tone="warn">Status unknown</span><span class="domains-sub">{{ $p['pending'] ? 'Domain changes are paused while we check forwarding.' : 'Change unconfirmed. Check your settings before retrying.' }}</span>
@elseif ($section['unread'] ?? false)@include('domains::management.record-family-status', ['family' => ['kind' => $cap, 'state' => 'unknown'] + ($recordFamilies ?? [])])
@elseif ($state === null)<a class="domains-a" href="{{ $domain->management['dns']['url'] }}">{{ $section['value'] }}</a>
@else{{ $waiting ? 'Last confirmed · ' : '' }}{{ $section['value'] }}@endif
@if ($p['refused'] ?? false)<span class="domains-sub"><span class="domains-tone-text-err">The registrar refused the change.</span>@if ($ticket) <a class="domains-a domains-nowrap" href="{{ $ticket }}">Open a ticket</a>@endif</span>
@elseif ($state === false && $section['unavailable'])<span class="domains-sub">Setup unavailable with these DNS records.@if ($section['redirecting']) Visitors may still be redirected for up to 48 hours.@endif</span>
@elseif (!$unknown && !$waiting && $p)<span class="domains-sub">{{ $p['text'] }}</span>@endif
</span>
@if ($waiting)<span class="domains-row__a domains-checking" role="status" data-management-pending="forwarding" data-operation="{{ $p['id'] }}">{{ $p['text'] }}</span>
@elseif ($unknown && $ticket)<span class="domains-row__a"><a class="domains-a" href="{{ $ticket }}">Open a ticket</a></span>
@elseif ($action && !$unknown)
<span class="domains-row__a"><a class="domains-a" data-dialog-open href="{{ $editUrl }}" aria-label="{{ $state ? 'Edit' : 'Set up' }} forwarding">{{ $state ? 'Edit' : 'Set up' }}</a></span>
@component('domains::management.owner-edit', ['id' => $cap, 'title' => 'Forwarding', 'open' => $editOpen, 'cancel' => $show, 'buttons' => true, 'headerClose' => true])
@php $target = is_string($state) ? $state : ''; $wrong = $failed === $section['url'] ? $errors->first('target') : ''; @endphp
<form method="POST" action="{{ $section['url'] }}" class="domains-stack">
@include('domains::partials.form-key', ['action' => $cap])
<input type="hidden" name="digest" value="{{ $section['digest'] }}">
<dl class="domains-confirm__facts"><div><dt>From</dt><dd>@foreach ([$domain->name, 'www.'.$domain->name] as $source)<span class="domains-record-value">{{ $source }}</span>@endforeach</dd></div></dl>
<div><label class="domains-label" for="destination">Forward to</label><input type="url" name="target" id="destination" class="domains-input" required pattern="https?://.+" maxlength="2048" value="{{ $failed === $section['url'] ? old('target', $target) : $target }}" placeholder="https://example.org" @if ($wrong) aria-invalid="true" aria-describedby="destination-error" @endif>@if ($wrong)<p id="destination-error" class="domains-error">{{ $wrong }}</p>@endif</div>
@include('domains::management.edit-buttons', ['open' => $editOpen, 'cancel' => $show, 'label' => 'Save', 'remove' => $state ? ['form'=>'stop-forwarding','label'=>'Stop forwarding','tone'=>'outline-danger'] : null])
</form>
@if ($state)
<form id="stop-forwarding" method="POST" action="{{ $section['url'] }}" data-confirm>
@include('domains::partials.form-key', ['action' => $cap])
<input type="hidden" name="digest" value="{{ $section['digest'] }}"><input type="hidden" name="stop" value="1">
@include('domains::management.owner-confirm', ['id' => $cap, 'open' => $confirmStep === $cap || request('edit') === 'stop-forwarding', 'cancel' => $editUrl, 'title' => is_string($state) ? 'Stop forwarding to '.$state.'?' : 'Stop forwarding', 'button' => 'Stop forwarding', 'risk' => ''])
</form>
@endif
@endcomponent
@endif
@elseif ($cap === 'dns' && isset($records) && !empty($section['blocked']))
<span class="domains-row__v">{{ count($records) + count($section['fixed']) }} saved</span>
<span class="domains-row__a"><a class="domains-a" href="{{ $section['url'] }}">View</a></span>
@elseif (isset($section['excluded']))
<span class="domains-row__v">Not available for .{{ $section['excluded'] }}</span>
@elseif ($privacyUnknown)
<span class="domains-row__v" role="status" data-management-pending="privacy" data-operation="{{ $section['progress']['id'] }}" data-unknown><span class="domains-panel-st" data-domains-tone="warn">Privacy status unknown</span></span>
@if ($privacySupport)<span class="domains-row__a"><a class="domains-a domains-a--alone" href="{{ $privacySupport }}">Open a ticket</a></span>@endif
@elseif ($cap === 'privacy' && ($section['progress']['pending'] ?? false))
<span class="domains-row__v"><span class="domains-panel-st" data-domains-tone="prog" role="status" data-management-pending="privacy" data-operation="{{ $section['progress']['id'] }}">{{ $section['progress']['text'] }}</span></span>
@elseif ($section['unavailable'] ?? false)
<span class="domains-row__v">
<span id="departure-dns-stopped">DNS hosting ended at transfer<span class="domains-sub">{{ $domain->dnsNotice }}</span></span>
</span>
<span class="domains-row__a"><button class="domains-btn domains-btn--secondary domains-btn--sm" type="button" aria-label="Edit {{ $label }}" aria-disabled="true" aria-describedby="departure-dns-stopped">Edit</button></span>
@elseif ($departurePaused)
<span class="domains-row__v">@if ($cap === 'nameservers' && !$servers){{ $value::state($st::CouldntRead, $customer) }}@elseif ($cap === 'nameservers')@include('domains::management.nameserver-list', ['servers' => $servers])@elseif ($cap === 'contacts'){{ $registrant['name'] ?? $onFile ?? 'Not read yet' }}@if ($registrant)<span class="domains-sub">{{ $section['differentEmail'] ?? $registrant['email'] }}</span>@endif @elseif ($cap === 'glue')@include('domains::management.nameserver-list', ['servers' => array_keys($glue), 'addresses' => $glue])@elseif ($cap === 'auth_code_email')@include('domains::management.auth-code-route')@else{{ $pausedState === null ? $value::state($st::NotReadYet, $customer) : $value::plain($pausedState ? $plain::On : $plain::Off) }}@endif</span>
<span class="domains-row__a"><button class="domains-btn domains-btn--secondary domains-btn--sm" type="button" aria-disabled="true" aria-describedby="departure-pause">{{ match($cap) { 'lock' => $state === true ? 'Turn off' : 'Turn on', 'auth_code_email' => 'Email code', 'ds' => 'Add DS record', default => 'Edit' } }}</button></span>
@elseif ($cap === 'dns' && ($section['family']['moving'] ?? false))
{{-- A nameserver change on its way: nobody knows yet who answers, and the row opens nothing (DomainPage::sheet). --}}
<span class="domains-row__v">{{ $value::state($st::Checking, $customer) }}</span>
@elseif ($places && !$paused && !($section['progress']['pending'] ?? false))
@include('domains::management.dns-places')
@elseif ($cap === 'dns' && !$places && !$paused)
{{-- Nobody knows which nameservers answer, so no place is offered as the live one. The first read says Checking once, beside the label or here. --}}
@if (!$initial)<span class="domains-row__v"><span class="domains-panel-st" data-domains-tone="warn">Couldn’t read nameservers</span></span>
@unless ($ticketShown ?? false)<span class="domains-row__a">@include('domains::partials.contact-support', ['supportLabel' => \Paymenter\Extensions\Servers\Domains\Presentation\Missing::ticket('#')['label']])</span>@endunless
@elseif ($familyState !== 'unknown')<span class="domains-row__v">{{ $value::state($st::Checking, $customer) }}</span>@endif
@elseif (!$display && !$glue && !$servers && !($cap === 'contacts' && ($registrant || $onFile || $domain->missingContacts)) && ($section['family_only'] ?? false) && !($section['progress']['pending'] ?? false))
<span class="domains-row__v">@include('domains::management.record-family-status',['family'=>$section['family'],'asValue'=>true])</span>
@elseif ($section['progress']['pending'] ?? false)
<span class="domains-row__v">
@if ($cap==='ds' && isset($section['progress']['state']))<strong data-ds-state>{{ $section['progress']['state'] }}</strong>@endif
@if ($display)@include('domains::management.record-family-status',['family'=>$display])
@elseif (!$paused && $servers)
@include('domains::management.nameserver-list', ['servers' => $servers])
@elseif ($glue)
@include('domains::management.nameserver-list', ['servers' => array_keys($glue), 'addresses' => $glue])
@elseif ($cap === 'auth_code_email')
@include('domains::management.auth-code-route')
@endif
<span @class(['domains-checking' => ($section['progress']['tone'] ?? null) !== 'warning', 'domains-tone-text-warn' => ($section['progress']['tone'] ?? null) === 'warning', 'domains-sub' => $cap === 'auth_code_email' || ($section['progress']['tone'] ?? null) === 'warning' && !$paused && $servers]) role="status" data-management-pending="{{ $cap }}" data-operation="{{ $section['progress']['id'] }}">{{ $section['progress']['text'] }}</span>
</span>
@else
@if ($privacyRefused)
<span class="domains-row__v">{{ $value::plain($state ? $plain::On : $plain::Off) }}<span class="domains-sub" role="status"><span class="domains-tone-text-err">The registrar refused the change.</span>@if ($privacySupport) <a class="domains-a domains-nowrap" href="{{ $privacySupport }}">Open a ticket</a>.@endif</span></span>
@elseif ($display)
<span class="domains-row__v">@include('domains::management.record-family-status',['family'=>$display])</span>
@elseif ($paused)
<span class="domains-row__v">{{ $value::state($st::NotReadYet, $customer) }}</span>
@elseif ($cap === 'nameservers')
<span class="domains-row__v">@if ($servers)@include('domains::management.nameserver-list', ['servers' => $servers])@elseif ($initial){{ $value::state($st::Checking, $customer) }}@else<x-domains::customer.unread :cause="$waits" />@endif</span>
@elseif ($cap === 'glue')
<span class="domains-row__v">@if ($glue)@include('domains::management.nameserver-list', ['servers' => array_keys($glue), 'addresses' => $glue, 'notes' => $met])@elseif ($records === []){{ $value::plain($plain::None) }}@endif@foreach ($section['warnings'] ?? [] as $warning)<span class="domains-sub domains-tone-warn">{{ $warning }}</span>@endforeach</span>
@elseif ($cap === 'ds')
<span class="domains-row__v">@if ($records === null && $familyState === 'unknown')@elseif ($records === null && ($section['family']['state'] ?? null) === 'unknown'){{ $value::state($st::Checking, $customer) }}@elseif ($records === null)@if ($initial){{ $value::state($st::Checking, $customer) }}@else <x-domains::customer.unread :cause="$waits" />@endif@elseif (!$records){{ $value::plain($plain::Off) }}@else{{ $value::plain($plain::On, 'Key tag '.$records[0]['key_tag']) }}@endif@foreach ($section['warnings'] ?? [] as $warning)<span class="domains-sub domains-tone-warn">{{ $warning }}</span>@endforeach</span>
@elseif ($cap === 'lock' || $cap === 'privacy')
<span class="domains-row__v">@if ($state === null)@if ($initial){{ $value::state($st::Checking, $customer) }}@else <x-domains::customer.unread :cause="$waits" />@endif@else{{ $value::plain($state ? $plain::On : $plain::Off) }}@endif@if ($state === false && isset($section['transferOutDate'])) <span class="domains-sub">You can transfer out from {{ $section['transferOutDate'] }}.</span>@endif</span>
@elseif ($cap === 'contacts')
<span class="domains-row__v">@if ($domain->missingContacts){{ $value::state($st::ActionRequired, $customer, \Paymenter\Extensions\Servers\Domains\Presentation\MissingContacts::text($domain->missingContacts)) }}@elseif ($registrant){{ $registrant['name'] }} <span class="domains-sub">{{ $section['differentEmail'] ?? $registrant['email'] }}</span>@elseif ($onFile){{ $onFile }}@elseif ($familyState === 'unknown')@elseif ($initial){{ $value::state($st::Checking, $customer) }}@else {{ $value::state($st::NotSet, $customer) }}@endif</span>
@elseif ($cap === 'auth_code_email')
@php $progress = $section['progress'] ?? []; @endphp
<span class="domains-row__v">
<span class="domains-card__v">@include('domains::management.auth-code-route')</span>
@if ($progress['emailStopped'] ?? false)
<span class="domains-sub" role="status">{{ $progress['text'] }}@isset($progress['again']) Try again after @include('domains::partials.moment', ['at' => $progress['again']])@if ($sheet->action('contacts') === 'contacts'), or <a class="domains-a" data-dialog-open href="{{ $show }}?edit=contacts#edit-contacts">edit contacts</a>@endif.@endisset</span>
@elseif ($progress['accepted'] ?? false)
<span class="domains-sub" role="status">{{ $progress['text'] }}</span>
@isset($progress['again'])<span class="domains-sub">You can ask again after @include('domains::partials.moment', ['at' => $progress['again']]).</span>@endisset
@endif
</span>
@endif
@if (!$paused)
@if ($checking && $wait = ['nameservers' => 'Edit', 'contacts' => 'Edit', 'ds' => 'Add DS record', 'lock' => 'Change', 'privacy' => 'Change'][$cap] ?? null)
<span class="domains-row__a"><button class="domains-a domains-linkbtn" type="button" aria-disabled="true" disabled>{{ $wait }}</button></span>
@elseif ($action === 'nameservers')
<span class="domains-row__a"><a class="domains-a" data-dialog-open href="{{ $editUrl }}" aria-label="Edit nameservers">Edit</a></span>
@php
    $currentServers = collect($section['current'] ?? [])->sort(SORT_NATURAL | SORT_FLAG_CASE)->values()->all();
    $nsValue = $confirmStep === 'nameservers' ? $retry['values']['nameservers'] : implode("\n", $currentServers);
    // The ready sets beside Custom: the site's, and this registrar's own when it has any. The set whose hosts the form holds is chosen, else the one in use.
    $sets = array_filter(['site' => $section['defaultServers'] ?? [], 'registrar' => $section['own'] ?? []]); $inUse = $section['inUse'] ?? null; $dns = $domain->management['dns'] ?? []; $idle = $dns['idle'] ?? null;
    $typed = $failed === $section['url'] && is_string(old('nameservers')) ? old('nameservers') : $nsValue;
    $asked = $failed === $section['url'] ? null : request()->query('set'); // the set a link asked for (dns-places)
    $chosen = in_array($asked, array_keys($sets), true) ? $asked : (array_search(preg_split('/\R/', trim($typed), -1, PREG_SPLIT_NO_EMPTY), $sets) ?: ($typed === implode("\n", $currentServers) && isset($sets[$inUse]) ? $inUse : 'custom'));
@endphp
@component('domains::management.owner-edit', ['id' => $cap, 'title' => 'Edit nameservers', 'open' => $editOpen, 'cancel' => $show, 'buttons' => true, 'headerClose' => true])
<form method="POST" action="{{ $section['url'] }}" class="domains-owner-form" data-confirm data-nameservers-max="{{ $section['max'] }}" @if ($section['letterEnding'] ?? false) data-nameservers-letter-ending="1" @endif data-sets="{{ json_encode($sets) }}" data-in-use="{{ $failed === $section['url'] ? '' : $inUse }}">
@include('domains::partials.form-key', ['action' => 'nameservers'])
@if (!($section['defaults'] ?? false))<p class="domains-hint">{{ $section['defaultError'] ?? \Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementNameservers::MISSING }}</p>@endif
<fieldset class="domains-choices"><legend class="domains-sr">Nameservers</legend>
@foreach ([...array_keys($sets), 'custom'] as $set)
{{-- A refused ready set says why under its own name; a refused typed list, under the list. --}}
@php($refused = $set === $chosen && $set !== 'custom' && $errors->has('nameservers'))
<label class="domains-choice"><input type="radio" name="set" value="{{ $set }}" @checked($set === $chosen) @if ($refused) aria-describedby="domains-ns-error" @endif><span class="domains-choice__n">{{ ['site' => \Paymenter\Extensions\Servers\Domains\Dns\CompanyLabels::company(), 'registrar' => $section['registrar'], 'custom' => \Paymenter\Extensions\Servers\Domains\Presentation\RecordFamilies::OTHER][$set] }}</span>@if ($set === $inUse)<span class="domains-muted">In use</span>@endif</label>
{{-- What the switch costs shows once its set is chosen (styles): the records in use don't move, and the registrar's own list may be empty or old. --}}
@php($cost = $set === 'registrar' && $idle || $set === 'site' && $inUse === 'registrar')
@if ($cost || $refused || $set === 'custom')
<div class="domains-choice__more">
@if ($cost)<span data-set-cost="{{ $set }}">@if ($set === 'registrar')@isset($idle['count']){{ $idle['count'] ?: 'No' }} saved {{ $idle['count'] === 1 ? 'record' : 'records' }}. @endisset DNS records won’t transfer. {{ ($idle['count'] ?? null) === 0 ? 'Add website and email records' : 'Check your website and email records' }} at {{ $section['registrar'] }} before switching.@else Your current DNS records won’t transfer. Check your website and email records before switching.@endif</span>@endif
@includeWhen($refused, 'domains::partials.nameservers-error', ['id' => 'domains-ns', 'glue' => $show.'?edit=glue-add#edit-glue-add'])
@if ($set === 'custom')
@include('domains::partials.nameservers', ['id' => 'domains-ns', 'wrong' => $chosen === 'custom' && $errors->has('nameservers'), 'max' => $section['max'], 'required' => false, 'useOld' => $failed === $section['url'], 'value' => $nsValue, 'placeholder' => "ns1.example.com\nns2.example.com", 'autofocus' => $chosen === 'custom', 'hint' => 'One per line, 2 to '.$section['max'].', like ns1.example.com.', 'glue' => $show.'?edit=glue-add#edit-glue-add'])
@endif
</div>
@endif
@endforeach
</fieldset>
@include('domains::management.edit-buttons', ['open' => $editOpen, 'cancel' => $show, 'label' => 'Save'])
@include('domains::management.owner-confirm', ['id' => 'nameservers', 'open' => $confirmStep === 'nameservers', 'cancel' => $show.'?edit=nameservers#edit-nameservers', 'title' => 'Change nameservers?', 'tone' => 'primary', 'button' => 'Change nameservers',
    'facts' => [['label' => 'Current', 'value' => $currentServers], ['label' => 'New', 'slot' => 'nameservers', 'value' => preg_split('/\R/', trim($nsValue), -1, PREG_SPLIT_NO_EMPTY)]],
    'risk' => new \Illuminate\Support\HtmlString('<span data-set-risk="other">'.e($section['risk'] ?? \Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementForms::NAMESERVERS_RISK).'</span><span data-set-risk="registrar">'.e(\Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementForms::ownRisk($idle['count'] ?? null)).'</span>'.($section['glueByHost'] ?? false ? '<span data-glue-under="'.e($domain->name).'"'.(\Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerNameservers::under($domain->name, $nsValue) ? '' : ' hidden').'> '.e(\Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerNameservers::GLUE_FIRST).'</span>' : ''))])
</form>
@endcomponent
@elseif ($action === 'glue' || $action === 'glue_add')
@if ($action === 'glue')<span class="domains-row__a"><a class="domains-a" data-dialog-open href="{{ $editUrl }}" aria-label="Edit glue records">Edit</a></span>@else<span class="domains-row__a"><a class="domains-a" data-dialog-open href="{{ $show }}?edit=glue-add#edit-glue-add" aria-label="Add glue record">Add</a></span>@endif
@elseif ($action === 'ds')
<span class="domains-row__a"><a class="domains-a" data-dialog-open href="{{ $editUrl }}">{{ $records && isset($section['actions']['ds_delete']) ? 'Remove' : 'Add DS record' }}</a></span>
@php($addsDs = isset($section['actions']['ds_add']))
@component('domains::management.owner-edit', ['id' => $cap, 'title' => $label, 'open' => $editOpen, 'cancel' => $show, 'buttons' => $addsDs, 'headerClose' => $addsDs])@include('domains::management.owner-ds')@endcomponent
@elseif ($action === 'lock')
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
@elseif ($action === 'privacy' && is_bool($state) && isset($section['actions'][$toggle]))
<span class="domains-row__a"><button type="submit" form="form-privacy" class="domains-a domains-linkbtn">{{ $state ? 'Turn off' : 'Turn on' }}</button></span>
<form id="form-privacy" method="POST" action="{{ $section['actions'][$toggle] }}" class="domains-owner-form" @if ($state) data-confirm @endif>
@include('domains::partials.form-key', ['action' => $toggle])
@if ($state)@include('domains::management.owner-confirm', ['id' => 'privacy', 'open' => $confirmStep === $toggle, 'cancel' => $show, 'title' => 'Turn off WHOIS privacy?', 'button' => 'Turn off', 'risk' => 'Your contact details may become public.'])@endif
</form>
@elseif ($action === 'contacts')
<span class="domains-row__a"><a class="domains-a" data-dialog-open href="{{ $editUrl }}" aria-label="{{ $contactsVerb = $registrant || $onFile || $domain->missingContacts ? 'Edit' : 'Add' }} contacts">{{ $contactsVerb }}</a></span>
@component('domains::management.owner-edit', ['id' => $cap, 'title' => $label, 'open' => $editOpen, 'cancel' => $show, 'buttons' => true])
@php($contactFailed = $failed === $section['actions'][$action])
<form method="POST" action="{{ $section['actions'][$action] }}" class="domains-owner-form">
@include('domains::partials.form-key')
<input type="hidden" name="opened_contacts_digest" value="{{ $section['digest'] ?? '' }}">
<p class="domains-hint">{{ $section['risk'] ?? \Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementForms::CONTACTS_RISK }} {{ !$contactFailed && ($section['form']['account'] ?? false) ? 'Check the details from your account. ' : '' }}Saving replaces all contacts for this domain at the registrar.</p>
@include('domains::partials.contact', ['prefix' => 'contact', 'values' => $section['form']['contact'] ?? $section['saved'], 'useOld' => $contactFailed, 'errors' => $contactFailed ? $errors : new \Illuminate\Support\ViewErrorBag, 'idPrefix' => $action, 'section' => 'owner-'.$action, 'stateRequired' => $section['staged'], 'limits' => $section['limits'] ?? null])
@include('domains::management.edit-buttons', ['open' => $editOpen, 'cancel' => $show, 'label' => 'Save'])
</form>
@endcomponent
@elseif ($cap === 'auth_code_email' && !$domain->redemption)
@if ($action)
<span class="domains-row__a"><button type="submit" form="form-auth_code_email" class="domains-a domains-linkbtn" formnovalidate>Email code</button></span>
<form id="form-auth_code_email" method="POST" action="{{ $section['url'] }}" class="domains-owner-form" data-confirm>
@include('domains::partials.form-key', ['action' => 'auth_code_email'])
@isset($section['digest'])<input type="hidden" name="recipient_digest" value="{{ $section['digest'] }}">@endisset
@include('domains::management.owner-confirm', ['id' => 'auth_code_email', 'open' => $confirmStep === 'auth_code_email', 'cancel' => $show, 'title' => 'Email the auth code?', 'button' => 'Email code', 'tone' => 'primary',
    'risk' => $section['route'], 'confirmEmail' => $section['confirmEmail'] ?? null])
</form>
@elseif (($section['missingEmail'] ?? false) || isset($section['progress']['again']))
<span class="domains-row__a"><button type="button" class="domains-a domains-linkbtn" aria-disabled="true" disabled>Email code</button></span>
@endif
@endif
@endif
@endif
@if ($cap==='ds' && $departurePaused)<span class="domains-row__v">@if ($section['records'] ?? [])<span class="domains-sub">Observed DS records</span>@foreach ($section['records'] as $ds)<span class="domains-sub domains-mono">Key tag {{ $ds['key_tag'] }}, algorithm {{ $ds['algorithm'] }}, digest type {{ $ds['digest_type'] }}: {{ $ds['digest'] }}</span>@endforeach @endif</span>@endif
@if ($cap==='dns' && $domain->dnsNotice && empty($section['unavailable']))<span class="domains-row__v domains-row__full domains-sub">{{ $domain->dnsNotice }}</span>@endif
{{-- The editor lists the records, so the row lists them only without one. --}}
@if ($inventory && !($section['actions'] ?? []))<div class="domains-row__v domains-row__full">@include('domains::management.dns-inventory')</div>@endif
@if (!$departurePaused && ($section['resumes'] ?? null))<span class="domains-row__v domains-row__full domains-sub" data-management-waiting="{{ $cap }}">{{ $section['resumes'] }}</span>@endif
</x-domains::customer.settings-row>
@endforeach
