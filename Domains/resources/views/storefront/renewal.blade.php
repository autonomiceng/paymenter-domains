{{-- MIT, Copyright (c) 2026 Autonomic Engineering. A registration's renewal price, only when it costs more than the first year. --}}
@php($renewal = \Paymenter\Extensions\Servers\Domains\Presentation\TermChoice::renewal($facts))
@if ($renewal !== null)<small class="domains-renewal" data-renewal>Renews at {{ $renewal }}</small>@endif
