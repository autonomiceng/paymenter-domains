{{-- Enom 444f31c DNSSEC layout and copy; MIT, Copyright (c) 2026 Autonomic Engineering. --}}
@php $draft = ($section['retry']['action'] ?? '') === 'ds_add' ? $section['retry']['values']['ds'] : []; $taken = static fn (string $field, array $labels) => array_intersect_key($labels, array_flip($section['types'][$field])); @endphp
@foreach ($section['records'] ?? [] as $index => $ds)
<div class="domains-record-card">
<p><strong>Key tag {{ $ds['key_tag'] }}</strong>, algorithm {{ $ds['algorithm'] }}, digest type {{ $ds['digest_type'] }}</p>
<p class="domains-record-value" tabindex="0" @if ($loop->first && isset($section['actions']['ds_add'])) autofocus @endif>{{ $ds['digest'] }}</p>
@if (isset($section['actions']['ds_delete']))
<form method="POST" action="{{ $section['actions']['ds_delete'] }}" class="domains-owner-form" data-confirm>
@include('domains::partials.form-key', ['action'=>'ds_delete'])
@foreach ($ds as $field => $value)<input type="hidden" name="ds[{{ $field }}]" value="{{ $value }}">@endforeach
<button type="submit" class="domains-btn domains-btn--secondary">Remove</button>
@include('domains::management.owner-confirm', ['id'=>'ds-'.$index, 'open'=>($section['retry']['action'] ?? '') === 'ds_delete' && ($section['retry']['confirm'] ?? false) && ($section['retry']['values']['ds']['digest'] ?? '') === (string) $ds['digest'] && ($section['retry']['values']['ds']['key_tag'] ?? '') === (string) $ds['key_tag'], 'cancel'=>$domain->actions['show'].'?edit=ds#edit-ds', 'title'=>'Remove DS record?', 'button'=>'Remove',
    'facts'=>[['label'=>'Key tag','value'=>(string) $ds['key_tag']], ['label'=>'Digest','value'=>$ds['digest']]],
    'risk'=>'Removing the wrong DS record can make '.$domain->name.' unreachable.'])
</form>
@endif
</div>
@endforeach
@if (isset($section['actions']['ds_add']))
<form method="POST" action="{{ $section['actions']['ds_add'] }}" class="domains-owner-form">
@include('domains::partials.form-key', ['action'=>'ds_add'])
<div class="domains-fields">
@foreach (['key_tag'=>'Key tag','algorithm'=>'Algorithm','digest_type'=>'Digest type','digest'=>'Digest'] as $field=>$label)
@include('domains::management.record-field', ['key'=>'ds.'.$field, 'id'=>'ds-'.$field, 'name'=>'ds['.$field.']', 'label'=>$label, 'current'=>$draft[$field] ?? '', 'showError'=>($section['retry']['action'] ?? 'ds_add') === 'ds_add', 'required'=>true, 'autofocus'=>$field === 'key_tag' && empty($section['records']), 'type'=>$field==='key_tag'?'number':'text', 'limit'=>$field==='digest'?96:5, 'options'=>match($field){'algorithm'=>$taken('algorithm',[13=>'ECDSA P-256/SHA-256 (13)',8=>'RSA/SHA-256 (8)',15=>'Ed25519 (15)',14=>'ECDSA P-384/SHA-384 (14)',16=>'Ed448 (16)',10=>'RSA/SHA-512 (10)',7=>'RSA/SHA-1 NSEC3 (7)',5=>'RSA/SHA-1 (5)',3=>'DSA/SHA-1 (3)',12=>'GOST (12)']),'digest_type'=>$taken('digest_type',[2=>'SHA-256 (2)',4=>'SHA-384 (4)',1=>'SHA-1 (1)']),default=>null}])
@endforeach
</div>
@include('domains::management.edit-buttons', ['open' => $editOpen ?? false, 'cancel' => $domain->actions['show'], 'label' => 'Add DS record'])</form>
@endif
