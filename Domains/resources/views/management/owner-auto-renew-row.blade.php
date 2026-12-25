{{-- MIT, Copyright (c) 2026 Autonomic Engineering. The Auto-renew row: the switch, who pays and when, and its form. Turning it off confirms in a dialog. --}}
@php
    $on = $domain->autoRenew ? $domain->autoRenew['enabled'] : $domain->renewal !== 'Off';
    $sheet ??= \Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::sheet($domain, $support ?? null);
    $line = \Paymenter\Extensions\Servers\Domains\Presentation\RenewalPayment::ownerLine($domain, $on, $sheet, $support ?? null);
    [$before, $after] = $line['link'] === null ? [$line['text'], ''] : explode($line['link'], $line['text'], 2);
    $action = $sheet->action('auto_renew');
    $plain = \Paymenter\Extensions\Servers\Domains\Presentation\Plain::class;
@endphp
<x-domains::customer.settings-row id="auto-renew" label="Auto-renew" :help="true" :opens="$action">
<span class="domains-row__v">{{ $on && !$domain->invoicesScheduled ? \Paymenter\Extensions\Servers\Domains\Presentation\State::Paused->label() : \Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Value::plain($on ? $plain::On : $plain::Off) }}
@if ($line['text'] !== '')<span class="domains-sub">{{ $before }}@if ($line['link'] !== null)<a class="domains-a domains-a--alone domains-nowrap" href="{{ $line['url'] ?? $domain->actions['autoPay'] }}">{{ $line['link'] }}</a>@endif{{ $after }}</span>@endif</span>
<span class="domains-row__a">@if ($domain->departureSuspected)<button class="domains-btn domains-btn--secondary domains-btn--sm" type="button" aria-disabled="true" aria-describedby="departure-pause">{{ $on ? 'Turn off' : 'Turn on' }}</button>@elseif (\Paymenter\Extensions\Servers\Domains\Presentation\RenewalPayment::turnOnPaused($domain))<span class="domains-help" data-help><button class="domains-a domains-linkbtn" type="button" aria-disabled="true" aria-describedby="auto-renew-paused" aria-expanded="false" aria-controls="auto-renew-paused">Turn on</button><span class="domains-help-pop" id="auto-renew-paused">We’ve paused automatic renewal invoices.@if (isset($domain->renewNow['url'])) You can still renew manually.@endif</span></span>@elseif ($action === 'auto_renew')<button type="submit" form="form-auto-renew" class="domains-a domains-linkbtn">{{ $on ? 'Turn off' : 'Turn on' }}</button>@elseif ($action === 'keep')<button class="domains-a domains-linkbtn" type="submit" form="keep-service">Keep service</button>@elseif ($action === 'support' && !isset($line['url']))<a class="domains-a" href="{{ $support }}">Contact support</a>@endif</span>
@if ($action === 'keep')
<form id="keep-service" method="POST" action="{{ $domain->actions['keep'] }}">@include('domains::partials.form-key', ['action' => 'keep'])</form>
@elseif ($action === 'auto_renew')
<form id="form-auto-renew" method="POST" action="{{ $domain->autoRenew['url'] }}" class="domains-owner-form" @if ($on) data-confirm @endif>
@include('domains::partials.form-key', ['action' => 'auto-renew'])
<input type="hidden" name="enabled" value="{{ $on ? '0' : '1' }}">
@if ($on)
@include('domains::management.owner-confirm', ['id' => 'auto-renew', 'open' => session('domains_confirm') === 'auto-renew', 'cancel' => $domain->actions['show'], 'title' => 'Turn off auto-renew?', 'button' => ($domain->autoRenew['invoice'] ?? null) === 'partial' ? null : 'Turn off',
    'risk' => \Paymenter\Extensions\Servers\Domains\Presentation\RenewalPayment::offRisk($domain)])
@endif
</form>
@endif
</x-domains::customer.settings-row>
