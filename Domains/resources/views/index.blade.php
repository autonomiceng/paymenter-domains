@component('layouts.app', ['title' => 'Domains', 'sidebar' => true])
@php
    $search=$search??''; $filter=$filter??''; $sort=$sort??''; $perPage=$perPage??25; $filterCounts=$filterCounts??[''=>$domains->total()];
    $blank??=!array_sum($filterCounts); $params=array_filter(['q'=>$search,'status'=>$filter,'sort'=>$sort,'per_page'=>$perPage===25?null:$perPage],fn($v)=>$v!==null&&$v!=='');
    $url=fn($changes)=>route('domains.domains.index',array_filter([...$params,...$changes],fn($v)=>$v!==null&&$v!==''));
    $order=fn($key)=>$sort===$key?'ascending':($sort==='-'.$key?'descending':'none');
    $sorted=fn($key)=>$url(['sort'=>$sort===$key?'-'.$key:$key,'page'=>null]);
    $row=\Paymenter\Extensions\Servers\Domains\Presentation\DomainListRow::class;
    $noMatch=$search!==''?'No results.':($filter===''?'No current domains.':'No domains match this filter.');
    $tabs=$row::tabs($filterCounts,$filter,fn($status)=>$url(['status'=>$status,'page'=>null]));
@endphp
<div class="container mt-14"><div class="domains">
@include('domains::partials.styles')
<x-domains::customer.head title="Domains">
<x-slot:actions>@if (!$blank && ($transfersOffered ?? false))<a class="domains-btn domains-btn--secondary" href="{{ route('domains.domains.transfer') }}">Transfer a domain</a>@endif @if (!$blank)<a class="domains-btn domains-btn--primary" href="{{ route('domains.domains.search') }}">Register a domain</a>@endif</x-slot:actions>
</x-domains::customer.head>
@include('domains::partials.notices')
@if ($blank)
<x-domains::customer.table label="Your domains"><x-domains::customer.list-empty text="No domains yet."><a class="domains-a" href="{{ route('domains.domains.search') }}">Register a domain</a>@if ($transfersOffered ?? false) or <a class="domains-a" href="{{ route('domains.domains.transfer') }}">transfer one you own</a>@endif</x-domains::customer.list-empty></x-domains::customer.table>
@else
<x-domains::customer.table label="Your domains">
<x-slot:toolbar><x-domains::customer.tabs label="Filter by status" :tabs="$tabs" />
<form method="GET" action="{{ route('domains.domains.index') }}" class="domains-filter" role="search">@foreach (array_diff_key($params,['q'=>1]) as $name=>$v)<input type="hidden" name="{{ $name }}" value="{{ $v }}">@endforeach
<label for="domains-q" class="domains-sr">Search your domains</label><svg viewBox="0 0 16 16" aria-hidden="true"><circle cx="7" cy="7" r="4.5"/><path d="m10.5 10.5 3 3"/></svg><input id="domains-q" class="domains-input" type="search" name="q" value="{{ $search }}" placeholder="Search domains" maxlength="253" autocomplete="off"></form></x-slot:toolbar>
@php $cells=array_map($row::cells(...),$domains->items()); $shows=$row::columns($cells); $arrows=new \Illuminate\Support\HtmlString('<svg viewBox="0 0 12 16" aria-hidden="true"><path class="up" d="M3 6.5 6 3.5l3 3"/><path class="down" d="M3 9.5l3 3 3-3"/></svg>'); @endphp
<div class="domains-tablewrap"><table class="domains-tbl domains-stackable domains-list"><thead><tr><th scope="col" aria-sort="{{ $order('name') }}"><a href="{{ $sorted('name') }}">Domain{{ $arrows }}</a></th><th scope="col">Status</th>@if ($shows['expires'])<th scope="col" aria-sort="{{ $order('expiry') }}"><a href="{{ $sorted('expiry') }}">{{ $row::expiresHead($cells) }}{{ $arrows }}</a></th>@endif @if ($shows['renew'])<th scope="col">Auto-renew</th>@endif</tr></thead><tbody>
@if ($domains->isEmpty())
<tr><td colspan="4" class="domains-list-none"><x-domains::customer.list-empty :text="$noMatch">
@if ($search!=='')<a class="domains-a" href="{{ $url(['q'=>null]) }}">Clear search</a>
@elseif ($filter==='')<a class="domains-a" href="{{ $url(['status'=>'inactive']) }}">Show ended domains</a>
@else<a class="domains-a" href="{{ $url(['status'=>null]) }}">Show current domains</a>@endif
</x-domains::customer.list-empty></td></tr>
@endif
@foreach ($domains as $i => $domain)
@php $c=$cells[$i]; @endphp
<tr class="domains-linkrow"><td class="domains-name-cell"><a class="domains-domain domains-row-link domains-wrap" href="{{ $domain->urls['detail'] }}">{{ $domain->name }}</a>{{ \Paymenter\Extensions\Servers\Domains\Support\DemoData::label($domain->demo, $domain->testEnvironment, store: $storeMode ?? false) }}</td>
<td class="domains-cell-wide" data-label="Status">{{ $c['status'] }}
@if ($c['payment'])<span class="domains-list-pay"><span class="domains-list-due">{{ $c['payment']['amount'] }}</span> <a class="domains-btn domains-btn--primary domains-btn--sm" href="{{ $c['payment']['url'] }}">{{ $c['payment']['label'] }}</a></span>@endif</td>
@if ($shows['expires'])<td class="domains-cell-wide" data-label="{{ $c['expiresLabel'] }}" data-domains-key="expiry">@if ($c['expires']){{ $c['expires'] }}@elseif ($c['expiresText'] !== null)<span class="domains-cell-main">{{ $c['expiresText'] }}</span>@endif{{-- No space here: an empty cell stays empty, so a phone card leaves it out. --}}@if (is_array($c['fix']) && ($c['fix']['url'] ?? null)) <a class="{{ ($c['fix']['button'] ?? false) ? 'domains-btn domains-btn--primary domains-btn--sm' : 'domains-a' }}" href="{{ $c['fix']['url'] }}">{{ $c['fix']['label'] }}</a>@elseif (is_array($c['fix']) && ($c['fix']['label'] ?? null)) <span class="domains-cell-sub">{{ $c['fix']['label'] }}</span>@endif</td>@endif
@if ($shows['renew'])<td class="domains-cell-wide" data-label="Auto-renew">@if ($c['renew']){{ $c['renew'] }}@if ($c['renewFix']['url'] ?? null) <a class="domains-a" href="{{ $c['renewFix']['url'] }}">{{ $c['renewFix']['label'] }}</a>@endif @endif
@if ($c['invoice']) <span class="domains-cell-sub">{{ \Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::PAID_LABEL }}:</span>{{ $c['invoice'] }}
@elseif ($c['renewAt']) <span class="domains-cell-sub">{{ $c['renewAt']['note'] }} @include('domains::partials.moment', ['at' => $c['renewAt']['at']]).</span>@endif</td>@endif</tr>
@endforeach
</tbody></table></div>
@if (!$domains->isEmpty() && $domains->total() > 25)<x-domains::customer.pager :page="$domains" :per-page="$perPage" :hidden="array_diff_key($params, ['per_page' => 1])" :action="route('domains.domains.index')" />@endif
</x-domains::customer.table>
@endif
@include('domains::partials.client-script')
</div></div>
@endcomponent
