{{-- MIT, Copyright (c) 2026 Autonomic Engineering. Steps in order: each step's mark and word come from its State for customers, and a step
     without one has neither. A step named for its state (Paid) says the word once. $steps is a list of [label, state, reason]. --}}
@props(['steps'])
<ol class="domains-trace" data-piece="trace">@foreach ($steps as $step)
@php($state = $step['state'] ?? null)
<li @if ($state) data-domains-tone="{{ $state->tone(\Paymenter\Extensions\Servers\Domains\Presentation\Reader::Customer)->value }}" data-domains-state="{{ $state->value }}" @endif>@if ($state)<span class="domains-trace-mark" aria-hidden="true"></span>@endif<div><b>{{ $step['label'] }}</b>
@if ($step['reason'] ?? null)<span class="domains-sub">{{ $step['reason'] }}</span>@endif</div>@if ($state && $state->label() !== $step['label'])<span class="domains-trace-word">{{ $state->label() }}</span>@endif</li>
@endforeach</ol>
