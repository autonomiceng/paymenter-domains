{{-- A moment in time (last checked, request time). The script shows it in the viewer's time zone. The server text is the fallback without script: the site's staff zone, named (StaffTime). --}}
@php
    $instant = null;
    try { $instant = $at instanceof \DateTimeInterface ? \Carbon\CarbonImmutable::instance($at) : (is_string($at) && $at !== '' ? \Carbon\CarbonImmutable::parse($at) : null); } catch (\Throwable) {}
@endphp
@if ($instant && ($dateOnly ?? false))
@php($day = \Paymenter\Extensions\Servers\Domains\Presentation\Fact::date($instant, \Paymenter\Extensions\Servers\Domains\Presentation\Reader::Customer))
<time datetime="{{ $day->datetime }}">{{ $day->text }}</time>{{ $suffix ?? '' }}
@elseif ($instant)
@php($init = config('domains.moment_init') ?? "const date = new Date(\$el.dateTime); if (!isNaN(date)) \$el.textContent = new Intl.DateTimeFormat(undefined, {year: 'numeric', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit', timeZoneName: 'short'}).format(date)")
@if ($compact ?? false)
@php($init = "const date = new Date(\$el.dateTime); if (!isNaN(date)) { \$el.title = \$el.textContent; \$el.textContent = new Intl.DateTimeFormat(undefined, {month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit'}).format(date); }")
@endif
<time datetime="{{ $instant->toIso8601String() }}" data-domains-time="{{ $style ?? 'full' }}" wire:ignore wire:key="moment-{{ $instant->timestamp }}" x-data x-init="{{ $init }}">{{ \Paymenter\Extensions\Servers\Domains\Presentation\StaffTime::at($instant->getTimestamp()) }}</time>{{ $suffix ?? '' }}@else{{ $fallback ?? 'Never' }}{{ $suffix ?? '' }}@endif
