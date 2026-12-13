@php
    use Paymenter\Extensions\Servers\Domains\Support\DemoData;
    use Paymenter\Extensions\Servers\Domains\Services\{CartAdmission, CartCheckoutRefresh, ContactDetails, ContactValidation, RegistryInputs};
    $lines = app(CartAdmission::class)->contactLines();
    $owner = auth()->user();
@endphp
@if ($lines && $owner)
@php
    $contacts = ContactDetails::collect($owner);
    $values = $contacts['registrant'];
    $values['phone'] = ContactDetails::phoneField($values['phone'], $values['country']);
    $registrars = array_unique(array_column(array_column($lines, 'tld'), 'registrar_key'));
    $us = RegistryInputs::usLines($lines);
    $https = RegistryInputs::httpsLines($lines);
    $httpsEndings = array_column(array_column($https, 'tld'), 'tld');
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
<div class="domains-panel domains-order-contact">
@if ($https)
<div wire:key="domains-https" role="note" class="domains-notice domains-notice--sec">
    <div class="domains-notice__tx">
        @foreach ($https as $item => $line)
            <div class="domains-mono domains-wrap">{{ $line['name'] }}{{ DemoData::label(false, !empty($domainTips[$item])) }}</div>
        @endforeach
        <p>{{ count($https) === 1 ? 'This site needs' : 'These sites need' }} HTTPS with a valid certificate to load in browsers (HSTS preload).</p>
        @if (in_array('new', $httpsEndings, true))
            <p><a class="domains-a" target="_blank" rel="noopener noreferrer" href="https://www.registry.google/policies/registration/new/">.new rules <x-ri-external-link-line class="domains-i" aria-hidden="true" /></a> require visitors to land directly in a task or creation tool. Comply within 100 days of registration or risk losing the domain.</p>
        @endif
        @if (in_array('channel', $httpsEndings, true))
            <p><a class="domains-a" target="_blank" rel="noopener noreferrer" href="https://www.registry.google/policies/registration/channel/">.channel rules <x-ri-external-link-line class="domains-i" aria-hidden="true" /></a> allow only creators and publishers to host or link to shops or build a paying audience.</p>
        @endif
    </div>
    <a class="domains-a" href="https://web.dev/articles/enable-https" target="_blank" rel="noopener noreferrer">Set up HTTPS
        <x-ri-external-link-line class="domains-i" aria-hidden="true" />
    </a>
</div>
@endif
<h2 class="domains-panel__h domains-h2">Domain contact details</h2>
<form method="POST" id="domains-checkout-contact" novalidate x-data="{
    applied: {{ Js::from($selection) }}, draft: null, ready: {{ Js::from($ready) }}, editing: {{ Js::from(!$ready) }}, checking: false,
    us: {},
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
        await this.focusShown(() => this.$refs.editor.querySelector('[aria-invalid=true]') || this.$root.elements['contact[first_name]']);
    },
    async finish(keep) {
        if (keep) {
            if (this.checking || (this.ready && !this.dirty)) return;
            const invalid = this.$refs.editor.querySelector(':invalid');
            if (invalid) { invalid.reportValidity(); return; }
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
        const invalid = this.$root.querySelector('[data-us] select:invalid');
        if (invalid) { invalid.reportValidity(); return; }
        const payload = { contact: { ...this.applied.contact }, save_account: this.applied.save_account };
        for (const group of this.$root.querySelectorAll('[data-us]')) {
            const id = group.dataset.us;
            payload.us ??= {};
            payload.us[id] = { ...this.us[id] };
            if (!group.querySelector('[data-country]:enabled')) delete payload.us[id].country;
        }
        await this.$wire.checkout(payload);
        await this.$nextTick();
        if (this.$refs.editor.querySelector('[aria-invalid=true]')) this.edit();
        else this.$root.querySelector('[data-us] [aria-invalid=true]')?.focus();
    }
}" x-on:submit.prevent="submit()">
@csrf
<div class="domains-contact-body">
<p>Used for every contact on these domains.</p>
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
<fieldset class="domains-contact-edit" x-ref="editor" x-show="editing" x-bind:disabled="checking" x-bind:aria-busy="checking" @if ($ready) x-cloak @endif>
@include('domains::partials.contact', ['prefix'=>'contact', 'idPrefix'=>'order-contact', 'modelPrefix'=>'draft.contact'])
@include('domains::partials.contact-save-account', ['accountModel'=>'draft.save_account'])
<div class="domains-contact-actions">
    <button type="button" class="domains-btn domains-btn--secondary" x-show="ready" x-on:click="finish(false)">Cancel<span class="domains-sr"> changes to domain contact details</span></button>
    <button type="button" class="domains-btn domains-btn--primary" id="domains-contact-use" x-ref="apply" x-bind:aria-disabled="ready && !dirty" x-on:click="finish(true)">Apply<span class="domains-sr"> domain contact details</span></button>
</div>
</fieldset>
</div>
@foreach ($us as $item => $line)
    @php
        $tld = $line['tld'];
        // The cart supplies test tooltips by item ID for both the line and its summary.
        $test = !empty($domainTips[$item]);
        $labels = ['category'=>'Connection to the US', 'purpose'=>'Domain use', 'country'=>'Country of registration'];
        $foreign = Js::from(RegistryInputs::FOREIGN).'.includes(us['.$item.'].category)';
    @endphp
    <div wire:key="us-{{ $item }}" data-us="{{ $item }}" role="group"
        x-init="us[{{ $item }}] ??= { category: '', purpose: '', country: '' }" aria-labelledby="us-{{ $item }}">
        <h3 class="domains-panel__h domains-h3" id="us-{{ $item }}">
            {{ $line['name'] }} {{ $line['action'] === 'transfer' ? 'transfer' : 'registration' }}{{ DemoData::label(false, $test) }}
        </h3>
        <div class="domains-contact-body domains-fields">
        @foreach (RegistryInputs::choices($tld->registrar_key, $tld->registry_fields) as $field => $options)
            @php
                $id = "us-$item-$field";
                $foreignOptions = $field === 'category' ? array_intersect_key($options, array_flip(RegistryInputs::FOREIGN)) : [];
                $error = $errors->first("us.$item.$field");
            @endphp
            <div class="domains-span" data-field @if ($field === 'country') x-show="{{ $foreign }}" x-cloak @endif>
                <label class="domains-label" for="{{ $id }}">{{ $labels[$field] }}</label>
                <select class="domains-input" id="{{ $id }}" name="us[{{ $item }}][{{ $field }}]" required
                    x-model="us[{{ $item }}].{{ $field }}" @if ($field === 'country') data-country x-bind:disabled="!{{ $foreign }}" @endif
                    @if ($error)
                        aria-invalid="true" aria-describedby="{{ $id }}-error"
                        x-on:change="document.getElementById($el.id + '-error')?.remove(); $el.removeAttribute('aria-invalid'); $el.removeAttribute('aria-describedby')"
                    @endif>
                    <option value="">Choose {{ $field === 'country' ? 'a country' : 'an option' }}</option>
                    @foreach (array_diff_key($options, $foreignOptions) as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
                    @if ($foreignOptions)
                        <optgroup label="Foreign organization">
                            @foreach ($foreignOptions as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
                        </optgroup>
                    @endif
                </select>
                @if ($error)<p id="{{ $id }}-error" class="domains-error">{{ $error }}</p>@endif
            </div>
        @endforeach
        </div>
    </div>
@endforeach
</form></div></section>
@endif
