<span data-price-omission>
    @if($warning['cause'] === 'unreadable')
        <span data-omitted-tld>{{ $warning['tlds'][0] }}</span> on {{ $warning['account'] }} has prices left out: its saved settings can't be read, so Edit prices can't fix them.
        Ask your site admin to restore them from a backup.
    @elseif($warning['cause'] === 'custom_rule')
        <span data-omitted-tld>{{ $warning['tlds'][0] }}</span> on {{ $warning['account'] }} has prices left out: its custom pricing can't be read.
        Open {{ $warning['tlds'][0] }} and use Edit prices.
    @elseif($warning['cause'] === 'default_rule')
        Prices unavailable for @foreach($warning['tlds'] as $tld)<span data-omitted-tld>{{ $tld }}</span>{{ $loop->last ? '.' : ', ' }}@endforeach
    @else
        The card fee can't be read, so prices are left out for: @foreach($warning['tlds'] as $tld)<span data-omitted-tld>{{ $tld }}</span>{{ $loop->last ? '.' : ', ' }}@endforeach
        Edit default pricing in Domains &gt; Settings.
    @endif
</span>
