{{-- MIT, Copyright (c) 2026 Autonomic Engineering. --}}
@php
    $counts = \Paymenter\Extensions\Servers\Domains\Catalogue\Staff\SalesSetupReview::summary($page->review['rows'] ?? []);
    $labels = [
        'selling' => 'Starts or stays for sale',
        'checking' => 'Checking first',
        'paused' => 'Saves, requests off',
        'sales_off' => 'Saves, New sales off',
        'ready' => 'Ready to save',
        'unchanged' => 'Unchanged',
        'blocked' => 'Refused',
    ];
@endphp
<div class="fi-prose" role="status">
    <dl class="domains-card">
        @foreach ($labels as $kind => $label)
            @if ($counts[$kind] > 0)
                <div><dt>{{ $label }}</dt><dd>{{ $counts[$kind] }}</dd></div>
            @endif
        @endforeach
    </dl>
    @if (\Paymenter\Extensions\Servers\Domains\Catalogue\Staff\SalesSetupReview::saves($page->review['rows'] ?? []) === 0)<p>Nothing to save.</p>@endif
</div>
