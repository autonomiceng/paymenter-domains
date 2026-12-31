{{-- Confirm step for actions that can take a site offline or move the domain. Script opens it as a modal; without script the server renders it open after the first submit. Without a button it only explains. --}}
@php($confirmId = 'confirm-'.$id)
<dialog class="domains-confirm" id="{{ $confirmId }}" aria-labelledby="{{ $confirmId }}-title" @if ($risk) aria-describedby="{{ $confirmId }}-risk" @endif data-confirm-dialog @if ($open ?? false) open @endif>
<h3 id="{{ $confirmId }}-title" class="domains-h3">{{ $title }}</h3>
{{-- Customers never see a registrar's name, so a caller's registrar is not shown here. --}}
@if ($facts ?? [])
<dl class="domains-confirm__facts">
@foreach ($facts as $fact)
<div @if (isset($fact['slot'])) data-confirm-row="{{ $fact['slot'] }}" @endif @if (!$fact['value']) hidden @endif><dt>{{ $fact['label'] }}</dt><dd @if (isset($fact['slot'])) data-confirm-slot="{{ $fact['slot'] }}" @endif>@foreach ((array) $fact['value'] as $line)<span class="domains-record-value">{{ $line }}</span>@endforeach</dd></div>
@endforeach
</dl>
@endif
@if ($risk)<p id="{{ $confirmId }}-risk">{{ $risk }}</p>@endif
@isset($confirmEmail)
<label class="domains-label" for="contact-email">{{ $confirmEmail }}</label>
<input class="domains-input" type="email" name="contact_email" id="contact-email" required maxlength="254" autocomplete="off">
@endisset
@php($dismiss = $dismiss ?? ($button === null ? 'Close' : 'Cancel'))
<div class="domains-buttons">
@if ($open ?? false)<a class="domains-btn domains-btn--secondary" href="{{ $cancel }}">{{ $dismiss }}</a>@else<button type="button" class="domains-btn domains-btn--secondary" data-confirm-cancel>{{ $dismiss }}</button>@endif
@if ($button !== null)
<button type="submit" name="confirmed" value="1" class="domains-btn domains-btn--{{ $tone ?? 'danger' }}">{{ $button }}</button>
@endif
</div>
</dialog>
