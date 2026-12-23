@php $error = ($showError ?? true) ? $errors->first($key) : '';  @endphp
<div data-field @isset($width) style="--w: {{ $width }}" @endisset @class(['domains-dns-half' => $half ?? false])>
<label class="domains-label" for="{{ $id }}">{{ $label }}@if ($labelSuffix ?? '')<span class="domains-sr">{{ $labelSuffix }}</span>@endif</label>
@if ($suffix ?? '')<div class="domains-suffixed">@endif
@include('domains::partials.input', ['auto'=>'off', 'description'=>implode(' ',array_filter([$hintId ?? '',$error?$id.'-error':''])), 'invalid'=>(bool)$error, 'placeholder'=>null, 'machine'=>true])
@if ($suffix ?? '')<span>{{ $suffix }}</span></div>@endif
@if ($hint ?? '')<p id="{{ $hintId }}" class="domains-hint">{{ $hint }}</p>@endif
@if ($error)<p id="{{ $id }}-error" class="domains-error">{{ $error }}</p>@endif
</div>
