@use('Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay')
@use('Paymenter\Extensions\Servers\Domains\Presentation\StaffTime')
{{-- MIT, Copyright (c) 2026 Autonomic Engineering. The Renew dialog, opened from Renew now in the page head. --}}
@php
    $show = $domain->actions['show'];
    $renewOpen = request()->query('edit') === 'renew' || session('domains_failed_form') === $domain->renewNow['url'];
    $terms = $domain->renewNow['terms'];
    $lines = $renewalChoices['lines'] ?? [];
    $first = $lines[reset($terms)] ?? null;
    $breakdown = static function (?array $line): string {
        if (!isset($line['first_year'], $line['renewal']) || $line['years'] < 2) { return ''; }
        [$firstYear, $renewal] = [MoneyDisplay::charge($line['first_year']), MoneyDisplay::charge($line['renewal'])];
        return $firstYear === $renewal ? '' : 'Year 1 '.$firstYear.($line['years'] === 2 ? ', year 2 '.$renewal : ', years 2–'.$line['years'].' '.$renewal.' each');
    };
    $expiryText = static fn (?array $line) => isset($line['expiry']) ? StaffTime::day($line['expiry']) : 'Confirmed after renewal';
    $totalText = static fn (?array $line) => $domain->complimentary ? MoneyDisplay::charge('0.00') : (isset($line['total']) ? MoneyDisplay::charge($line['total']) : 'Shown on the invoice');
@endphp
<dialog id="edit-renew" class="domains-confirm domains-edit domains-dialog-sheet" aria-labelledby="edit-renew-title" @if ($renewOpen) open @endif>
@include('domains::management.edit-heading', ['id' => 'renew', 'title' => 'Renew '.$domain->name, 'open' => $renewOpen, 'cancel' => $show])
<form method="POST" action="{{ $domain->renewNow['url'] }}" class="domains-owner-form" data-renewal-form>
@include('domains::partials.form-key', ['action' => 'renew'])
{{-- What this form shows, so nothing else is billed. --}}
<input type="hidden" name="expiry" value="{{ $domain->expiry }}">
@foreach ($lines as $line)<input type="hidden" name="totals[{{ $line['years'] }}]" value="{{ $line['total'] }}">@endforeach
<dl class="domains-card">
<div><dt><label for="renew-years">Years</label></dt><dd>
<select id="renew-years" class="domains-input domains-term-select" name="years" autofocus>
@foreach ($terms as $years)
@php($line = $lines[$years] ?? null)
<option value="{{ $years }}" data-expiry="{{ $expiryText($line) }}" data-breakdown="{{ $breakdown($line) }}">{{ \Paymenter\Extensions\Servers\Domains\Presentation\TermChoice::label((int) $years, $line ? $totalText($line) : null) }}</option>
@endforeach
</select><span class="domains-sub" data-renewal-breakdown>{{ $breakdown($first) }}</span></dd></div>
<div data-renewal-summary hidden><dt>New expiry</dt><dd data-renewal-expiry>{{ $expiryText($first) }}</dd></div>
@if ($lines)<noscript><div><dt>Term totals</dt><dd>
@foreach ($lines as $line)
<p>{{ \Paymenter\Extensions\Servers\Domains\Presentation\TermChoice::years((int) $line['years']) }}: {{ $totalText($line) }}, new expiry {{ $expiryText($line) }} @if ($detail = $breakdown($line))<span class="domains-sub">{{ $detail }}</span>@endif</p>
@endforeach
</dd></div></noscript>@endif
</dl>
@if ($domain->renewNow['repeat_at'] ?? null)<p class="domains-hint" role="note" data-renewal-repeat>@unless ($domain->complimentary)We’ll create the invoice when you continue. @endunless We’ll send the renewal to the registrar{{ $domain->complimentary ? '' : ' after payment,' }} no earlier than @include('domains::partials.moment', ['at' => $domain->renewNow['repeat_at']]).</p>@endif
@if ($domain->renewNow['late'] ?? false)<p class="domains-hint">Late renewal @include('domains::partials.help', ['id' => 'late-renewal', 'label' => 'Late renewal', 'helpText' => \Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\LateRenewal::HELP])</p>@endif
@include('domains::management.edit-buttons', ['open' => $renewOpen, 'cancel' => $show,
    'label' => $domain->complimentary ? 'Confirm renewal' : 'Continue to payment'])
</form>
</dialog>
