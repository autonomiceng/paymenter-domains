@component('layouts.app', ['title' => $domain->name, 'sidebar' => true])
<div class="container mt-14"><div class="domains">
@include('domains::partials.styles')
@php
    $support = ($summary ?? null)?->urls['support'] ?? \Paymenter\Extensions\Servers\Domains\Presentation\Missing::supportUrl();
    // A departed page has no notice: its head says the departure with its saved reason.
    $notice = ($departed ?? null) ? null : \Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::notice($domain, $support, $summary ?? null);
    $verificationSupport = ($notice['action']['url'] ?? null) === $support ? null : \Paymenter\Extensions\Servers\Domains\Presentation\Missing::ticket($support);
    // A failed read: each row keeps its own date, and no note about a first or queued read stands in for it.
    $readFailed = (bool) ($recordFamilies['notice'] ?? false);
    $readAt = $recordFamilies['at'] ?? null;
    $shownReads = [$readFailed ? null : $readAt];
    $unpaid = ($domain->order['state'] ?? null) === 'unpaid';
    $authCode = \Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::authCode($domain, $support);
    $sheet = \Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::sheet($domain, $support);
    $sections = array_map(array_keys(...), $sheet->rows);
    $payNotice = \Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::payNotice($domain, $sheet);
    $reason = \Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::statusReason($domain, $notice, $sheet);
    $state = \Paymenter\Extensions\Servers\Domains\Presentation\CustomerValues::labelled($sheet->status ?? $domain->status, $reason);
    if ($authCode) { $sections += ['Registration' => []]; }
@endphp
@if ($departed ?? null)
{{-- A confirmed departure (mocks 02, 02b, 02c): read-only, with the way back as the one action. --}}
<x-domains::customer.head :title="$domain->name" :demo="$domain->demo" :test="$domain->testEnvironment" :store="$storeMode ?? false" :crumbs="[['Domains', route('domains.domains.index')]]" :state="$state">
<x-slot:actions><a class="domains-btn domains-btn--secondary" href="{{ $departed['back'][1] }}">{{ $departed['back'][0] }}</a></x-slot:actions>
</x-domains::customer.head>
@if (\Paymenter\Extensions\Servers\Domains\Presentation\Missing::supportUrl())<p class="domains-hint">@include('domains::partials.contact-support', ['before' => $departed['support'], 'after' => '.'])</p>@endif
<x-domains::customer.split>
<x-domains::customer.section id="registration" title="Registration" :note="$departed['note']">
<x-domains::customer.rows>@foreach ($departed['rows'] as $row)
<x-domains::customer.row :label="$row['label']"><span class="domains-card__v">{{ $row['value'] }}</span>@if ($row['note'] ?? null) <span class="domains-sub">{{ $row['note'] }}</span>@endif
<x-slot:actions>@if ($row['link'] ?? null)<a class="domains-a" href="{{ $row['link'][1] }}">{{ $row['link'][0] }}</a>@endif</x-slot:actions></x-domains::customer.row>
@endforeach</x-domains::customer.rows>
</x-domains::customer.section>
<x-slot:rail>@include('domains::partials.activity')</x-slot:rail>
</x-domains::customer.split>
@include('domains::partials.client-script')
@else
<x-domains::customer.head :title="$domain->name" :demo="$domain->demo" :test="$domain->testEnvironment" :store="$storeMode ?? false" :crumbs="[['Domains', route('domains.domains.index')]]">
<x-slot:slots>@include('domains::management.owner-slots')</x-slot:slots>
<x-slot:actions>
@isset($domain->actions['cancel'])<button class="domains-btn domains-btn--outline-danger domains-btn--sm" type="submit" form="cancel-order" data-domains-key="cancel_order">Cancel order</button>@endisset
@if ($domain->departureSuspected && isset($sections['Registration']) && in_array('auto_renew', $sections['Registration'], true))<button class="domains-btn domains-btn--secondary domains-btn--sm" type="button" data-domains-key="renew" aria-disabled="true" aria-describedby="departure-pause">Renew now</button>
@elseif ($sheet->head === 'pay')@unless ($payNotice['action'] ?? null)<a class="domains-btn domains-btn--primary domains-btn--sm" data-domains-key="pay" href="{{ $domain->invoiceLink['url'] }}?pay=1">Pay</a>@endunless
@elseif ($sheet->head === 'keep_support')<a class="domains-btn domains-btn--secondary domains-btn--sm" data-domains-key="keep_support" href="{{ $support }}">Ask support to keep this domain</a>
@elseif ($sheet->head === 'renew')<a class="domains-btn domains-btn--secondary domains-btn--sm" data-domains-key="renew" data-dialog-open href="{{ $domain->actions['show'] }}?edit=renew#edit-renew">Renew now</a>@endif</x-slot:actions>
</x-domains::customer.head>
@if ($domain->departureSuspected)<p class="domains-hint" id="departure-pause">Renewal and changes are paused while we check whether this domain moved. @include('domains::partials.contact-support')</p>@endif
@include('domains::partials.notices', ['fieldKeys'=>['target','nameservers','contact','dns','srv','ds','glue']])
@if ($verification = \Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::verificationNotice($domain, $sheet, $verificationSupport))
<x-domains::customer.notice tone="warn" :action="$verification['action']">{{ $verification['text'] }}</x-domains::customer.notice>
@endif
@if ($notice)<x-domains::customer.notice :tone="$notice['tone']" :action="$notice['action']" :state="$notice['state'] ?? null">{{ $notice['text'] }}</x-domains::customer.notice>@endif
@if ($payNotice)<x-domains::customer.notice :tone="$payNotice['tone']" :action="$payNotice['action']">{{ $payNotice['text'] }}</x-domains::customer.notice>@endif
<x-domains::customer.split>
@if ($unpaid)
<x-domains::customer.section id="domain-order" :title="$domain->order['kind'] === 'transfer' ? 'Domain transfer' : 'Domain registration'">
<p class="domains-hint">Starts after payment in full.</p>
@isset($domain->actions['cancel'])
<form id="cancel-order" method="POST" action="{{ $domain->actions['cancel'] }}" data-confirm>
@include('domains::partials.form-key', ['action' => 'cancel-order'])
@include('domains::management.owner-confirm', ['id' => 'cancel-order', 'open' => session('domains_confirm') === 'cancel-order', 'cancel' => $domain->actions['show'], 'dismiss' => 'Keep order',
    'title' => 'Cancel the order for '.$domain->name.'?', 'button' => 'Cancel order', 'risk' => ($domain->invoiceLink['shared'] ? 'We’ll deduct this domain’s charge from the amount due on ' : 'We’ll cancel ').\Paymenter\Extensions\Servers\Domains\Presentation\CustomerValues::invoice($domain->invoiceLink['name']).'.'])
</form>
@endisset
</x-domains::customer.section>
@endif
@if ($sections)
@php
    $caps = array_merge(...array_values($sections));
    $records = array_diff($caps, ['registrar', 'auto_renew', 'hosting']);
    $unreadRows = ($recordFamilies ?? null) && collect($recordFamilies['rows'] ?? [])->contains('state', 'unknown');
    // If every record is waiting on its first read, the first section's note gives that state once.
    $allUnread = !$readFailed && ($recordFamilies ?? null) && $records && collect($records)->every(function ($cap) use ($domain) {
        $section = $domain->management[$cap] ?? [];
        return ($section['family']['state'] ?? null) === 'unknown'
            && empty($section['family']['read_failed']) && empty($section['actions']) && empty($section['current'])
            && empty($section['inventory']) && ($section['records'] ?? null) === null
            && empty($section['progress']);
    });
@endphp
@foreach ($sections as $title => $caps)
@php($caps = $allUnread ? array_intersect($caps, ['registrar', 'auto_renew', 'hosting']) : $caps)
@continue($allUnread && !$loop->first && !$caps && !$authCode)
<x-domains::customer.section :id="'section-'.strtolower($title)" :title="$title">
<x-slot:head>
@if ($loop->first)
@if (($recordFamilies ?? null) && $recordFamilies['stale'] && !($recordFamilies['initial_read_pending'] ?? false) && !$readFailed && !$unreadRows)<p class="domains-hint">Waiting for a registrar update.</p>@endif
@if (($recordFamilies ?? null) && !$readFailed)@include('domains::management.record-read-note', ['recordFamilies' => $recordFamilies])@endif
@endif
</x-slot:head>
@if ($title === 'Registration' && $authCode)
<x-domains::customer.rows>
<x-domains::customer.row label="Auth code">
@if ($authCode['missing'])<x-domains::customer.unread :fix="$authCode['fix']" />@else<span class="domains-card__v">Saved</span> <span class="domains-row__a domains-card__a"><a class="domains-a" href="{{ $authCode['action']['url'] }}">{{ $authCode['action']['label'] }}</a></span>@endif
</x-domains::customer.row>
</x-domains::customer.rows>
@endif
@if ($caps)
<ul class="domains-rows">
@if (in_array('registrar', $caps, true))<x-domains::customer.settings-row id="registrar" label="Registrar"><span class="domains-row__v">{{ $domain->registrar }}</span></x-domains::customer.settings-row>@endif
@if (in_array('auto_renew', $caps, true))@include('domains::management.owner-auto-renew-row')@endif
@include('domains::management.owner-management', ['caps' => array_diff($caps, ['registrar', 'auto_renew'])])
</ul>
@endif
</x-domains::customer.section>
@endforeach
@endif
<x-slot:rail>@unless ($domain->setupPending)@include('domains::partials.activity')@endunless</x-slot:rail>
</x-domains::customer.split>
@if ($sheet->head === 'renew')@include('domains::management.owner-renew')@endif
@include('domains::management.owner-glue', ['action' => $sheet->action('glue'), 'section' => $domain->management['glue'] ?? [], 'show' => $domain->actions['show']])
@include('domains::partials.client-script')
@include('domains::management.management-poll')
@include('domains::partials.order-poll')
@endif
</div></div>
@endcomponent
