{{-- MIT, Copyright (c) 2026 Autonomic Engineering. The time belongs to the records on screen, even when a check fails. --}}
@use('Paymenter\Extensions\Servers\Domains\Presentation\State')
@use('Paymenter\Extensions\Servers\Domains\Presentation\Reader')
@php($asOf = $page->asOf())
@if ($checking || $readFailed || $asOf)
<div class="domains-dns-read" role="status" data-dns-read @if ($page->partial) data-dns-partial @endif>
@if ($checking)
<span data-dns-check="{{ $here }}?check=1" class="domains-panel-st" data-domains-tone="{{ State::Checking->tone(Reader::Customer)->value }}">{{ $asOf ? State::Checking->label() : 'Reading DNS records…' }}</span>
<noscript><a class="domains-a" href="{{ $here }}?check=1">Read records</a></noscript>
@endif
@if ($checking || $readFailed)
<span @if (!$readFailed) hidden @endif data-dns-failure><span class="domains-panel-st" data-domains-tone="{{ State::CouldntRead->tone(Reader::Customer)->value }}">{{ State::CouldntRead->label() }} DNS records</span> <a class="domains-a" href="{{ $here }}">Try again</a></span>
@endif
@if ($checking)
<span hidden data-dns-changed><span class="domains-tone-text-warn">Records changed elsewhere.</span> <a class="domains-a" href="{{ $here }}">Review changes</a></span>
@endif
@if ($asOf)<span class="domains-muted">{{ $readFailed || !empty($saved['history']) ? 'Records from' : 'Last checked' }} @include('domains::partials.moment', ['at' => $asOf])</span>@endif
</div>
@endif
