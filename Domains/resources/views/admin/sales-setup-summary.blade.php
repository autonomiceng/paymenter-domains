{{-- MIT, Copyright (c) 2026 Autonomic Engineering. --}}
@php
    $counts = \Paymenter\Extensions\Servers\Domains\Admin\Support\SalesSetupReview::summary($page->review['rows'] ?? []);
    $labels = [
        'selling' => 'Starts or stays for sale',
        'checking' => 'Checking first',
        'paused' => 'Saves, orders paused',
        'ready' => 'Ready to save',
        'unchanged' => 'Unchanged',
        'blocked' => 'Refused',
    ];
@endphp
<div class="fi-prose" role="status">
    @if ($page->review === [])
        <p>Review changes to see which TLDs can be saved.</p>
    @else
        <dl class="domains-card">
            @foreach ($labels as $kind => $label)
                @if ($counts[$kind] > 0)
                    <div><dt>{{ $label }}</dt><dd>{{ $counts[$kind] }}</dd></div>
                @endif
            @endforeach
        </dl>
        @if (\Paymenter\Extensions\Servers\Domains\Admin\Support\SalesSetupReview::saves($page->review['rows'] ?? []) === 0)<p>Nothing to save.</p>@endif
    @endif
</div>
