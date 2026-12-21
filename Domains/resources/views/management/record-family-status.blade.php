@php
    $staff ??= false;
    $reader = $staff ? \Paymenter\Extensions\Servers\Domains\Presentation\Reader::Staff : \Paymenter\Extensions\Servers\Domains\Presentation\Reader::Customer;
    $quiet = !$staff && $family['state'] === 'complete' && !($family['read_failed'] ?? false);
@endphp
<span data-record-family="{{ $family['kind'] }}">
@if (!$quiet || (($asValue ?? false) && empty($family['hosts'])))
    {{ \Paymenter\Extensions\Servers\Domains\Presentation\RecordFamilies::value($family, $reader, $shownReads ?? []) }}
@endif
</span>
@if (empty($family['read_failed']) && empty($family['limited']) && $family['state'] !== 'unknown' && $family['at'] && strtotime($family['at']) !== strtotime($readAt ?? ''))
<span class="domains-sub">Checked @include('domains::partials.moment',['at'=>$family['at'], 'dateOnly'=>!$staff])</span>
@endif
