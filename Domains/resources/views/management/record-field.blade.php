@php $error = ($showError ?? true) ? $errors->first($key) : ''; $description = implode(' ', array_filter([$hintId ?? '', $error && !($tags ?? null) ? $id.'-error' : ''])); @endphp
<div data-field @isset($width) style="--w: {{ $width }}" @endisset @class(['domains-dns-half' => $half ?? false, 'domains-dns-third' => $third ?? false])>
<label class="domains-label" for="{{ $id }}">{{ $label }}@if ($labelSuffix ?? '')<span class="domains-sr">{{ $labelSuffix }}</span>@endif</label>
{{-- A long text shows whole: the script grows its box, and the save drops any line break. --}}
@if ($grow ?? false)<textarea id="{{ $id }}" name="{{ $name }}" rows="1" maxlength="{{ $limit }}" class="domains-input" autocomplete="off" spellcheck="false" autocapitalize="none" data-grow @if ($autofocus ?? false) autofocus @endif @if ($error) aria-invalid="true" @endif @if ($description) aria-describedby="{{ $description }}" @endif>{{ $current ?? '' }}</textarea>
@else @include('domains::partials.input', ['auto'=>'off', 'invalid'=>(bool)$error, 'placeholder'=>null, 'machine'=>true]) @endif
{{-- The whole name a DNS record will have, as the list writes it. The script keeps it current. --}}
@isset($named)<p id="{{ $hintId }}" class="domains-hint domains-dns-name" data-dns-name="{{ $named[2] }}"><span>{{ $named[0] }}</span><span class="domains-muted">{{ $named[1] }}</span></p>@endisset
{{-- What a CAA value takes follows its tag: every hint is here, a refusal stands in for its own tag's, and the styles show the one for the chosen tag. --}}
@if ($tags ?? null)<div id="{{ $hintId }}">@foreach ($tags as $for => $text)<p @class([$error && $for === $tag ? 'domains-error' : 'domains-hint']) data-caa-hint="{{ $for }}">{{ $error && $for === $tag ? $error : $text }}</p>@endforeach</div>
@elseif ($hint ?? '')<p id="{{ $hintId }}" class="domains-hint">{{ $hint }}</p>@endif
@if ($error && !($tags ?? null))<p id="{{ $id }}-error" class="domains-error">{{ $error }}</p>@endif
</div>
