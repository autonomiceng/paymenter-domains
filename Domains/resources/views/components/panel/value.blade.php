{{-- MIT, Copyright (c) 2026 Autonomic Engineering. One panel value (Panel\Value): a state with its mark, a plain word or a fact, then a sentence under it and, for staff, a line of times and codes (a list or a labelled time occupies its own line), closed by any staff note. Without a skin it reads as stacked text. --}}
@props(['value'])
<div class="domains-panel-val" data-piece="value" data-domains-kind="{{ $value->kind }}">
@if ($value->tag !== null)<div>@endif
@if ($value->url !== null)<a class="domains-link" href="{{ $value->url }}">@endif
@if ($value->tone)<span class="domains-panel-st" data-domains-tone="{{ $value->tone->value }}" @if ($value->record !== null) data-domains-record="{{ $value->record }}" @endif>{{ $value->word }}</span>
@elseif ($value->fact)@if ($value->fact->kind === 'code')<div class="domains-panel-sub domains-panel-extra">@endif@include('domains::components.panel.fact', ['fact' => $value->fact])@if ($value->fact->kind === 'code')</div>@endif
@else<span class="domains-panel-plain">{{ $value->word }}</span>@endif
@if ($value->url !== null)</a>@endif
@if ($value->tag !== null) {{ $value->tag }}</div>@endif
@if ($value->sub !== null)<div class="domains-panel-sub" data-piece="sub">{{ $value->sub }}@if ($value->subAt !== null && ($value->kind !== 'state' || $value->labelled)) @include('domains::components.panel.fact', ['fact' => $value->subAt])@elseif ($value->subAt !== null), @include('domains::components.panel.fact', ['fact' => $value->subAt]).@endif</div>@endif
@if (($extra = $value->shownExtra()) || $value->shownNote() !== null)<div class="domains-panel-sub domains-panel-extra">@foreach ($extra as $fact)@if ($fact->label !== null)<div>@endif@include('domains::components.panel.fact', ['fact' => $fact])@if ($fact->label !== null)</div>@elseif (!$loop->last && $fact->items === null), @endif @endforeach{{ $value->shownNote() }}</div>@endif
</div>
