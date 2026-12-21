@php
    use Paymenter\Extensions\Servers\Domains\Support\DemoData;
    use Paymenter\Extensions\Servers\Domains\Management\Contacts\{ContactDetails, ContactValidation};
    use Paymenter\Extensions\Servers\Domains\Registration\Checkout\RegistryInputs;
    use Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartAdmission;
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
    $stateRequired = in_array('namesilo', $registrars, true);
    $limits = ContactDetails::limits($stateRequired ? 'namesilo' : 'enom');
    $ready = true;
    try {
        foreach ($registrars as $registrar) { ContactDetails::validate($registrar, $contacts); }
    } catch (ContactValidation) { $ready = false; }
@endphp
<section class="domains" wire:key="domains-order-contact">
@include('domains::partials.styles')
<div class="domains-panel domains-order-contact">
<form method="POST" id="domains-checkout-contact" novalidate x-data="{
    account: {{ Js::from($values) }}, draft: null, editing: {{ Js::from(!$ready) }}, checking: false, us: {},
    init() { this.draft = { contact: { ...this.account }, save_account: false }; },
    clear(field) {
        if (!field?.hasAttribute('aria-invalid')) return;
        const id = field.id + '-error';
        document.getElementById(id)?.remove();
        field.removeAttribute('aria-invalid');
        const refs = (field.getAttribute('aria-describedby') || '').split(' ').filter(ref => ref && ref !== id);
        if (refs.length) field.setAttribute('aria-describedby', refs.join(' ')); else field.removeAttribute('aria-describedby');
    },
    changed(field) {
        this.clear(field);
        // A different country can change both a required province and the interpretation of a local phone.
        if (field.name === 'contact[country]') {
            this.clear(this.$root.elements['contact[state_province]']);
            this.clear(this.$root.elements['contact[phone]']);
        }
        if (field.name?.endsWith('[category]')) this.clear(field.closest('[data-us]').querySelector('[data-country]'));
    },
    guide(field) {
        if (!field.matches('.domains-input:enabled') || field.hasAttribute('aria-invalid')) return;
        const value = field.value.trim();
        let text = field.validationMessage;
        if (field.required && !value) {
            text = field.dataset.required || (field.tagName === 'SELECT' ? 'Choose a country.'
                : 'Enter your ' + field.labels[0].textContent.trim().toLowerCase() + '.');
        } else if (field.type === 'email' && (text || !value.split('@')[1]?.includes('.'))) {
            text = 'Enter an email address such as name@example.com.';
        } else if (field.type === 'tel') {
            text = window.domainsPhone?.hint?.(value, this.draft.contact.country);
        } else if (field.list?.options.length && {{ Js::from($stateRequired) }}) {
            const code = value.toUpperCase();
            if (!Array.from(field.list.options).some(option => option.value === code)) text = 'Choose a two-letter code from the list.';
            else if (code !== field.value) {
                field.value = code;
                field.dispatchEvent(new Event('input', { bubbles: true }));
            }
        }
        if (!text) return;
        const error = document.createElement('p');
        error.id = field.id + '-error'; error.className = 'domains-error'; error.setAttribute('role', 'alert');
        error.textContent = text; field.after(error);
        field.setAttribute('aria-invalid', 'true');
        field.setAttribute('aria-describedby', [field.getAttribute('aria-describedby'), error.id].filter(Boolean).join(' '));
    },
    async focusShown(pick) {
        // x-show reveals on the next animation frame, or a timer in a background tab; focusing earlier loses focus.
        await this.$nextTick();
        const el = pick();
        if (!el) return;
        if (!el.getClientRects().length) await new Promise(done => (document.visibilityState === 'visible' ? requestAnimationFrame : setTimeout)(done));
        el.focus();
    },
    async edit() {
        this.editing = true;
        await this.focusShown(() => this.$refs.editor.querySelector('[aria-invalid=true]') || this.$root.elements['contact[first_name]']);
    },
    async cancel() {
        this.init();
        this.$refs.editor.querySelectorAll('[aria-invalid=true]').forEach(field => this.clear(field));
        this.editing = false;
        await this.focusShown(() => this.$refs.change);
    },
    async focusError() {
        if (this.$refs.editor.querySelector('[aria-invalid=true]')) await this.edit();
        else this.$root.querySelector('[data-us] [aria-invalid=true]:enabled')?.focus();
    },
    async submit() {
        if (this.checking) return;
        this.$root.querySelectorAll('.domains-input:enabled').forEach(field => {
            this.clear(field);
            if (this.editing || !this.$refs.editor.contains(field)) this.guide(field);
        });
        if (this.$root.querySelector('[aria-invalid=true]:enabled')) return this.focusError();
        const payload = { contact: { ...this.draft.contact }, save_account: this.draft.save_account };
        for (const group of this.$root.querySelectorAll('[data-us]')) {
            const id = group.dataset.us;
            payload.us ??= {};
            payload.us[id] = { ...this.us[id] };
            if (!group.querySelector('[data-country]:enabled')) delete payload.us[id].country;
        }
        this.checking = true;
        try { await this.$wire.checkout(payload); } finally { this.checking = false; }
        await this.$nextTick();
        if (this.$root.isConnected) await this.focusError();
    }
}" x-on:submit.prevent="submit()" x-on:input="changed($event.target)"
    x-on:focusout="if (!$event.relatedTarget?.closest('button')) guide($event.target)">
@csrf
<div class="domains-panel__h domains-contact-head">
    <h2 class="domains-h2">{{ count($lines) > 1 ? 'Contact for all domains' : 'Domain contact details' }}</h2>
    @if ($ready)
        <button type="button" class="domains-linkbtn domains-a" x-ref="change" x-show="!editing" x-bind:disabled="checking" x-on:click="edit()">Change<span class="domains-sr"> domain contact details</span></button>
        <button type="button" class="domains-linkbtn domains-a" x-show="editing" x-cloak x-bind:disabled="checking" x-on:click="cancel()">Cancel<span class="domains-sr"> changes to domain contact details</span></button>
    @endif
</div>
<div class="domains-contact-body">
<div class="domains-contact-summary" x-show="!editing" x-cloak>
<address>
    <strong x-text="[account.first_name, account.last_name].join(' ')"></strong>
    <span x-show="account.organization_name && account.organization_name.toLowerCase() !== [account.first_name, account.last_name].join(' ').toLowerCase()" x-text="account.organization_name"></span>
    <span x-text="[account.address1, account.address2].filter(Boolean).join(', ')"></span>
    <span x-text="[account.city, account.state_province, account.postal_code, account.country].filter(Boolean).join(' ')"></span>
    <span x-text="account.phone"></span>
    <span x-text="account.email_address"></span>
</address>
</div>
<fieldset class="domains-contact-edit" x-ref="editor" x-show="editing" x-bind:disabled="checking" x-bind:aria-busy="checking" @if ($ready) x-cloak @endif>
@include('domains::partials.contact', ['prefix'=>'contact', 'idPrefix'=>'order-contact', 'modelPrefix'=>'draft.contact'])
@include('domains::partials.contact-save-account', ['accountModel'=>'draft.save_account'])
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
                <select class="domains-input" id="{{ $id }}" name="us[{{ $item }}][{{ $field }}]" required data-required="{{ RegistryInputs::US_REQUIRED[$field] }}"
                    x-model="us[{{ $item }}].{{ $field }}" @if ($field === 'country') data-country x-bind:disabled="checking || !{{ $foreign }}" @else x-bind:disabled="checking" @endif
                    @if ($error) aria-invalid="true" aria-describedby="{{ $id }}-error" @endif>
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
