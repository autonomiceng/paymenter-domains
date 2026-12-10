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
        // Saved phones are stored in registry form; show them beside the country's code. Retained input stays as typed.
        return $field === 'phone' && empty($useOld) ? \Paymenter\Extensions\Servers\Domains\Services\ContactDetails::phoneField($v, is_string($values['country'] ?? null) ? $values['country'] : '') : $v;
    };
    // Country comes before Phone, whose calling code it sets.
    $layout = [
        'first_name' => ['First name', 'given-name', 'text', ''], 'last_name' => ['Last name', 'family-name', 'text', ''],
        'organization_name' => ['Organization', 'organization', 'text', 'domains-span'],
        'address1' => ['Street address', 'address-line1', 'text', 'domains-span'], 'address2' => ['Apartment, suite, etc.', 'address-line2', 'text', 'domains-span'],
        'city' => ['City', 'address-level2', 'text', ''], 'state_province' => ['State or province', 'address-level1', 'text', ''],
        'postal_code' => ['Postal code', 'postal-code', 'text', ''], 'country' => ['Country', 'country', 'select', ''],
        'email_address' => ['Email', 'email', 'email', ''], 'phone' => ['Phone', 'tel', 'tel', ''],
    ];
    $callingCode = \Paymenter\Extensions\Servers\Domains\Services\ContactDetails::CALLING_CODES[strtoupper($value('country'))] ?? null;
    $section = $section ?? null; // autocomplete section token keeps browsers from mixing contacts
@endphp
{{-- Contact phone: calling code from Country, US-style grouping as typed,
     and on leaving the field the same check as ContactDetails::phone. Also shows a draft's field refusals, from this check or
     the server's, as one kind that typing or a reset clears. Listens on the document, so Livewire redraws keep it. --}}
@once
<script>
window.domainsPhone ??= (() => {
    const codes = @json(\Paymenter\Extensions\Servers\Domains\Services\ContactDetails::CALLING_CODES);
    const trunks = @json(\Paymenter\Extensions\Servers\Domains\Services\ContactDetails::TRUNK_PREFIXES);
    const message = @json(\Paymenter\Extensions\Servers\Domains\Services\OwnerFormValidation::PHONE);
    const nanp = /^[2-9][0-9]{2}[2-9][0-9]{6}$/;
    // ContactDetails::phone: the registry form of a typed phone, or null.
    const normalize = (value, country) => {
        value = value.trim();
        const code = codes[country], parts = value.match(/^\+([1-9][0-9]{0,2})[. -]+([0-9() -]+)$/);
        if (parts) {
            const subscriber = parts[2].replace(/[() -]/g, '');
            if (/^[0-9]{4,14}$/.test(subscriber) && (parts[1] + subscriber).length <= 15) return `+${parts[1]}.${subscriber}`;
        }
        if (!code || !/^\+?[0-9() .-]+$/.test(value)) return null;
        let digits = value.replace(/[^0-9]/g, '');
        if (code === '1') {
            if (digits.length === 11 && digits.startsWith('1')) digits = digits.slice(1);
            else if (value.startsWith('+')) return null;
            return nanp.test(digits) ? `+1.${digits}` : null;
        }
        if (value.startsWith('+')) return null;
        const trunk = trunks[country] ?? '0';
        if (trunk && digits.startsWith(trunk)) digits = digits.slice(trunk.length);
        return /^[0-9]{4,14}$/.test(digits) && (code + digits).length <= 15 ? `+${code}.${digits}` : null;
    };
    const national = value => !value.trim().startsWith('+');
    const group = digits => [digits.slice(0, 3), digits.slice(3, 6), digits.slice(6)].filter(Boolean).join(' ');
    const parts = field => {
        const fields = field.closest('.domains-fields');
        return fields && {fields, country: fields.querySelector('[name$="[country]"]'), phone: fields.querySelector('[name$="[phone]"]'),
            code: fields.querySelector('[data-phone-code]')};
    };
    const sync = (element, country, phone) => {
        const show = !!codes[country] && national(String(phone ?? ''));
        element.hidden = !show; element.textContent = show ? `+${codes[country]}` : '';
    };
    const clear = field => {
        const id = field.id + '-client-error';
        field.setCustomValidity('');
        document.getElementById(id)?.remove();
        const refs = (field.getAttribute('aria-describedby') || '').split(' ').filter(ref => ref && ref !== id);
        if (refs.length) field.setAttribute('aria-describedby', refs.join(' ')); else field.removeAttribute('aria-describedby');
        if (!refs.some(ref => ref.endsWith('-error'))) field.removeAttribute('aria-invalid');
    };
    const mark = (field, text) => {
        const id = field.id + '-client-error', error = document.createElement('p');
        clear(field);
        error.id = id; error.className = 'domains-error'; error.textContent = text;
        field.setCustomValidity(text); field.setAttribute('aria-invalid', 'true');
        field.setAttribute('aria-describedby', [...(field.getAttribute('aria-describedby') || '').split(' ').filter(Boolean), id].join(' '));
        field.after(error);
    };
    const check = ({fields, country, phone}) => {
        clear(phone);
        if (!phone.value.trim()) return;
        let saved = normalize(phone.value, country.value);
        // NameSilo takes only ten-digit numbers for the US and Canada.
        if (saved && fields.dataset.stateRequired === '1' && ['US', 'CA'].includes(country.value) && !/^\+1\.[2-9][0-9]{2}[2-9][0-9]{6}$/.test(saved)) saved = null;
        if (saved) {
            const grouped = codes[country.value] === '1' && national(phone.value) ? group(saved.slice(3)) : phone.value;
            if (grouped !== phone.value) { phone.value = grouped; phone.dispatchEvent(new Event('input', {bubbles: true})); }
            return;
        }
        mark(phone, message);
    };
    document.addEventListener('input', event => {
        if (event.target.validity?.customError && event.target.closest?.('.domains-fields')) clear(event.target);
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
        if (found.phone.validity.customError) check(found);
    });
    document.addEventListener('focusout', event => {
        const found = event.target.matches?.('.domains-phone input') && parts(event.target);
        if (found && found.country) check(found);
    });
    // The server's refusals of a draft, {'contact.state_province': message}, on the fields of form root.
    const refuse = (root, refusals) => Object.entries(refusals).forEach(([key, text]) => {
        const field = root.elements.namedItem(key.replace(/\.([^.]+)/g, '[$1]'));
        if (field) mark(field, text);
    });
    // A restored draft (Cancel) drops refusals left on fields it no longer holds; Alpine's model writes fire no input event.
    const reset = root => root.querySelectorAll('input, select').forEach(field => {
        if (field.validity.customError || (field.id && document.getElementById(field.id + '-client-error'))) clear(field);
    });
    // The phone as it will be saved: +44 2071234567, or +1 206 555 0100.
    const full = (phone, country) => {
        const saved = normalize(String(phone ?? ''), country);
        if (!saved) return phone;
        const [code, digits] = saved.slice(1).split('.');
        return `+${code} ${code === '1' ? group(digits) : digits}`;
    };
    return {normalize, sync, refuse, reset, full};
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
