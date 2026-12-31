{{-- MIT, Copyright (c) 2026 Autonomic Engineering. Why registrar records without a current read show Missing or Checking: said once, above the rows.
     Checking only while a read is due or running. --}}
{{-- Staff already read the queue state on the Next registrar read line, so they get only what that line does not say. --}}
@php
    $staff ??= false;
    // A due follow-up can be waiting in the queue. Staff already see the queue or the sync notice.
    $checking = $recordFamilies['read_checking'] ?? false;
    $unread = !($recordFamilies['cancelled_without_records'] ?? false) && collect($recordFamilies['rows'] ?? [])->contains('state', 'unknown');
@endphp
@if ($checking ? !$staff && ($unread || ($recordFamilies['read_running'] ?? false)) : $unread)
@if (!$staff && ($recordFamilies['initial_read_pending'] ?? false))
@unless (($notice['text'] ?? null) === \Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::INITIAL_READ)<p class="domains-hint">{{ \Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::INITIAL_READ }}</p>@endunless
@elseif ($checking)
<p class="domains-hint">{{ \Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Value::state(\Paymenter\Extensions\Servers\Domains\Presentation\State::Checking, $staff ? \Paymenter\Extensions\Servers\Domains\Presentation\Reader::Staff : \Paymenter\Extensions\Servers\Domains\Presentation\Reader::Customer) }}</p>
{{-- Paused or not set up is the account's state, which staff check. --}}
@elseif (($recordFamilies['records_paused'] ?? false) && $staff)
<p class="domains-hint">Record checks are paused or not set up for this registrar account. Check the registrar account page.</p>
{{-- Each row says it isn't read. The note stands in for the rows only when the page shows none of them. --}}
@elseif (!$staff && ($allUnread ?? false))
<p class="domains-hint">{{ \Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::NOT_READ_NOTE }}</p>
@elseif ($staff && ($recordFamilies['read_cause'] ?? null) && !($recordFamilies['read_code'] ?? null))
<p class="domains-hint">{{ $recordFamilies['read_cause'] }}</p>
@endif
@endif
