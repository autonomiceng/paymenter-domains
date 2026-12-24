@php($wrong ??= $errors->has('nameservers'))
<label for="{{ $id }}" class="domains-label">{{ $fieldLabel ?? 'Nameservers, one per line' }}</label>
{{-- Tall enough for every saved name plus a blank line, so none is cut off. --}}
<textarea id="{{ $id }}" name="nameservers" rows="{{ max(4, min(13, count(preg_split('/\R/', trim((string) ($value ?? '')), -1, PREG_SPLIT_NO_EMPTY)) + 1)) }}" maxlength="{{ $max * 255 }}" class="domains-input" data-missing="Enter at least two nameservers." @required($required) @if ($autofocus ?? false) autofocus @endif spellcheck="false" autocapitalize="none" @isset($placeholder) placeholder="{{ $placeholder }}" @endisset aria-describedby="{{ $id }}-hint{{ $wrong ? ' '.$id.'-error' : '' }}" @if ($wrong) aria-invalid="true" @endif>{{ ($useOld ?? false) && is_string(old('nameservers')) ? old('nameservers') : ($value ?? '') }}</textarea>
<p id="{{ $id }}-hint" class="domains-hint">{{ $hint }}</p>
@includeWhen($wrong, 'domains::partials.nameservers-error')
