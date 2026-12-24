<label for="{{ $id }}" class="domains-label">{{ $fieldLabel ?? 'Nameservers, one per line' }}</label>
{{-- Tall enough for every saved name plus a blank line, so none is cut off. --}}
<textarea id="{{ $id }}" name="nameservers" rows="{{ max(4, min(13, count(preg_split('/\R/', trim((string) ($value ?? '')), -1, PREG_SPLIT_NO_EMPTY)) + 1)) }}" maxlength="{{ $max * 255 }}" class="domains-input" data-missing="Enter at least two nameservers." @required($required) @if ($autofocus ?? false) autofocus @endif spellcheck="false" autocapitalize="none" @isset($placeholder) placeholder="{{ $placeholder }}" @endisset aria-describedby="{{ $id }}-hint{{ $errors->has('nameservers') ? ' '.$id.'-error' : '' }}" @if ($errors->has('nameservers')) aria-invalid="true" @endif>{{ ($useOld ?? false) && is_string(old('nameservers')) ? old('nameservers') : ($value ?? '') }}</textarea>
<p id="{{ $id }}-hint" class="domains-hint">{{ $hint }}</p>
{{-- A refusal for want of a glue record links its fix, the editor at $glue. --}}
@php([$before, $add, $after] = preg_split('/(Add glue records)/', $errors->first('nameservers'), 2, PREG_SPLIT_DELIM_CAPTURE) + [1 => null, 2 => ''])
@if ($add && isset($glue))<p id="{{ $id }}-error" class="domains-error">{{ $before }}<a class="domains-a" data-dialog-open href="{{ $glue }}">{{ $add }}</a>{{ $after }}</p>
@elseif ($errors->has('nameservers'))<p id="{{ $id }}-error" class="domains-error">@include('domains::partials.ticket-text', ['text' => $errors->first('nameservers')])</p>@endif
