{{-- MIT, Copyright (c) 2026 Autonomic Engineering. $text with its "open a ticket" linked. With no way to reach us set up, the "or open a ticket" goes. --}}
@php([$before, $label, $after] = preg_split('/(open a ticket)/i', $text, 2, PREG_SPLIT_DELIM_CAPTURE) + [1 => null, 2 => ''])
@if ($label && \Paymenter\Extensions\Servers\Domains\Presentation\Missing::supportUrl()){{ $before }}@include('domains::partials.contact-support', ['before' => '', 'supportLabel' => $label, 'after' => '']){{ $after }}@else{{ preg_replace('/,? or open a ticket/', '', $text) }}@endif
