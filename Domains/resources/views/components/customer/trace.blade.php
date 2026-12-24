{{-- MIT, Copyright (c) 2026 Autonomic Engineering. Things that happened in order, the customer side of Panel\Trace: each step's mark
     and word come from its State for customers; an event has a tone's mark and no word, and a step with neither has no mark and keeps its own word, if any. A step under way may say a closer word than its state's (says). A step named for its state (Paid) says the word once. A step's label may be a link. Under it,
     who, the reason sentence, the invoice it names and the date. $steps is a list of [label, url, state, says, event, tone, by, reason, invoice, date, moment]. --}}
@props(['steps'])
<ol class="domains-trace" data-piece="trace">@foreach ($steps as $step)
@php($state = $step['state'] ?? null)
@php($tone = $step['tone'] ?? $state?->tone(\Paymenter\Extensions\Servers\Domains\Presentation\Reader::Customer)->value)
<li @if ($tone) data-domains-tone="{{ $tone }}" data-domains-state="{{ $state?->value ?? $step['event'] }}" @endif>@if ($tone)<span class="domains-trace-mark" aria-hidden="true"></span>@endif<div>@if ($step['url'] ?? null)<a class="domains-a" href="{{ $step['url'] }}">{{ $step['label'] }}</a>@else<b>{{ $step['label'] }}</b>@endif
@if ($step['what'] ?? null)<span class="domains-sub">{{ $step['what'] }}</span>@endif
@if ($step['by'] ?? null)<span class="domains-sub">By {{ $step['by'] }}</span>@endif
@if ($step['reason'] ?? null)<span class="domains-sub">{{ $step['reason'] }}</span>@endif
@if ($step['invoice'] ?? null)<span class="domains-sub"><a class="domains-a" href="{{ $step['invoice'][1] }}">{{ \Paymenter\Extensions\Servers\Domains\Presentation\CustomerValues::invoice($step['invoice'][0]) }}</a></span>@endif
@if ($step['date'] ?? null)<span class="domains-sub">@if ($step['moment'] ?? false)@include('domains::partials.moment', ['at' => $step['date']])@else @include('domains::partials.date', ['date' => $step['date']])@endif</span>@endif</div>@if ($state && $state->label() !== $step['label'])<span class="domains-trace-word">{{ $step['says'] ?? $state->label() }}</span>@elseif ($state)@elseif ($step['word'] ?? null)<span class="domains-trace-word">{{ $step['word'] }}</span>@endif</li>
@endforeach</ol>
