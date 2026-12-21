{{-- MIT, Copyright (c) 2026 Autonomic Engineering. Demo tag after an object's name; $test switches to the Test variant for registrar test-mode registrations, shown only where the item differs from the store's Test mode $store (Storefront::differs). $inline adds the shared light and dark rules where the client stylesheet is absent (staff and native pages). --}}
@use('Paymenter\Extensions\Servers\Domains\Support\DemoData')
@php($tagView = DemoData::tagView())
@if ($tagView ? !DemoData::testPayments() : (empty($test) || \Paymenter\Extensions\Servers\Domains\Storefront\Storefront::differs(true, $store ?? false)))
@php($tip = empty($test) ? DemoData::TOOLTIP : ($tagView ? DemoData::TEST_TOOLTIP : DemoData::testTooltip()))
@if ($tagView && !\Filament\Facades\Filament::isServing())
@include($tagView)
@else
<span class="domains-demo-tag{{ empty($test) ? '' : ' domains-demo-tag--test' }}" title="{{ $tip }}">{{ empty($test) ? 'Demo' : 'Test' }}<span class="domains-tag-tip"> {{ $tip }}</span></span>@if (!empty($inline))<style>@include('domains::partials.demo-tag-colors')</style>@endif
@endif
@endif
