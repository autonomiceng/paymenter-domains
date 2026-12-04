{{-- A calendar date (expiry, due date). Shown as stored: no time-zone conversion. --}}
@use('Paymenter\Extensions\Servers\Domains\Presentation\StaffTime')
@php($calendar = StaffTime::calendarDay($date instanceof \DateTimeInterface || (is_string($date) && preg_match('/\A\d{4}-\d{2}-\d{2}/', $date)) ? $date : null))
@if ($calendar)<time datetime="{{ $calendar->format('Y-m-d') }}">{{ StaffTime::day($calendar) }}</time>@else{{ $fallback ?? 'Not set' }}@endif
