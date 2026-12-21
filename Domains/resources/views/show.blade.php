@component('layouts.app', ['title' => $domain->name, 'sidebar' => true])
<div class="container mt-14"><div class="domains">
@include('domains::partials.styles')
@php
    $support = ($summary ?? null)?->urls['support'] ?? \Paymenter\Extensions\Servers\Domains\Presentation\Missing::supportUrl();
    // A departed page has no notice: its head says the departure with its saved reason.
    $notice = ($departed ?? null) ? null : \Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::notice($domain, $support, $summary ?? null);
    $pill = \Paymenter\Extensions\Servers\Domains\Presentation\StatusPill::owned($domain, $summary ?? null);
    $readHeld = \Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::readHeldSaid($notice);
    $readAt = $recordFamilies['at'] ?? null;
    // When reads are held, the page notice says so with its read times; otherwise the settings section says when it was Checked. Rows leave out a time said here.
    $shownReads = [$readHeld && ($recordFamilies['read_failed'] ?? false) ? $recordFamilies['last_complete_at'] : null, !$readHeld && !(($recordFamilies['read_checking'] ?? false) && ($recordFamilies['read_running'] ?? false)) ? $readAt : null];
    $day = static fn ($at) => $at ? \Paymenter\Extensions\Servers\Domains\Presentation\Fact::date($at, \Paymenter\Extensions\Servers\Domains\Presentation\Reader::Customer) : null;
    $failure = $day(strtotime($recordFamilies['read_failed_at'] ?? ''));
    $next = $day(($recordFamilies['read_queued'] ?? false) ? null : ($recordFamilies['next_read'] ?? null));
    $readLabel = 'Last complete read'; // Its line carries data-read-time: rows leave out a date this line already shows.
    $noticeTimes = !$readHeld ? [] : array_filter([$readLabel => $day(strtotime($shownReads[0] ?? '')), 'Last failure'.($failure == $next ? ' and next check' : '') => $failure, 'Next check' => $next != $failure ? $next : null]);
    // The status reason is said once: the page notice already gives it, so the line under the status would repeat it.
    if ($pill && $notice && filled($pill['reason'] ?? null) && str_contains(strtolower($notice['text']), strtolower(rtrim($pill['reason'], '.')))) { $pill['reason'] = null; }
    // Work that is ours (a cyan or green head) is said once, by the notice; an amber or red head keeps its reason.
    if ($pill && $notice && !in_array($pill['tone'] ?? null, ['warn', 'err'], true)) { $pill['reason'] = null; }
    $state = $pill ? \Paymenter\Extensions\Servers\Domains\Presentation\CustomerValues::labelled($pill['label'], $pill['reason'] ?? null) : null;
    $orderPayment = \Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::orderPayment($domain->order);
    $authCode = \Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::authCode($domain, $support);
    $settings = array_values(array_filter(['flags', 'lock', 'privacy', 'auth_code_email', 'contacts', 'nameservers', 'dns', 'ds', 'srv', 'glue'], fn ($cap) => ($cap !== 'privacy' || \Paymenter\Extensions\Servers\Domains\Presentation\PrivacyVisibility::SHOWN) && (isset($domain->management[$cap]) || ($cap === 'nameservers' && $domain->syncPaused))
        // The initial notice covers Domain settings. Once read, the rows below show each setting.
        && !($cap === 'flags' && ($domain->management['flags']['family_only'] ?? false)
            && (($domain->management['flags']['family']['state'] ?? null) === 'complete'
                || (($domain->management['flags']['family']['initial_read_pending'] ?? false)
                    && ($domain->management['flags']['family']['state'] ?? null) === 'unknown')))));
@endphp
@if ($departed ?? null)
{{-- A confirmed departure (mocks 02, 02b, 02c): read-only, with the way back as the one action. --}}
<x-domains::customer.head :title="$domain->name" :demo="$domain->demo" :test="$domain->testEnvironment" :store="$storeMode ?? false" :crumbs="[['Domains', route('domains.domains.index')], [$domain->name, null]]" :state="$state">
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
<x-domains::customer.head :title="$domain->name" :demo="$domain->demo" :test="$domain->testEnvironment" :store="$storeMode ?? false" :crumbs="[['Domains', route('domains.domains.index')], [$domain->name, null]]">
@if ($state)
<x-slot:state><div class="domains-row">{{ $state }}
@if (!$domain->departureSuspected && view()->exists('components.domain-actions'))
<x-dynamic-component component="domain-actions" :domain="$domain->name" />
@endif
</div></x-slot:state>
@endif
</x-domains::customer.head>
@if ($domain->departureSuspected)<p class="domains-hint">Didn't move this domain? @include('domains::partials.contact-support')</p>@endif
@include('domains::partials.notices', ['fieldKeys'=>['nameservers','contact','dns','srv','ds','glue']])
@if ($notice)<x-domains::customer.notice :tone="$notice['tone']" :action="$notice['action']">{{ $notice['text'] }}
@foreach ($noticeTimes as $label => $time)<span class="domains-sub" @if ($label === $readLabel) data-read-time @endif>{{ $label }} @include('domains::components.panel.fact',['fact'=>$time])</span>@endforeach
</x-domains::customer.notice>@endif
<x-domains::customer.split>
@if ($orderPayment)
<x-domains::customer.section id="domain-order" :title="$orderPayment['title']" :note="$orderPayment['note']">
<x-slot:link><a class="domains-btn domains-btn--primary domains-btn--sm" href="{{ $orderPayment['url'] }}">{{ $orderPayment['label'] }}</a></x-slot:link>
@include('domains::management.owner-auto-renew')
</x-domains::customer.section>
@else
@include('domains::management.owner-renew')
@endif
@if ($settings || $authCode)
@php
    $unreadRows = ($recordFamilies ?? null) && collect($recordFamilies['rows'] ?? [])->contains('state', 'unknown');
    // If every record is waiting on its first read, the section note gives that state once.
    $allUnread = !$readHeld && ($recordFamilies ?? null) && collect($settings)->every(function ($cap) use ($domain) {
        $section = $domain->management[$cap] ?? [];
        return ($section['family']['state'] ?? null) === 'unknown'
            && empty($section['family']['read_failed']) && empty($section['actions']) && empty($section['current'])
            && empty($section['inventory']) && empty($section['caa']) && ($section['records'] ?? null) === null
            && empty($section['progress']) && empty($section['off']) && empty($section['transferHeld']);
    });
    $dns = array_intersect($settings, ['nameservers', 'dns', 'ds', 'srv', 'glue']);
    $ownership = array_diff($settings, $dns);
    $groups = [];
    if ($ownership || $authCode) { $groups['Ownership and transfer'] = $ownership; }
    if ($dns) { $groups['DNS'] = $dns; }

    // Fold only quiet, empty rows. A supported per-host action, retained data or a failed read stays visible.
    $advanced = array_intersect($dns, ['srv', 'glue']);
    $foldAdvanced = count($advanced) === 2 && !$domain->syncPaused && collect($advanced)->every(function ($cap) use ($domain) {
        $section = $domain->management[$cap];
        $family = $section['family'] ?? [];
        $knownEmpty = ($family['state'] ?? null) === 'complete' && !($family['limited'] ?? false);
        return $knownEmpty && ($family['count'] ?? null) === 0 && empty($family['hosts'])
            && empty($section['records']) && empty($section['fixed']) && empty($section['actions'])
            && empty($section['progress']) && empty($section['waiting']) && empty($section['warnings'])
            && empty($family['read_failed']) && empty($family['read_checking']) && empty($family['initial_read_pending']);
    });
@endphp
@foreach ($groups as $title => $caps)
@continue($allUnread && !$loop->first)
@php($fold = $title === 'DNS' && $foldAdvanced)
<x-domains::customer.section :id="$loop->first ? 'settings' : 'dns-settings'" :title="$title">
<x-slot:head>
@if ($loop->first)
@if (($recordFamilies ?? null) && $recordFamilies['stale'] && !($recordFamilies['initial_read_pending'] ?? false) && !$readHeld && !$unreadRows)<p class="domains-hint">Waiting for a registrar update.</p>@endif
@if (($recordFamilies ?? null) && !$readHeld)@include('domains::management.record-read-note', ['recordFamilies' => $recordFamilies])@endif
@if ($shownReads[1])<p class="domains-hint" data-read-time>Checked @include('domains::partials.moment', ['at' => $readAt, 'dateOnly' => true, 'suffix' => '.'])</p>@endif
@endif
</x-slot:head>
@if ($title === 'Ownership and transfer' && ($transferHeld = collect($domain->management)->first(fn($section) => isset($section['transferHeld']))))
<p id="transfer-hold" class="domains-hint">{{ $transferHeld['transferHeld']['customer'] }}</p>
@endif
@if ($title === 'Ownership and transfer' && $authCode)
<x-domains::customer.rows>
<x-domains::customer.row label="Auth code">
@if ($authCode['missing'])<x-domains::customer.unread :fix="$authCode['fix']" />@else<span class="domains-card__v">Saved</span> <span class="domains-row__a domains-card__a"><a class="domains-a" href="{{ $authCode['action']['url'] }}">{{ $authCode['action']['label'] }}</a></span>@endif
</x-domains::customer.row>
</x-domains::customer.rows>
@endif
@if ($caps && !$allUnread)
<ul class="domains-rows">
@include('domains::management.owner-management', ['caps' => $fold ? array_diff($caps, $advanced) : $caps])
@if ($fold)
<li>
<details class="domains-disclosure" data-record-disclosure>
<summary>Advanced DNS<span class="domains-sub">SRV and glue records</span></summary>
<ul class="domains-rows">@include('domains::management.owner-management', ['caps' => $advanced])</ul>
</details>
</li>
@endif
</ul>
@endif
</x-domains::customer.section>
@endforeach
@endif
<x-slot:rail>@unless ($domain->setupPending)@include('domains::partials.activity')@endunless</x-slot:rail>
</x-domains::customer.split>
@include('domains::partials.client-script')
@include('domains::management.management-poll')
@include('domains::partials.order-poll')
@endif
</div></div>
@endcomponent
