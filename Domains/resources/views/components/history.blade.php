{{-- MIT, Copyright (c) 2026 Autonomic Engineering. What happened to a domain (Holding\History\DomainHistory), one list for both readers: a mark, the title, what changed and why, then who and when.
     $shown entries, then the rest behind one line. Staff get the panel's trace; the customer's page draws its own mark. --}}
@props(['entries', 'shown', 'staff' => false])
@foreach (array_filter([array_slice($entries, 0, $shown), array_slice($entries, $shown)]) as $older => $part)
@if ($older)<details class="domains-history-older" wire:ignore.self><summary class="domains-a">Show {{ count($part) }} older</summary>@endif
<ol class="{{ $staff ? 'domains-panel-trace' : 'domains-trace' }} domains-history" data-piece="trace">@foreach ($part as $entry)
<li @class(['domains-panel-step' => $staff]) data-domains-tone="{{ $entry['tone'] }}" data-domains-state="{{ $entry['kind'] }}">@if (!$staff)<span class="domains-trace-mark" aria-hidden="true"></span>@endif<div @class(['domains-panel-step-tx' => $staff])>@if ($entry['url'] ?? null)<a class="domains-history-title" href="{{ $entry['url'] }}">{{ $entry['title'] }}</a>@else<b class="domains-history-title">{{ $entry['title'] }}</b>@endif
@foreach ($entry['lines'] ?: ($entry['invoice'] ? [''] : []) as $line)<span class="domains-panel-step-d domains-history-line">{{ $line }}@if ($loop->last && $entry['invoice']){{ $line === '' ? '' : ', ' }}@php($number = ctype_digit(substr((string)$entry['invoice'][0], 0, 1)) ? 'Invoice '.$entry['invoice'][0] : $entry['invoice'][0])
@if ($entry['invoice'][1])<a class="domains-a" href="{{ $entry['invoice'][1] }}">{{ $number }}</a>@else{{ $number }}@endif @endif</span>
@endforeach<span class="domains-panel-step-d">@if ($entry['who']){{ $entry['who'] }}, @elseif ($entry['outcome'] === 'found')Found @endif @include($entry['kind'] === 'expired' ? 'domains::partials.date' : 'domains::partials.moment', ['at' => $entry['at'], 'date' => $entry['at']])</span></div></li>
@endforeach</ol>
@if ($older)</details>@endif
@endforeach
