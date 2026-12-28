{{-- Contact fields. $prefix: input name prefix (contact or roles[admin]); $errorPrefix: dotted error key (contact or roles.admin);
     $values: current values; $useOld: read retained input instead; $required: mark required fields; $idPrefix: unique id prefix. --}}
@php
    $required = $required ?? true;
    $useOld = $useOld ?? false;
    $values = $values ?? [];
    $errorPrefix = $errorPrefix ?? 'contact';
    $idPrefix = $idPrefix ?? 'contact';
    $requiredFields = \Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactDetails::REQUIRED_FIELDS;
    if ($stateRequired ?? false) { $requiredFields[] = 'state_province'; }
    $limits = $limits ?? \Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactDetails::limits();
    $countries = config('app.countries', []);
    $stateCountries = \Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactDetails::STATE_REQUIRED_COUNTRIES;
    $stateCodes = ['US' => \Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactDetails::stateCodes('US'),
        'CA' => \Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactDetails::stateCodes('CA')];
    $value = function (string $field) use ($useOld, $values, $errorPrefix) {
        $v = !empty($useOld) ? old($errorPrefix.'.'.$field, '') : ($values[$field] ?? '');
        $v = is_string($v) ? $v : '';
        // Saved phones are stored in registry form; show them in + form. Retained input stays as typed.
        return $field === 'phone' && empty($useOld) ? \Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactDetails::phoneField($v, is_string($values['country'] ?? null) ? $values['country'] : '') : $v;
    };
    // Country determines the state suggestions, required fields and phone prefix.
    $layout = [
        'first_name' => ['First name', 'given-name', 'text', ''], 'last_name' => ['Last name', 'family-name', 'text', ''],
        'organization_name' => ['Organization', 'organization', 'text', 'domains-span'],
        'address1' => ['Street address', 'address-line1', 'text', 'domains-span'], 'address2' => ['Apartment, suite, etc.', 'address-line2', 'text', 'domains-span'],
        'country' => ['Country', 'country', 'select', ''], 'city' => ['City', 'address-level2', 'text', ''],
        'state_province' => ['State or province', 'address-level1', 'text', ''], 'postal_code' => ['Postal code', 'postal-code', 'text', ''],
        'email_address' => ['Email', 'email', 'email', ''], 'phone' => ['Phone', 'tel', 'tel', ''],
    ];
    $callingCodes = \Paymenter\Extensions\Servers\Domains\Management\Contacts\PhoneNumber::callingCodes();
    $callingCode = $callingCodes[strtoupper($value('country'))] ?? null;
    $section = $section ?? null; // autocomplete section token keeps browsers from mixing contacts
@endphp
{{-- Contact phone: calling code from Country and US-style grouping as typed; only the server reads the number. Listens on the document, so Livewire redraws keep it. --}}
@once
<script>
window.domainsPhone ??= (() => {
    const codes = @json($callingCodes);
    const compact = value => value.replace(/[\s().-]/g, '');
    const international = (digits, code) => /^(\+|00)/.test(digits) || (code === '1' && digits.startsWith('011'));
    const parts = field => {
        const fields = field.closest('.domains-fields');
        return fields && {country: fields.querySelector('[name$="[country]"]'), phone: fields.querySelector('[name$="[phone]"]'),
            code: fields.querySelector('[data-phone-code]')};
    };
    const sync = (element, country, phone) => {
        const digits = compact(String(phone ?? '')), code = codes[country];
        const show = !!code && !international(digits, code) && !(code === '1' && digits.startsWith('1'));
        element.hidden = !show; element.textContent = show ? `+${codes[country]}` : '';
    };
    document.addEventListener('input', event => {
        const found = event.target.matches?.('.domains-phone input') && parts(event.target);
        if (!found || !found.country) return;
        const {country, phone, code} = found;
        // Group US-style numbers while typing at the end; leave edits elsewhere and deletions alone.
        const digits = compact(phone.value), one = digits.startsWith('1') ? '1' : '', n = digits.slice(one.length);
        if (codes[country.value] === '1' && !international(digits, '1') && /^\d{1,10}$/.test(n) && event.inputType?.startsWith('insert')
            && phone.selectionStart === phone.value.length) {
            const grouped = [one, n.slice(0, 3), n.slice(3, 6), n.slice(6)].filter(Boolean).join(' ');
            if (grouped !== phone.value) { phone.value = grouped; phone.dispatchEvent(new Event('input', {bubbles: true})); }
        }
        sync(code, country.value, phone.value);
    });
    document.addEventListener('change', event => {
        const found = event.target.matches?.('.domains-fields select[name$="[country]"]') && parts(event.target);
        if (!found || !found.phone || !found.code) return;
        sync(found.code, found.country.value, found.phone.value);
    });
    const [extension, characters, second] = [@json(\Paymenter\Extensions\Servers\Domains\Management\Contacts\PhoneNumber::EXTENSION),
        @json(\Paymenter\Extensions\Servers\Domains\Management\Contacts\PhoneNumber::CHARACTERS), @json(\Paymenter\Extensions\Servers\Domains\Management\Contacts\PhoneNumber::SECOND)].map(pattern => new RegExp(pattern, 'iu'));
    // Count only unambiguous +1 numbers here. Leave other dialing plans to the server.
    const hint = (value, country) => {
        value = value.replace(/^[\s\p{Cf}]+|[\s\p{Cf}]+$/gu, '')
            .replace(/^tel:/i, '').replace(/^\((\+\p{Nd}+)\)/u, '$1 ').replace(extension, '$1').trim();
        if (value && (!characters.test(value) || second.test(value))) return @json(\Paymenter\Extensions\Servers\Domains\Management\Contacts\PhoneNumber::DIGITS_ONLY);
        const digits = compact(value);
        if (!digits) return;
        // Some other +1 regions accept a seven-digit local number.
        const local = digits.startsWith('+1') ? digits.slice(2) : ['US', 'CA'].includes(country) ? digits.replace(/^1/, '') : null;
        if (local === null || !/^([2-9]\d*)?$/.test(local)) return;
        if (local.length < 10) return @json(\Paymenter\Extensions\Servers\Domains\Management\Contacts\PhoneNumber::TEN_DIGITS);
        if (local.length > 10) return @json(\Paymenter\Extensions\Servers\Domains\Management\Contacts\PhoneNumber::TOO_MANY_DIGITS);
    };
    return {sync, hint};
})();
</script>
@endonce
<div class="domains-fields" @unless (isset($modelPrefix)) data-contact-fields @endunless data-state-countries='@json($stateCountries)' data-state-required="{{ ($stateRequired ?? false) ? '1' : '0' }}">
    @foreach ($layout as $field => [$label, $auto, $type, $span])
        @php
            $id = $idPrefix.'-'.$field;
            $key = $errorPrefix.'.'.$field;
            $isRequired = $required && in_array($field, $requiredFields, true);
            $stateModel = $field === 'state_province' && isset($modelPrefix);
            $requiredWhen = $stateModel && $required && !($stateRequired ?? false)
                ? Js::from($stateCountries).'.includes('.$modelPrefix.'.country)' : null;
            $error = $errors->first($key);
            $current = $value($field);
            $described = trim(($field === 'phone' ? $id.'-code ' : '').($error ? $id.'-error' : ''));
            $showCode = $field === 'phone' && $callingCode !== null
                && !preg_match($callingCode === '1' ? '/^(\+|00|011|1)/' : '/^(\+|00)/', preg_replace('/[\s().-]/', '', $current));
        @endphp
        <div class="{{ $span }}@if ($field === 'phone') domains-phone @endif" data-field>
            <label for="{{ $id }}" class="domains-label">{{ $label }}@if (!$isRequired && $field !== 'state_province') (optional)@endif</label>
            {{-- Checkout keeps the edited phone on refusal. Its prefix follows that draft through a Livewire redraw. --}}
            @if ($field === 'phone')<span id="{{ $id }}-code" class="domains-phone__code" data-phone-code @unless ($showCode) hidden @endunless
                @isset($modelPrefix) wire:ignore x-effect="window.domainsPhone?.sync($el, {{ $modelPrefix }}.country, {{ $modelPrefix }}.phone)" @endisset>{{ $showCode ? '+'.$callingCode : '' }}</span>@endif
            @include('domains::partials.input', ['list'=>$field==='state_province'?$id.'-codes':null, 'model'=>isset($modelPrefix)?$modelPrefix.'.'.$field:null, 'name'=>$prefix.'['.$field.']', 'current'=>$type==='select'?strtoupper($current):$current, 'limit'=>$field === 'phone' ? \Paymenter\Extensions\Servers\Domains\Management\Contacts\PhoneNumber::TYPED_LIMIT : $limits[$field], 'required'=>$isRequired, 'requiredWhen'=>$requiredWhen, 'auto'=>($section ? $section.' ' : '').$auto, 'description'=>$described, 'invalid'=>(bool)$error, 'placeholder'=>null, 'machine'=>false, 'options'=>$type==='select'?[''=>'Choose a country']+array_filter($countries, fn($key)=>$key!=='', ARRAY_FILTER_USE_KEY):null])
            @if ($field === 'state_province')
                <datalist id="{{ $id }}-codes" data-state-codes="{{ json_encode($stateCodes) }}"
                    @if ($stateModel) x-effect="$el.replaceChildren(...({{ Js::from($stateCodes) }}[{{ $modelPrefix }}.country] || []).map(code => new Option(code, code)))" @endif>
                    @foreach ($stateCodes[strtoupper($value('country'))] ?? [] as $code)<option value="{{ $code }}"></option>@endforeach
                </datalist>
            @endif
            @if ($error)<p id="{{ $id }}-error" class="domains-error">{{ $error }}</p>@endif
        </div>
    @endforeach
</div>
