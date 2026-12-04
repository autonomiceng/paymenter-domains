@use('Paymenter\Extensions\Servers\Domains\Money\Display', 'MoneyDisplay')
@if ($prices)
@php
    // Compact only consecutive missing terms. Each evidenced total keeps its own row.
    // The first missing row says why and when prices update; later missing rows say only Missing.
    $groups=[];
    foreach($prices as $price){
        $missing=($price['current']===null&&$price['cost']===null);
        $last=array_key_last($groups);
        if($missing&&$last!==null&&$groups[$last]['missing']&&$groups[$last]['end']+1===$price['term']){$groups[$last]['end']=$price['term'];}
        else{$groups[]=['start'=>$price['term'],'end'=>$price['term'],'missing'=>$missing,'price'=>$price];}
    }
    $firstMissing=collect($groups)->search(fn ($g) => $g['missing']);
@endphp
<div class="domains-sec"><h3 class="domains-h3">Registration</h3><dl class="domains-card">
@foreach ($groups as $group)
@php $price=$group['price']; @endphp
<div><dt>{{ $group['start'] }}{{ $group['end']!==$group['start'] ? ' to '.$group['end'] : '' }} {{ $group['end']===1 ? 'year' : 'years' }}</dt><dd>
@if ($group['missing']){{ \Paymenter\Extensions\Servers\Domains\Presentation\Missing::html($loop->index === $firstMissing ? 'No saved registrar total for these terms.' : null) }}@if ($loop->index === $firstMissing)<span class="domains-sub">{{ \Paymenter\Extensions\Servers\Domains\Admin\Support\TldFacts::refreshText($refresh ?? []) }}</span>@endif
@else<strong>Customer total {{ $price['current']===null ? 'Missing' : MoneyDisplay::usd($price['current']) }}</strong><span class="domains-sub">Registrar cost {{ $price['cost']===null ? 'Missing' : MoneyDisplay::usd(MoneyDisplay::rounded((float)$price['cost'], grouped: false)) }}.@if (!$price['synced'] && $price['cost']!==null) Out of date.@endif</span>@endif
</dd></div>
@endforeach
</dl></div>
@endif
