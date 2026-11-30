{{-- MIT, Copyright (c) 2026 Autonomic Engineering. --}}
@php($desk ??= \Paymenter\Extensions\Servers\Domains\Presentation\Missing::supportUrl())
@if ($desk)<a class="{{ $class ?? 'domains-a' }}" href="{{ $desk }}">{{ !config('settings.tickets_disabled', false) && \Illuminate\Support\Facades\Route::has('tickets.create') ? 'Open a transfer ticket' : 'Contact support' }}</a>@endif
