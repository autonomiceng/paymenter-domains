{{-- MIT, Copyright (c) 2026 Autonomic Engineering. The one line under a page title (Panel\Head): the record's state with its mark, facts and one link, then a sentence for the whole page and any detail line under it. Spans only, since Filament puts it in a paragraph. --}}
@use('Paymenter\Extensions\Servers\Domains\Presentation\DomainSheet')
@php($strip = isset($items[0][0]['named']))
<span @class(['domains-panel-head-line','domains-panel-strip'=>$strip]) data-piece="head-line">
@if ($word !== null)
@if ($strip)<span class="domains-panel-head-fact">{{ DomainSheet::SLOTS['status'] }} @endif
<span class="domains-panel-st" data-domains-tone="{{ $tone->value }}" data-domains-record="{{ $record }}" data-domains-key="status">{{ $word }}</span>
@if ($strip)</span>@endif
@endif
@foreach ($items as $group) <span class="domains-panel-head-group">@foreach ($group as $item) @if (isset($item['url']))@if ($strip)<span class="domains-panel-head-fact">{{ DomainSheet::SLOTS['invoice'] }} @endif<a class="domains-panel-link" href="{{ $item['url'] }}" @if ($item['phone']) data-domains-phone @endif {{ new \Illuminate\View\ComponentAttributeBag($item['named'] ?? []) }}>{{ $item['label'] }}</a>@if ($strip)</span>@endif @elseif (isset($item['action'])){{ $item['action'] }}@else<span class="domains-panel-head-fact" {{ new \Illuminate\View\ComponentAttributeBag($item['named'] ?? []) }}>{{ $item['label'] }} @if ($item['fact'] instanceof \Paymenter\Extensions\Servers\Domains\Presentation\Plain)<span class="domains-panel-plain">{{ $item['fact']->label() }}</span>@else @if ($item['date'] ?? null)<time datetime="{{ $item['date'] }}">@endif@include('domains::components.panel.fact', ['fact' => $item['fact']])@if ($item['date'] ?? null)</time>@endif @endif</span>@endif @endforeach</span>
@endforeach
@if ($note ?? null) <span class="domains-panel-head-note">{{ $note }}</span>@endif
@if ($detail ?? null)@unless ($strip)<br>@endunless<span class="domains-panel-head-detail" data-piece="head-detail">{{ $detail }}</span>@endif</span>
