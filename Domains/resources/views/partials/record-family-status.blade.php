@php
    $staff ??= false;
    $reader = $staff ? \Paymenter\Extensions\Servers\Domains\Presentation\Reader::Staff : \Paymenter\Extensions\Servers\Domains\Presentation\Reader::Customer;
    $quiet = !$staff && $family['state'] === 'complete' && !($family['read_failed'] ?? false);
@endphp
<span data-record-family="{{ $family['kind'] }}">
@if (!$quiet || (($asValue ?? false) && empty($family['hosts'])))
    {{ \Paymenter\Extensions\Servers\Domains\Presentation\RecordFamilies::value($family, $reader) }}
@endif
</span>
@if (!$staff && isset($support) && ($family['support'] ?? false) && empty($family['read_failed']))@include('domains::partials.contact-support', ['before' => $support !== '' ? $support.' ' : '', 'after' => '. '])@endif
@if (empty($family['read_failed']) && $family['state'] !== 'unknown' && $family['at'] && strtotime($family['at']) !== strtotime($readAt ?? ''))
<span class="domains-sub">Checked @include('domains::partials.moment',['at'=>$family['at'], 'dateOnly'=>!$staff])</span>
@endif
