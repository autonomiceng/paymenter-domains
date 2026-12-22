{{-- MIT, Copyright (c) 2026 Autonomic Engineering. Every term's saving; the script shows the chosen one's. --}}
@foreach ($facts?->years() ?? [] as $choice)
    @if ($saving = $facts->savingPercent($choice))<span data-term-saving="{{ $choice }}" @if ($choice !== $term) hidden @endif>@include('domains::storefront.saving')</span>@endif
@endforeach
