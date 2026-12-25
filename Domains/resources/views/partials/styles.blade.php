{{-- Adapted from Enom 444f31c; MIT, Copyright (c) 2026 Autonomic Engineering. --}}
{{-- One stylesheet in parts by subject (partials/styles). Their order is the cascade: a new rule goes into the part of its subject. --}}
@once
<style>
@include('domains::partials.styles.base')

@include('domains::partials.styles.pieces')

@include('domains::partials.styles.forms')

@include('domains::partials.styles.tables')

@include('domains::partials.styles.search')
@include('domains::storefront.styles')
@include('domains::partials.styles.management')

@include('domains::partials.styles.lists')
@include('domains::partials.styles.dialogs')
@include('domains::partials.styles.domain-page')
</style>
@endonce
