@if ($saved = \Paymenter\Extensions\Servers\Domains\Presentation\TransferNotice::saved($domain->transfer))<x-domains::customer.notice tone="ok">{{ $saved }}</x-domains::customer.notice>@endif
@if ($domain->transfer['open'])
<p>Your current registrar gives you the auth code (also called EPP code).</p>
@if (!$domain->transfer['paid'] && !$domain->transfer['received'])<p>The transfer starts after the invoice is paid.</p>@endif
<form method="POST" action="{{ $domain->actions['codeSave'] }}" autocomplete="off" class="domains-owner-form">
@include('domains::partials.form-key', ['action' => 'code'])
<label for="transfer-code-input" class="domains-label">Auth code</label>
<div class="domains-secret" x-data="{ shown: false }"><input id="transfer-code-input" name="transfer_code" class="domains-input" type="password" x-bind:type="shown ? 'text' : 'password'" required maxlength="512" autocomplete="one-time-code" autocapitalize="none" spellcheck="false" aria-describedby="transfer-code-hint{{ $errors->has('transfer_code') ? ' transfer-code-error' : '' }}" @if ($errors->has('transfer_code')) aria-invalid="true" @endif>
<button type="button" aria-label="Show auth code" aria-controls="transfer-code-input" x-bind:aria-pressed="shown.toString()" x-on:click="shown = !shown"><span x-show="!shown"><x-ri-eye-line class="domains-i" aria-hidden="true" /></span><span x-cloak x-show="shown"><x-ri-eye-off-line class="domains-i" aria-hidden="true" /></span></button></div>
<p id="transfer-code-hint" class="domains-hint">Paste it exactly as given. Codes are case-sensitive.</p>
@error('transfer_code')<p id="transfer-code-error" class="domains-error" role="alert">{{ $message }}</p>@enderror
<button type="submit" class="domains-btn domains-btn--primary">Save</button></form>
@if ($domain->transfer['deadline'])<p>You can enter or change the auth code until {{ $domain->transfer['deadline'] }} or until we send the transfer, whichever comes first.</p>@endif
@else
@if ($domain->transfer['notice'] ?? null)<p>{{ $domain->transfer['notice']['title'] }} {{ $domain->transfer['notice']['body'] }}</p>
@elseif ($domain->transfer['phase'] === 'pending')<p>Your current registrar may email the domain owner to approve the transfer. Most transfers finish within 5 to 7 days.</p>
@elseif ($domain->transfer['phase'] === 'review')<p>We’re checking your transfer. You don’t need to do anything.</p>
@elseif ($domain->transfer['phase'] === 'setup_review')<p>Your updated details are awaiting review by our team. @include('domains::partials.contact-support', ['before' => 'Questions? ', 'after' => '.'])</p>
@elseif ($domain->transfer['phase'] === 'cutoff' && $domain->setup['contacts'])<p>Your saved auth code stays in place. The deadline has passed, so this transfer is on hold. Our team will review any updated details.</p>
@elseif ($domain->transfer['phase'] === 'cutoff')<p>The time to enter or change this auth code has passed. @include('domains::partials.contact-support', ['after' => ' and we’ll sort it out.'])</p>
@elseif ($domain->transfer['phase'] === 'payment')<p>We couldn’t confirm the payment date for this transfer. @include('domains::partials.contact-support', ['after' => ' and we’ll sort it out.'])</p>
@else<p>Your transfer is on hold. @include('domains::partials.contact-support', ['after' => ' and we’ll sort it out.'])</p>@endif
@endif
@if ($domain->transfer['unchecked'])<dl class="domains-facts"><div><dt>Expires</dt><dd>{{ \Paymenter\Extensions\Servers\Domains\Presentation\DomainListRow::AFTER['transfer'] }}</dd></div></dl>@endif

@if ($domain->setup['contacts'])
<section class="domains-section">@include('domains::partials.registration-setup')</section>
@endif
