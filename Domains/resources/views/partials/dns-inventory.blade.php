@php
$inventory ??= \Paymenter\Extensions\Servers\Domains\Presentation\RecordFamilies::dnsInventory($section);
$reportsTtl ??= collect($inventory)->contains(fn ($record) => isset($record['ttl']));
$readOnly=static fn(array $record)=>$record['type']==='CAA' || (isset($section['types']) && !in_array($record['type'], $section['types'], true)) || empty($section['actions']);
// A column every row would fill with the same word says nothing: a row says Read-only only when some rows can be edited and some can't,
// and TTL shows only when the registrar reported one. The note below says the rest once.
$mixed=count(array_filter($inventory,$readOnly))>0 && count(array_filter($inventory,$readOnly))<count($inventory);
@endphp
@if ($inventory)
@if ($section['caa_at'] ?? null)<p class="domains-hint">@unless ($recordFamilies['caa_shared'] ?? false)Last confirmed CAA: @include('domains::partials.moment', ['at'=>$section['caa_at'], 'dateOnly' => true]). @endunless The CAA records are historical.</p>@endif
<div class="domains-tablewrap" tabindex="0" role="region" aria-label="DNS records"><table class="domains-tbl domains-dns-inventory"><thead><tr><th>Host</th><th>Type</th><th>Value</th>@if ($reportsTtl)<th>TTL</th>@endif</tr></thead><tbody>
{{-- Editable rows are the form above; in a mixed list only a read-only row says so, under its value (no Access column). --}}
@foreach ($inventory as $record)
<tr @if ($readOnly($record)) data-read-only @endif>
    <td data-label="Host" class="domains-mono"><span>{!! str_replace('.', '.<wbr>', e($record['name'] ?? '@')) !!}</span></td>
    <td data-label="Type">{{ $record['type'] }}</td>
    <td data-label="Value" class="domains-cell-wide domains-mono"><span>@if ($record['type'] === 'TXT')<span class="domains-dns-txt">{{ $record['address'] }}</span>@else{!! str_replace(['.', ':'], ['.<wbr>', ':<wbr>'], e($record['address'])) !!}@endif
        @if ($record['type']==='MX' && isset($record['mx_pref']) && $readOnly($record))<span class="domains-sub">MX priority {{ $record['mx_pref'] }}</span>@endif
        @if ($mixed && $readOnly($record))<span class="domains-sub">Read-only</span>@endif</span></td>
    @if ($reportsTtl)<td data-label="TTL" class="domains-nowrap">{{ $record['ttl'] ?? 'Not reported' }}</td>@endif
</tr>
@endforeach
</tbody></table></div>
@if (empty($section['unavailable']) && array_filter($inventory, $readOnly))
<p class="domains-hint">@unless ($mixed)Read from the registrar. @endunless@include('domains::partials.contact-support', ['before' => 'To change '.($mixed ? 'one' : 'a record').', ', 'supportLabel' => 'contact support', 'after' => '.'])</p>
@endif
@if (empty($section['unavailable']) && !empty($section['caa']))<p class="domains-hint">Saving other DNS records keeps CAA values and TTL unchanged.</p>@endif
@endif
