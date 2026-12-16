@php $staff ??= false; $part ??= null; $summarised ??= false; $notYet = $staff ? ($recordFamilies['not_at_registrar'] ?? null) : null; @endphp
<div class="domains">
@if ($part !== 'tail' && $notYet)
<p class="domains-hint">No registrar records yet. They are read once the {{ $notYet === 'transfer' ? 'transfer finishes' : 'registration is confirmed' }}.</p>
@elseif ($part !== 'tail')
@if ($recordFamilies['stale'] && ($readScheduling ?? true) && !$staff)<p class="domains-hint">Waiting for a registrar update.</p>@endif
@if (!$summarised && $recordFamilies['at'])<p class="domains-hint">Last registrar read: @include('domains::partials.moment', ['at'=>$recordFamilies['at']])</p>@endif
@if ($staff && !$summarised && $recordFamilies['failed_family'])<p class="domains-hint">Last read failed for {{ collect($recordFamilies['rows'])->firstWhere('kind', $recordFamilies['failed_family'])['label'] ?? $recordFamilies['failed_family'] }}. {{ $recordFamilies['staff_hold'] }}</p>@endif
@if ($staff && !$summarised && ($readScheduling ?? true) && !($recordFamilies['cancelled_without_records'] ?? false))
@if (!empty($recordFamilies['read_running']) && !empty($recordFamilies['read_queued']))
<p class="domains-hint">Registrar read due @include('domains::partials.moment', ['at'=>gmdate(DATE_ATOM, $recordFamilies['next_read'])]).</p>
@else
<p class="domains-hint">Next registrar read: @if ($recordFamilies['next_read'] !== null && ($recordFamilies['read_queued'] ?? false))Waiting its turn in the account’s read queue, due since @include('domains::partials.moment', ['at'=>gmdate(DATE_ATOM, $recordFamilies['next_read'])]).@elseif ($recordFamilies['next_read'] !== null)@include('domains::partials.moment', ['at'=>gmdate(DATE_ATOM, $recordFamilies['next_read'])])@elseif ($recordFamilies['read_stopped'] && $recordFamilies['read_code'] === 'domain_not_in_account')None until the domain is in this account. @if ($recordFamilies['read_failed_at'])Last failure: @include('domains::partials.moment', ['at'=>$recordFamilies['read_failed_at']])@endif @elseif ($recordFamilies['read_retry_at'] ?? null){{ $recordFamilies['read_retry_at'] <= app(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class)->now()->getTimestamp() ? 'Due since ' : '' }}@include('domains::partials.moment', ['at'=>gmdate(DATE_ATOM, $recordFamilies['read_retry_at'])]). Retrying daily after {{ $recordFamilies['read_attempts'] }} attempts.@if ($recordFamilies['read_failed_at']) Last failure: @include('domains::partials.moment', ['at'=>$recordFamilies['read_failed_at']])@endif @elseif ($recordFamilies['read_stopped'])Stopped{{ $recordFamilies['read_attempts'] >= 1 ? ' after '.$recordFamilies['read_attempts'].' '.($recordFamilies['read_attempts'] === 1 ? 'attempt' : 'attempts') : '' }}.@if ($recordFamilies['read_code'] && $recordFamilies['read_cause'] !== \Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingReadRetry::STOPPED_CAUSE) {{ $recordFamilies['read_cause'] }}@endif @if ($recordFamilies['read_failed_at'])Last failure: @include('domains::partials.moment', ['at'=>$recordFamilies['read_failed_at']])@endif @else No read queued. The domain must be active and its registrar read setup enabled.@endif</p>
@endif
@if ($recordFamilies['read_code'] && !$recordFamilies['read_stopped'])<p class="domains-hint">{{ $recordFamilies['read_cause'] === \Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingReadRetry::STOPPED_CAUSE ? 'The registrar read failed.' : $recordFamilies['read_cause'] }} {{ $recordFamilies['read_attempts'] }} {{ $recordFamilies['read_attempts'] === 1 ? 'attempt' : 'attempts' }}.@if ($recordFamilies['read_failed_at']) Last failure: @include('domains::partials.moment', ['at'=>$recordFamilies['read_failed_at']])@endif</p>@endif
@endif
@if (($readScheduling ?? true) && !$summarised)
@include('domains::partials.record-read-note', ['recordFamilies' => $recordFamilies, 'staff' => $staff])
@endif
@if ($staff && !($recordFamilies['cancelled_without_records'] ?? false) && $recordFamilies['last_complete_at'] && ($summarised || $recordFamilies['last_complete_at'] !== $recordFamilies['at']))<p class="domains-hint">Last complete read: @include('domains::partials.moment',['at'=>$recordFamilies['last_complete_at']])</p>@endif
@if ($recordFamilies['cancelled_without_records'] ?? false)
<p class="domains-hint">{{ ($recordFamilies['cancelled_without_records'] ?? null) === 'transfer' ? 'Transfer' : 'Registration' }} cancelled; no registrar records to check</p>
@elseif ($part === null)
<dl class="domains-card">
@foreach ($recordFamilies['rows'] as $family)
<div><dt>{{ $family['label'] }}</dt><dd>@include('domains::partials.record-family-status',['family'=>$family,'staff'=>$staff,'readAt'=>$recordFamilies['at']])</dd></div>
@endforeach
</dl>
@endif
@endif
@if ($part !== 'head')
@if ($recordFamilies['caa'])
<h3 class="domains-h3">CAA records</h3>
@if ($recordFamilies['caa_at'])<p class="domains-hint">@unless ($recordFamilies['caa_shared'] ?? false)Last confirmed CAA: @include('domains::partials.moment', ['at'=>$recordFamilies['caa_at']]). @endunless These are historical records.</p>@endif
<div class="domains-tablewrap" tabindex="0" role="region" aria-label="Read-only CAA records"><table class="domains-tbl"><thead><tr><th scope="col">Host</th><th scope="col">Type</th><th scope="col">Value</th><th scope="col">TTL</th></tr></thead><tbody>
@foreach ($recordFamilies['caa'] as $record)<tr><td class="domains-mono">{{ $record['name'] }}</td><td>CAA</td><td>{{ $record['value'] }}</td><td>{{ $record['ttl'] ?? 'Unknown' }}</td></tr>@endforeach
</tbody></table></div>
@endif
@endif
</div>
