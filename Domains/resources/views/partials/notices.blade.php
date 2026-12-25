{{-- Flash and error notices for client pages. Field errors are shown beside their fields; this lists the rest. --}}
@php
    $fieldKeys = $fieldKeys ?? [];
    $general = collect($errors->getMessages())->reject(fn ($messages, $key) => collect($fieldKeys)->contains(fn ($prefix) => $key === $prefix || str_starts_with($key, $prefix.'.')))->flatten()->unique();
    $hasFieldErrors = collect($errors->keys())->contains(fn ($key) => collect($fieldKeys)->contains(fn ($prefix) => $key === $prefix || str_starts_with($key, $prefix.'.')));
@endphp
@if (session('domains_status'))
    <div class="domains-notice domains-notice--ok" role="status"><span class="domains-notice__mark domains-status domains-tone-ok" aria-hidden="true"></span><div>{{ session('domains_status') }}</div></div>
@endif
@if (session('domains_notice'))
    @if (session('domains_refused'))
    <div class="domains-notice domains-notice--err" role="alert"><span class="domains-notice__mark domains-status domains-tone-err" aria-hidden="true"></span><div>{{ session('domains_notice') }}</div></div>
    @else
    <div class="domains-notice" role="status"><span class="domains-notice__mark domains-status domains-tone-prog" aria-hidden="true"></span><div>{{ session('domains_notice') }}</div></div>
    @endif
@endif
@php $summary = ($summary ?? true) && $hasFieldErrors; @endphp
@if ($general->isNotEmpty() || $summary)
    <div class="domains-notice domains-notice--err" role="alert"><span class="domains-notice__mark domains-status domains-tone-err" aria-hidden="true"></span>
        <div>
            @foreach ($general as $message)<p>{{ $message }}</p>@endforeach
            @if ($summary)<p>{{ $general->isEmpty() ? 'Check the highlighted fields below.' : 'Also check the highlighted fields below.' }}</p>@endif
        </div>
    </div>
@endif
