{{-- MIT, Copyright (c) 2026 Autonomic Engineering. The time belongs to the records on screen, even when a check fails. --}}
@use('Paymenter\Extensions\Servers\Domains\Presentation\State')
@use('Paymenter\Extensions\Servers\Domains\Presentation\Reader')
@php($asOf = $page->asOf())
@if ($checking || $readFailed || $asOf)
<div class="domains-dns-read" role="status" data-dns-read @if ($page->partial) data-dns-partial @endif>
@if ($checking)
<span data-dns-check="{{ $here }}?{{ $checkQuery ?? 'check=1' }}" class="domains-panel-st" data-domains-tone="{{ State::Checking->tone(Reader::Customer)->value }}">{{ $asOf ? State::Checking->label() : 'Reading DNS records…' }}</span>
@if (!$form)<noscript><a class="domains-a" href="{{ $here }}?{{ $checkQuery ?? 'check=1' }}">Read records</a></noscript>@endif
@endif
@if ($checking || $readFailed)
<span @if (!$readFailed) hidden @endif data-dns-failure><span class="domains-panel-st" data-domains-tone="{{ State::CouldntRead->tone(Reader::Customer)->value }}">Couldn’t read DNS records.</span>@if (!$form) <a class="domains-a" href="{{ $here }}">Try again</a>@endif</span>
@endif
@if ($checking)
<span hidden data-dns-changed class="domains-tone-text-warn">Records changed elsewhere.@if ($form) Your edit isn’t saved yet.@endif</span>
@endif
@if ($asOf)<span class="domains-muted" data-dns-time>Records from @include('domains::partials.moment', ['at' => $asOf, 'compact' => true])</span>@endif
</div>
@endif
