{{-- A "?" button next to a title. Opens on hover, focus, click or tap; Esc closes it. Without JS it opens on hover and focus. A class, not [hidden], hides the text: the theme forces [hidden] off.
     $helpText replaces the help page summary and its Learn more link. A summary that is the whole answer has no link (OwnerHelp::WHOLE). --}}
@php($anchor = isset($helpText) ? null : \Paymenter\Extensions\Servers\Domains\Presentation\OwnerHelp::SECTIONS[$id])
<span class="domains-help" data-help>
<button type="button" class="domains-help-btn" aria-expanded="false" aria-controls="help-{{ $id }}" aria-label="About {{ $label }}">?</button>
<span id="help-{{ $id }}" class="domains-help-pop">@isset($helpText){{ $helpText }}@else{{ \Paymenter\Extensions\Servers\Domains\Presentation\OwnerHelp::SUMMARIES[$anchor] }}@if (!in_array($anchor, \Paymenter\Extensions\Servers\Domains\Presentation\OwnerHelp::WHOLE, true)) <a class="domains-a" href="{{ route('domains.help') }}#{{ $anchor }}">Learn more<span class="domains-sr"> about {{ $label }}</span></a>@endif @endisset</span>
</span>
