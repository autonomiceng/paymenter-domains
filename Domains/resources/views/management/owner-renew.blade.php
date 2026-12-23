@use('Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay')
@use('Paymenter\Extensions\Servers\Domains\Presentation\StaffTime')
{{-- MIT, Copyright (c) 2026 Autonomic Engineering. The Renew dialog, opened from Renew now in the page head. --}}
@php
    $show = $domain->actions['show'];
    $renewOpen = request()->query('edit') === 'renew' || session('domains_failed_form') === $domain->renewNow['url'];
    $renewalOn = $domain->autoRenew ? $domain->autoRenew['enabled'] : $domain->renewal !== 'Off';
    $complimentary = $domain->renewalPrice === \Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryAccounts::LABEL;
    $terms = $domain->renewNow['terms'];
    $lines = $renewalChoices['lines'] ?? [];
    $first = $lines[reset($terms)] ?? null;
    $breakdown = static function (?array $line): string {
        if (!isset($line['first_year'], $line['renewal']) || $line['years'] < 2) { return ''; }
        $remaining = $line['years'] - 1;
        [$firstYear, $renewal] = [MoneyDisplay::charge($line['first_year']), MoneyDisplay::charge($line['renewal'])];
        if ($firstYear === $renewal) { return ''; }
        return $firstYear.' for the first added year + '.
            ($remaining === 1 ? $renewal.' for the next year.' : MoneyDisplay::perYear($renewal).' for the next '.$remaining.' years.');
    };
    $expiryText = static fn (?array $line) => isset($line['expiry']) ? StaffTime::day($line['expiry']) : 'Confirmed after renewal';
    $totalText = static fn (?array $line) => $complimentary ? MoneyDisplay::charge('0.00') : (isset($line['total']) ? MoneyDisplay::charge($line['total']) : 'Shown on the invoice');
@endphp
<dialog id="edit-renew" class="domains-confirm domains-edit domains-dialog-sheet" aria-labelledby="edit-renew-title" @if ($renewOpen) open @endif>
@include('domains::management.edit-heading', ['id' => 'renew', 'title' => 'Renew '.$domain->name, 'open' => $renewOpen, 'cancel' => $show])
<form method="POST" action="{{ $domain->renewNow['url'] }}" class="domains-owner-form" data-renewal-form>
@include('domains::partials.form-key', ['action' => 'renew'])
{{-- What this form shows, so nothing else is billed. --}}
<input type="hidden" name="expiry" value="{{ $domain->expiry }}">
@foreach ($lines as $line)<input type="hidden" name="totals[{{ $line['years'] }}]" value="{{ $line['total'] }}">@endforeach
<dl class="domains-card">
<div><dt>Expires</dt><dd>@include('domains::partials.date', ['date' => $domain->expiry])@if ($domain->renewNow['order_by'] ?? null)<span class="domains-sub">Renew online by @include('domains::partials.date', ['date' => $domain->renewNow['order_by']]).</span>@endif</dd></div>
<div><dt><label for="renew-years">Years</label></dt><dd>
<select id="renew-years" class="domains-input domains-term-select" name="years" autofocus>
@foreach ($terms as $years)
@php($line = $lines[$years] ?? null)
<option value="{{ $years }}" data-expiry="{{ $expiryText($line) }}" data-breakdown="{{ $breakdown($line) }}" data-total="{{ $totalText($line) }}">{{ \Paymenter\Extensions\Servers\Domains\Presentation\TermChoice::label((int) $years, $line ? $totalText($line) : null) }}</option>
@endforeach
</select></dd></div>
<div data-renewal-summary hidden><dt>New expiry</dt><dd data-renewal-expiry>{{ $expiryText($first) }}</dd></div>
<div data-renewal-summary hidden><dt>Total</dt><dd><strong class="domains-total" data-renewal-total>{{ $totalText($first) }}</strong><span class="domains-sub" data-renewal-breakdown>{{ $breakdown($first) }}</span></dd></div>
@if ($lines)<noscript><div><dt>Term totals</dt><dd>
@foreach ($lines as $line)
<p>{{ \Paymenter\Extensions\Servers\Domains\Presentation\TermChoice::years((int) $line['years']) }}: {{ $totalText($line) }}, new expiry {{ $expiryText($line) }} @if ($detail = $breakdown($line))<span class="domains-sub">{{ $detail }}</span>@endif</p>
@endforeach
</dd></div></noscript>@endif
@if ($renewalOn && isset($renewalChoices['next_annual']))<div><dt>Next annual renewal</dt><dd>{{ MoneyDisplay::perYear(MoneyDisplay::charge($renewalChoices['next_annual'])) }}<span class="domains-sub">Renewal prices may change.</span></dd></div>@endif
</dl>
@if ($domain->renewNow['repeat_at'] ?? null)<p class="domains-hint" role="note" data-renewal-repeat>The invoice is due now. If paid by @include('domains::partials.moment', ['at' => $domain->renewNow['repeat_at']]), the renewal request goes to the registrar then.</p>@endif
@if ($domain->renewNow['late'] ?? false)<p class="domains-hint">Late renewal @include('domains::partials.help', ['id' => 'late-renewal', 'label' => 'Late renewal', 'helpText' => \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLateRenewal::HELP])</p>@endif
@include('domains::management.edit-buttons', ['open' => $renewOpen, 'cancel' => $show,
    'label' => $complimentary ? 'Confirm renewal' : 'Create invoice'])
</form>
</dialog>
