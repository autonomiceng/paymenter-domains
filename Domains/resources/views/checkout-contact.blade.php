@php
    use Paymenter\Extensions\Servers\Domains\Services\{CartAdmission, CartCheckoutRefresh, ContactDetails, ContactValidation};
    $tlds = app(CartAdmission::class)->contactTlds();
    $owner = auth()->user();
@endphp
@if ($tlds && $owner)
@php
    $contacts = ContactDetails::collect($owner);
    $values = $contacts['registrant'];
    $values['phone'] = ContactDetails::phoneField($values['phone'], $values['country']);
    $registrars = array_unique(array_column($tlds, 'registrar_key'));
    $stateRequired = in_array('namesilo', $registrars, true);
    $limits = ContactDetails::limits($stateRequired ? 'namesilo' : 'enom');
    $ready = true;
    try {
        foreach ($registrars as $registrar) { ContactDetails::validate($registrar, $contacts); }
    } catch (ContactValidation) { $ready = false; }
    $selection = ['contact' => $values, 'save_account' => false];
@endphp
<section class="domains" wire:key="domains-order-contact">
@include('domains::partials.styles')
<div class="domains-panel"><div class="domains-panel__h"><h2 class="domains-h2">Domain contact details</h2></div><div class="domains-panel__b domains-order-contact">
<p>Used for every contact on these domains.</p>
<form method="POST" id="domains-checkout-contact" novalidate x-data="{
    applied: {{ Js::from($selection) }}, draft: null, ready: {{ Js::from($ready) }}, editing: {{ Js::from(!$ready) }}, checking: false,
    init() { this.resetDraft(); },
    resetDraft() {
        this.draft = { contact: { ...this.applied.contact }, save_account: this.applied.save_account };
        this.$nextTick(() => window.domainsPhone?.reset(this.$root));
    },
    get dirty() { return JSON.stringify(this.draft) !== JSON.stringify(this.applied); },
    async focusShown(pick) {
        // x-show reveals on the next animation frame, or a timer in a background tab; focusing earlier loses focus.
        await this.$nextTick();
        const el = pick();
        if (!el.getClientRects().length) await new Promise(done => (document.visibilityState === 'visible' ? requestAnimationFrame : setTimeout)(done));
        el.focus();
    },
    async edit() {
        this.editing = true;
        await this.focusShown(() => this.$root.querySelector('[aria-invalid=true]') || this.$root.elements['contact[first_name]']);
    },
    async finish(keep) {
        if (keep) {
            if (this.checking || (this.ready && !this.dirty) || !this.$root.reportValidity()) return;
            // The same check checkout runs, nothing saved. Its field refusals belong to the draft, so a reset clears them.
            // Only the checked copy is applied.
            const checked = { contact: { ...this.draft.contact }, save_account: this.draft.save_account };
            this.checking = true;
            let answer = [];
            try { answer = await this.$wire.call({{ Js::from(CartCheckoutRefresh::CHECK_CONTACT) }}, checked); } finally { this.checking = false; }
            if (answer !== true && typeof answer !== 'string') {
                window.domainsPhone?.refuse(this.$root, answer || []);
                await this.focusShown(() => this.$root.querySelector('[aria-invalid=true]') || this.$refs.apply);
                return;
            }
            // The summary shows the phone as checkout will save it.
            if (typeof answer === 'string') checked.contact.phone = answer;
            this.applied = checked;
            this.ready = true;
        }
        this.resetDraft();
        this.editing = false;
        await this.focusShown(() => this.$refs.change);
    },
    async submit() {
        if (!this.ready || this.dirty) {
            if (this.$root.reportValidity()) this.$refs.apply.focus();
            return;
        }
        this.editing = false;
        await this.$wire.checkout({ contact: { ...this.applied.contact }, save_account: this.applied.save_account });
        await this.$nextTick();
        if (this.$root.querySelector('[aria-invalid=true]')) this.edit();
    }
}" x-on:submit.prevent="submit()">
@csrf
<div class="domains-contact-summary" x-show="!editing" x-cloak>
<address>
    <strong x-text="[applied.contact.first_name, applied.contact.last_name].join(' ')"></strong>
    <span x-show="applied.contact.organization_name && applied.contact.organization_name.toLowerCase() !== [applied.contact.first_name, applied.contact.last_name].join(' ').toLowerCase()" x-text="applied.contact.organization_name"></span>
    <span x-text="[applied.contact.address1, applied.contact.address2].filter(Boolean).join(', ')"></span>
    <span x-text="[applied.contact.city, applied.contact.state_province, applied.contact.postal_code, applied.contact.country].filter(Boolean).join(' ')"></span>
    <span x-text="applied.contact.phone"></span>
    <span x-text="applied.contact.email_address"></span>
</address>
<button type="button" class="domains-linkbtn domains-a" x-ref="change" x-on:click="edit()">Change<span class="domains-sr"> domain contact details</span></button>
</div>
<fieldset class="domains-contact-edit" x-show="editing" x-bind:disabled="checking" x-bind:aria-busy="checking" @if ($ready) x-cloak @endif>
@include('domains::partials.contact', ['prefix'=>'contact', 'idPrefix'=>'order-contact', 'modelPrefix'=>'draft.contact'])
@include('domains::partials.contact-save-account', ['accountModel'=>'draft.save_account'])
<div class="domains-contact-actions">
    <button type="button" class="domains-btn domains-btn--primary" id="domains-contact-use" x-ref="apply" x-bind:aria-disabled="ready && !dirty" x-on:click="finish(true)">Apply<span class="domains-sr"> domain contact details</span></button>
    <button type="button" class="domains-btn domains-btn--secondary" x-show="ready" x-on:click="finish(false)">Cancel<span class="domains-sr"> changes to domain contact details</span></button>
</div>
</fieldset>
</form></div></div></section>
@endif
