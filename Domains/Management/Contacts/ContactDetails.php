<?php
// Adapted from Enom 444f31c RegistrationSetup/DomainManager; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Management\Contacts;

use App\Models\{CustomProperty, User};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\RegistrarProfile;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Profiles;

/** Local validation only. Provider acceptance and contact readback remain separate gates. */
final class ContactDetails
{
    public const STATE_REQUIRED_COUNTRIES = ['US', 'CA', 'AU'];
    /** Required in every contact. A state or province depends on the registrar and the country: see blank(). */
    public const REQUIRED_FIELDS = ['first_name', 'last_name', 'address1', 'city', 'postal_code', 'country', 'email_address', 'phone'];
    public const ROLES = ['registrant', 'admin', 'tech', 'auxbilling'];
    public const REQUIRED_PROPERTIES = ['address', 'city', 'state', 'zip', 'country', 'phone'];
    /** The account property a host panel reads a phone's extension from: "+1.2065550100 ext 123". It names its number. */
    public const PHONE_EXTENSION = 'phone_ext';
    public const FIELD_LIMIT = 255;
    public const FIELDS = ['first_name', 'last_name', 'organization_name', 'address1', 'address2', 'city',
        'state_province', 'postal_code', 'country', 'email_address', 'phone'];
    public static function limits(?string $registrar = null): array
    { return Profiles::of($registrar)?->contactLimits ?? array_fill_keys(self::FIELDS, self::FIELD_LIMIT); }

    /** Suggested codes for the countries whose registrar validation requires them. */
    public static function stateCodes(string $country): array
    {
        return match ($country) {
            'US' => explode(' ', 'AL AK AZ AR CA CO CT DE DC FL GA HI ID IL IN IA KS KY LA ME MD MA MI MN MS MO MT NE NV NH NJ NM NY NC ND OH OK OR PA RI SC SD TN TX UT VT VA WA WV WI WY AS GU MP PR VI'),
            'CA' => explode(' ', 'AB BC MB NB NL NS NT NU ON PE QC SK YT'),
            default => [],
        };
    }

    /** The account's contact for every role, as registrars get it. */
    public static function collect(User $owner): array
    { return array_fill_keys(self::ROLES, self::account($owner)[0]); }

    /** The same contact for a form that can save it to the account: the phone keeps its extension. */
    public static function draft(User $owner): array
    {
        [$contact, $extension] = self::account($owner);
        if (preg_match('/^'.preg_quote($contact['phone'], '/').' ext [0-9]{1,8}$/D', $extension)) { $contact['phone'] = $extension; }
        return $contact;
    }

    /** @return array{array<string, string>, string} */
    private static function account(User $owner): array
    {
        $properties = $owner->properties()->whereIn('key', [...self::REQUIRED_PROPERTIES, 'company_name', 'address2', self::PHONE_EXTENSION])->pluck('value', 'key');
        $get = static fn (string $key): string => is_string($properties[$key] ?? null) ? $properties[$key] : '';
        $country = self::country($get('country')); $phone = $get('phone');
        $contact = array_combine(self::FIELDS, [(string) $owner->first_name, (string) $owner->last_name, $get('company_name'),
            $get('address'), $get('address2'), $get('city'), $get('state'), $get('zip'), $country, (string) $owner->email, $phone]);
        return [$contact, $get(self::PHONE_EXTENSION)];
    }

    public static function missingRequiredProperties(): array
    {
        $defined = CustomProperty::where('model', User::class)->whereIn('key', self::REQUIRED_PROPERTIES)->pluck('key')->all();
        return array_values(array_diff(self::REQUIRED_PROPERTIES, $defined));
    }

    public static function validate(string $registrar, #[\SensitiveParameter] mixed $contacts): array
    {
        $profile = Profiles::of($registrar) ?? throw new \DomainException('Contact schema unavailable.');
        $limits = $profile->contactLimits; $errors = []; $clean = []; $refusals = [];
        if (!is_array($contacts) || array_diff(array_keys($contacts), self::ROLES)) { $errors[] = 'contacts'; }
        foreach (self::ROLES as $role) {
            $input = is_array($contacts) && is_array($contacts[$role] ?? null) ? $contacts[$role] : [];
            $row = [];
            if (array_diff(array_keys($input), self::FIELDS)) { $errors[] = 'contacts.'.$role; }
            foreach (self::FIELDS as $field) {
                $value = $input[$field] ?? ''; $limit = $limits[$field];
                // A phone is sent as the number read from it, so PhoneNumber limits what is typed.
                if (!is_string($value) || ($field !== 'phone' && strlen($value) > $limit) || preg_match('/[\x00-\x1f\x7f]/', $value)) {
                    $errors[] = 'contacts.'.$role.'.'.$field; $value = '';
                }
                $row[$field] = trim($value);
            }
            foreach (self::blank($profile, $row) as $field) { $errors[] = 'contacts.'.$role.'.'.$field; }
            $country = strtoupper($row['country']); $row['country'] = $country;
            if (!preg_match('/^[A-Z]{2}$/D', $country) || !array_key_exists($country, config('app.countries', []))) { $errors[] = 'contacts.'.$role.'.country'; }
            if (!filter_var($row['email_address'], FILTER_VALIDATE_EMAIL) || preg_match('/\.(?:invalid|test|example|localhost|local)$/i', $row['email_address'])) { $errors[] = 'contacts.'.$role.'.email_address'; }
            $read = PhoneNumber::read($row['phone'], $country); $phone = $read->number;
            if ($phone === null) { $errors[] = 'contacts.'.$role.'.phone'; $refusals['contacts.'.$role.'.phone'] = $read->refusal; }
            else { $row['phone'] = $phone; }
            if (in_array($country, $profile->stateCodeCountries, true)) {
                if (!in_array($row['state_province'], self::stateCodes($country), true)) { $errors[] = 'contacts.'.$role.'.state_province'; }
            }
            if (in_array($country, $profile->localPhoneCountries, true)) {
                if ($phone === null || !preg_match('/^\+1\.([2-9][0-9]{2}[2-9][0-9]{6})$/D', $phone, $matches)) {
                    $errors[] = 'contacts.'.$role.'.phone'; $refusals['contacts.'.$role.'.phone'] ??= PhoneNumber::TEN_DIGITS;
                }
                else { $row['phone'] = $matches[1]; }
            }
            $clean[$role] = $row;
        }
        if ($errors) { throw new ContactValidation(array_values(array_unique($errors)), $refusals); }
        return $clean;
    }

    /** The required fields this contact has blank. A field it doesn't have at all is not known to be blank: see unanswered(). */
    public static function blank(RegistrarProfile $profile, #[\SensitiveParameter] array $contact): array
    { return array_values(array_filter(self::required($profile, $contact), static fn (string $field): bool => is_string($contact[$field] ?? null) && trim($contact[$field]) === '')); }

    /** The required fields a registrar's answer left out. With one of them the read isn't finished. */
    public static function unanswered(RegistrarProfile $profile, #[\SensitiveParameter] array $contact): array
    { return array_values(array_filter(self::required($profile, $contact), static fn (string $field): bool => !is_string($contact[$field] ?? null))); }

    private static function required(RegistrarProfile $profile, #[\SensitiveParameter] array $contact): array
    {
        $country = is_string($contact['country'] ?? null) ? strtoupper(trim($contact['country'])) : '';
        $state = $profile->stateRequired || in_array($country, self::STATE_REQUIRED_COUNTRIES, true);
        return array_filter(self::FIELDS, static fn (string $field): bool => in_array($field, self::REQUIRED_FIELDS, true) || ($state && $field === 'state_province'));
    }

    private static function country(string $value): string
    {
        if (preg_match('/[\x00-\x1f\x7f]/', $value)) { return ''; }
        $value = trim($value); $countries = config('app.countries', []); $code = strtoupper($value);
        if (preg_match('/^[A-Z]{2}$/D', $code) && isset($countries[$code])) { return $code; }
        $matches = array_keys(array_filter($countries, static fn ($label, $key) => preg_match('/^[A-Z]{2}$/D', (string) $key)
            && is_string($label) && strcasecmp(trim($label), $value) === 0, ARRAY_FILTER_USE_BOTH));
        return count($matches) === 1 ? $matches[0] : '';
    }

    /** A saved phone as people write it: +1.6505550100, or NameSilo's 6505550100 for the US and Canada, reads +1 650-555-0100.
     * Validation turns the readable form back into the same saved value. Anything else is returned unchanged. */
    public static function readablePhone(string $value, string $country = ''): string
    {
        if (in_array(strtoupper($country), ['US', 'CA'], true) && preg_match('/^[2-9][0-9]{2}[2-9][0-9]{6}$/D', $value)) { $value = '+1.'.$value; }
        if (!preg_match('/^\+([1-9][0-9]{0,2})\.([0-9]{4,14})$/D', $value, $parts)) { return $value; }
        if ($parts[1] === '1' && strlen($parts[2]) === 10) { return '+1 '.substr($parts[2], 0, 3).'-'.substr($parts[2], 3, 3).'-'.substr($parts[2], 6); }
        return '+'.$parts[1].' '.$parts[2];
    }

    /** A saved phone for an edit form, in + form, so a Country change cannot re-code it. A value that does not read stays as saved. */
    public static function phoneField(string $value, string $country): string
    {
        $read = PhoneNumber::read($value, $country);
        return self::readablePhone($read->number ?? $value, $country).($read->extension === null ? '' : ' ext '.$read->extension);
    }
}
