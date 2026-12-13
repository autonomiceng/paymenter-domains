@php
    $staff ??= false;
    // The read time is said once above the rows; a family checked at another time keeps its own.
    $instant = static fn ($at) => $at === null ? null : (is_numeric($at) ? (int) $at : strtotime((string) $at));
    $ownTime = $family['at'] && $instant($family['at']) !== $instant($readAt ?? null);
    $retainedChecking = ($family['read_checking'] ?? false) && ($family['last_good_at'] ?? null) !== null;
    $quiet = !$staff && ($family['state'] === 'complete' || ($retainedChecking && !($family['limited'] ?? false)));
    $count = $family['count'] ?? 0;
    $unit = match ($family['kind']) { 'nameservers' => 'nameserver', 'contacts' => 'contact', 'flags' => 'setting', default => 'record' };
@endphp
<span data-record-family="{{ $family['kind'] }}">
@if ($quiet)
    @if (($asValue ?? false) && !($family['kind'] === 'glue' && ($family['hosts'] ?? [])))<span class="domains-card__v">{{ $count }} {{ $unit.($count === 1 ? '' : 's') }}</span>@endif
@elseif ($staff && $family['state'] === 'unknown')
    @if ($family['read_checking'] ?? false)
        @include('domains::partials.status-pill', ['pill'=>['label'=>'Checking','tone'=>'info']])
    @elseif (!($family['read_failed'] ?? false))
        {{-- Nobody needs to fix a record that has not been read yet: a calm word, and the note above the rows says why once. Staff see Missing only once a read failed. --}}
        <span class="domains-muted">{{ \Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::NOT_READ }}</span>
    @else
        @include('domains::partials.missing', ['cause'=>null, 'calm'=>$calm ?? false])
    @endif
@elseif (!$staff || ($family['state'] === 'unsupported' && empty($family['read_stopped'])))
    @php
        $checking = ($family['read_checking'] ?? false) || ($family['initial_read_pending'] ?? false);
        $word = match (true) {
            $family['state'] === 'unknown' => $checking ? \Paymenter\Extensions\Servers\Domains\Presentation\State::Checking : \Paymenter\Extensions\Servers\Domains\Presentation\State::NotReadYet,
            $family['value'] === \Paymenter\Extensions\Servers\Domains\Presentation\Plain::NotApplicable->label() => null,
            $family['state'] === 'unsupported' || ($family['limited'] ?? false) => \Paymenter\Extensions\Servers\Domains\Presentation\State::NotSupported,
            $checking => \Paymenter\Extensions\Servers\Domains\Presentation\State::Checking,
            (bool) ($family['read_failed'] ?? false) => \Paymenter\Extensions\Servers\Domains\Presentation\State::CouldntRead,
            default => \Paymenter\Extensions\Servers\Domains\Presentation\State::NotReadYet,
        };
    @endphp
    {{ $word === null ? \Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Value::plain(\Paymenter\Extensions\Servers\Domains\Presentation\Plain::NotApplicable) : \Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Value::state($word, $staff ? \Paymenter\Extensions\Servers\Domains\Presentation\Reader::Staff : \Paymenter\Extensions\Servers\Domains\Presentation\Reader::Customer) }}
@else
    @include('domains::partials.status-pill', ['pill'=>['label'=>$family['value'],'tone'=>match($family['state']){'complete'=>'ok','partial'=>'warn',default=>'muted'}]])
@endif
</span>
@if ($family['state'] !== 'unknown' && ((!$quiet && $family[$staff ? 'staff' : 'customer'] !== '') || $ownTime))
<span class="domains-sub">{{ $quiet ? '' : $family[$staff ? 'staff' : 'customer'] }} @if (!$staff && isset($support) && ($family['support'] ?? false))@include('domains::partials.contact-support', ['before' => $support !== '' ? $support.' ' : '', 'after' => '. '])@endif @if ($ownTime)Checked @include('domains::partials.moment',['at'=>$family['at'], 'dateOnly'=>!$staff]).@endif</span>
@endif
@if ($family['last_good_at'] && $family['state'] !== 'complete')<span class="domains-sub">Last confirmed: @include('domains::partials.moment',['at'=>$family['last_good_at'], 'dateOnly'=>!$staff])</span>@endif
