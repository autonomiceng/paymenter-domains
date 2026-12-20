{{-- Contact fields. $prefix: input name prefix (contact or roles[admin]); $errorPrefix: dotted error key (contact or roles.admin);
     $values: current values; $useOld: read retained input instead; $required: mark required fields; $idPrefix: unique id prefix. --}}
@php
    $required = $required ?? true;
    $useOld = $useOld ?? false;
    $values = $values ?? [];
    $errorPrefix = $errorPrefix ?? 'contact';
    $idPrefix = $idPrefix ?? 'contact';
    $requiredFields = ['first_name','last_name','email_address','phone','address1','city','postal_code','country'];
    if ($stateRequired ?? false) { $requiredFields[] = 'state_province'; }
    $limits = $limits ?? \Paymenter\Extensions\Servers\Domains\Services\ContactDetails::limits('enom');
    $countries = config('app.countries', []);
    $stateCountries = \Paymenter\Extensions\Servers\Domains\Services\ContactDetails::STATE_REQUIRED_COUNTRIES;
    $stateCodes = ['US' => \Paymenter\Extensions\Servers\Domains\Services\ContactDetails::stateCodes('US'),
        'CA' => \Paymenter\Extensions\Servers\Domains\Services\ContactDetails::stateCodes('CA')];
    $value = function (string $field) use ($useOld, $values, $errorPrefix) {
        $v = !empty($useOld) ? old($errorPrefix.'.'.$field, '') : ($values[$field] ?? '');
        $v = is_string($v) ? $v : '';
        // Saved phones are stored in registry form; show them in + form. Retained input stays as typed.
        return $field === 'phone' && empty($useOld) ? \Paymenter\Extensions\Servers\Domains\Services\ContactDetails::phoneField($v, is_string($values['country'] ?? null) ? $values['country'] : '') : $v;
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
    const national = value => !value.trim().startsWith('+');
    const group = digits => [digits.slice(0, 3), digits.slice(3, 6), digits.slice(6)].filter(Boolean).join(' ');
    const parts = field => {
        const fields = field.closest('.domains-fields');
        return fields && {country: fields.querySelector('[name$="[country]"]'), phone: fields.querySelector('[name$="[phone]"]'),
            code: fields.querySelector('[data-phone-code]')};
    };
    const sync = (element, country, phone) => {
        const show = !!codes[country] && national(String(phone ?? ''));
        element.hidden = !show; element.textContent = show ? `+${codes[country]}` : '';
    };
    document.addEventListener('input', event => {
        const found = event.target.matches?.('.domains-phone input') && parts(event.target);
        if (!found || !found.country) return;
        const {country, phone, code} = found;
        // Group US-style numbers while typing at the end; leave edits elsewhere and deletions alone.
        const digits = phone.value.replace(/[ ()-]/g, '');
        if (codes[country.value] === '1' && /^[0-9]{1,10}$/.test(digits) && event.inputType?.startsWith('insert')
            && phone.selectionStart === phone.value.length) {
            const grouped = group(digits);
            if (grouped !== phone.value) { phone.value = grouped; phone.dispatchEvent(new Event('input', {bubbles: true})); }
        }
        sync(code, country.value, phone.value);
    });
    document.addEventListener('change', event => {
        const found = event.target.matches?.('.domains-fields select[name$="[country]"]') && parts(event.target);
        if (!found || !found.phone || !found.code) return;
        sync(found.code, found.country.value, found.phone.value);
    });
    // Catch obvious omissions on blur. Only the server interprets international prefixes and validates the number.
    const hint = (value, country) => {
        if (/\p{L}/u.test(value)) return @json(\Paymenter\Extensions\Servers\Domains\Management\Contacts\PhoneNumber::DIGITS_ONLY);
        const digits = value.replace(/[ ()-]/g, '');
        if (/^\+1[0-9]{0,9}$/.test(digits) || (['US', 'CA'].includes(country) && /^[2-9][0-9]{0,8}$/.test(digits))) {
            return @json(\Paymenter\Extensions\Servers\Domains\Management\Contacts\PhoneNumber::TEN_DIGITS);
        }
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
            $showCode = $field === 'phone' && $callingCode !== null && !str_starts_with(trim($current), '+');
        @endphp
        <div class="{{ $span }}@if ($field === 'phone') domains-phone @endif" data-field>
            <label for="{{ $id }}" class="domains-label">{{ $label }}@if (!$isRequired && $field !== 'state_province') <span class="domains-opt">(optional)</span>@endif</label>
            @if ($field === 'phone')<span id="{{ $id }}-code" class="domains-phone__code" data-phone-code @unless ($showCode) hidden @endunless
                @isset($modelPrefix) x-effect="window.domainsPhone?.sync($el, {{ $modelPrefix }}.country, {{ $modelPrefix }}.phone)" @endisset>{{ $showCode ? '+'.$callingCode : '' }}</span>@endif
            @include('domains::partials.input', ['list'=>$field==='state_province'?$id.'-codes':null, 'model'=>isset($modelPrefix)?$modelPrefix.'.'.$field:null, 'name'=>$prefix.'['.$field.']', 'current'=>$type==='select'?strtoupper($current):$current, 'limit'=>$limits[$field], 'required'=>$isRequired, 'requiredWhen'=>$requiredWhen, 'auto'=>($section ? $section.' ' : '').$auto, 'description'=>$described, 'invalid'=>(bool)$error, 'placeholder'=>null, 'machine'=>false, 'options'=>$type==='select'?[''=>'Choose a country']+array_filter($countries, fn($key)=>$key!=='', ARRAY_FILTER_USE_KEY):null])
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
