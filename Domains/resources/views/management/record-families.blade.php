@php $staff ??= false; $headOnly ??= false; $summarised ??= false; $notYet = $staff ? ($recordFamilies['not_at_registrar'] ?? null) : null; @endphp
<div class="domains">
@if ($notYet)
<p class="domains-hint">No registrar records yet. They are read once the {{ $notYet === 'transfer' ? 'transfer finishes' : 'registration is confirmed' }}.</p>
@else
@if ($recordFamilies['stale'] && ($readScheduling ?? true) && !$staff)<p class="domains-hint">Waiting for a registrar update.</p>@endif
@if (!$summarised && $recordFamilies['at'])<p class="domains-hint" data-read-time>Last read: @include('domains::partials.moment', ['at'=>$recordFamilies['at']])</p>@endif
@if ($staff && !$summarised && $recordFamilies['failed_family'])<p class="domains-hint">Last read failed for {{ collect($recordFamilies['rows'])->firstWhere('kind', $recordFamilies['failed_family'])['label'] ?? $recordFamilies['failed_family'] }}. {{ $recordFamilies['staff_hold'] }}</p>@endif
@if ($staff && !$summarised && ($readScheduling ?? true) && !($recordFamilies['cancelled_without_records'] ?? false))
@if (!empty($recordFamilies['read_running']) && !empty($recordFamilies['read_queued']))
<p class="domains-hint">Registrar read due @include('domains::partials.moment', ['at'=>gmdate(DATE_ATOM, $recordFamilies['next_read'])]).</p>
@elseif ($departure ?? false)
@if ($recordFamilies['read_failed_at'])<p class="domains-hint">Last failure: @include('domains::partials.moment', ['at'=>$recordFamilies['read_failed_at']])</p>@endif
@elseif (($recordFamilies['read_queued'] ?? false) || ($recordFamilies['next_read'] ?? $recordFamilies['read_retry_at'] ?? null) === null)
{{-- A read that is scheduled as usual needs no line; one that waits, stopped or is not queued says so. --}}
<p class="domains-hint">Next read: @if ($recordFamilies['read_queued'] ?? false)Waiting its turn in the account’s read queue, due since @include('domains::partials.moment', ['at'=>gmdate(DATE_ATOM, $recordFamilies['next_read'])]).@elseif ($recordFamilies['read_stopped'] && $recordFamilies['read_code'] === 'domain_not_in_account')None until the domain is in this account. @if ($recordFamilies['read_failed_at'])Last failure: @include('domains::partials.moment', ['at'=>$recordFamilies['read_failed_at']])@endif @elseif ($recordFamilies['read_stopped'])Stopped{{ $recordFamilies['read_attempts'] >= 1 ? ' after '.$recordFamilies['read_attempts'].' '.($recordFamilies['read_attempts'] === 1 ? 'attempt' : 'attempts') : '' }}.@if ($recordFamilies['read_code'] && $recordFamilies['read_cause'] !== \Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingReadRetry::STOPPED_CAUSE) {{ $recordFamilies['read_cause'] }}@endif @if ($recordFamilies['read_failed_at'])Last failure: @include('domains::partials.moment', ['at'=>$recordFamilies['read_failed_at']])@endif @else No read queued. The domain must be active and its registrar read setup enabled.@endif</p>
@endif
@if ($recordFamilies['read_code'] && !$recordFamilies['read_stopped'])<p class="domains-hint">{{ $recordFamilies['read_cause'] === \Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingReadRetry::STOPPED_CAUSE ? 'The registrar read failed.' : $recordFamilies['read_cause'] }} {{ $recordFamilies['read_attempts'] }} {{ $recordFamilies['read_attempts'] === 1 ? 'attempt' : 'attempts' }}.@if ($recordFamilies['read_failed_at']) Last failure: @include('domains::partials.moment', ['at'=>$recordFamilies['read_failed_at']])@endif</p>@endif
@endif
@if (($readScheduling ?? true) && !$summarised)
@include('domains::management.record-read-note', ['recordFamilies' => $recordFamilies, 'staff' => $staff])
@endif
@if ($staff && !($recordFamilies['cancelled_without_records'] ?? false) && $recordFamilies['last_complete_at'] && ($summarised || $recordFamilies['last_complete_at'] !== $recordFamilies['at']))<p class="domains-hint" data-read-time>Last complete read: @include('domains::partials.moment',['at'=>$recordFamilies['last_complete_at']])</p>@endif
@if ($recordFamilies['cancelled_without_records'] ?? false)
<p class="domains-hint">{{ ($recordFamilies['cancelled_without_records'] ?? null) === 'transfer' ? 'Transfer' : 'Registration' }} cancelled; no registrar records to check</p>
@elseif (!$headOnly)
<dl class="domains-card">
@foreach ($recordFamilies['rows'] as $family)
<div><dt>{{ $family['label'] }}</dt><dd>@include('domains::management.record-family-status',['family'=>$family,'staff'=>$staff,'readAt'=>$recordFamilies['at'],'shownReads'=>[$summarised ? null : $recordFamilies['at'], $staff ? $recordFamilies['last_complete_at'] : null]])</dd></div>
@endforeach
</dl>
@endif
@endif
</div>
