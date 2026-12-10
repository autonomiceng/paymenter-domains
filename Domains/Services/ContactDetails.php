<?php
// Adapted from Enom 444f31c RegistrationSetup/DomainManager; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Services;

use App\Models\{CustomProperty, User};

/** Local validation only. Provider acceptance and contact readback remain separate gates. */
final class ContactDetails
{
    public const STATE_REQUIRED_COUNTRIES = ['US', 'CA', 'AU'];
    public const ROLES = ['registrant', 'admin', 'tech', 'auxbilling'];
    public const REQUIRED_PROPERTIES = ['address', 'city', 'state', 'zip', 'country', 'phone'];
    public const FIELDS = ['first_name', 'last_name', 'organization_name', 'address1', 'address2', 'city',
        'state_province', 'postal_code', 'country', 'email_address', 'phone'];
    private const NS_LIMITS = [32, 32, 64, 128, 128, 64, 64, 16, 4, 128, 32];
    /** ITU-T E.164 country calling codes; countries without one are left out. */
    public const CALLING_CODES = [
        'AD'=>'376', 'AE'=>'971', 'AF'=>'93', 'AG'=>'1', 'AI'=>'1', 'AL'=>'355', 'AM'=>'374', 'AO'=>'244', 'AR'=>'54', 'AS'=>'1', 'AT'=>'43',
        'AU'=>'61', 'AW'=>'297', 'AX'=>'358', 'AZ'=>'994', 'BA'=>'387', 'BB'=>'1', 'BD'=>'880', 'BE'=>'32', 'BF'=>'226', 'BG'=>'359',
        'BH'=>'973', 'BI'=>'257', 'BJ'=>'229', 'BL'=>'590', 'BM'=>'1', 'BN'=>'673', 'BO'=>'591', 'BR'=>'55', 'BS'=>'1', 'BT'=>'975',
        'BW'=>'267', 'BY'=>'375', 'BZ'=>'501', 'CA'=>'1', 'CC'=>'61', 'CD'=>'243', 'CF'=>'236', 'CG'=>'242', 'CH'=>'41', 'CI'=>'225',
        'CK'=>'682', 'CL'=>'56', 'CM'=>'237', 'CN'=>'86', 'CO'=>'57', 'CR'=>'506', 'CU'=>'53', 'CV'=>'238', 'CW'=>'599', 'CX'=>'61',
        'CY'=>'357', 'CZ'=>'420', 'DE'=>'49', 'DJ'=>'253', 'DK'=>'45', 'DM'=>'1', 'DO'=>'1', 'DZ'=>'213', 'EC'=>'593', 'EE'=>'372', 'EG'=>'20',
        'EH'=>'212', 'ER'=>'291', 'ES'=>'34', 'ET'=>'251', 'FI'=>'358', 'FJ'=>'679', 'FK'=>'500', 'FM'=>'691', 'FO'=>'298', 'FR'=>'33',
        'GA'=>'241', 'GB'=>'44', 'GD'=>'1', 'GE'=>'995', 'GF'=>'594', 'GG'=>'44', 'GH'=>'233', 'GI'=>'350', 'GL'=>'299', 'GM'=>'220',
        'GN'=>'224', 'GP'=>'590', 'GQ'=>'240', 'GR'=>'30', 'GT'=>'502', 'GU'=>'1', 'GW'=>'245', 'GY'=>'592', 'HK'=>'852', 'HN'=>'504',
        'HR'=>'385', 'HT'=>'509', 'HU'=>'36', 'ID'=>'62', 'IE'=>'353', 'IL'=>'972', 'IM'=>'44', 'IN'=>'91', 'IO'=>'246', 'IQ'=>'964',
        'IR'=>'98', 'IS'=>'354', 'IT'=>'39', 'JE'=>'44', 'JM'=>'1', 'JO'=>'962', 'JP'=>'81', 'KE'=>'254', 'KG'=>'996', 'KH'=>'855',
        'KI'=>'686', 'KM'=>'269', 'KN'=>'1', 'KR'=>'82', 'KW'=>'965', 'KY'=>'1', 'KZ'=>'7', 'LA'=>'856', 'LB'=>'961', 'LC'=>'1', 'LI'=>'423',
        'LK'=>'94', 'LR'=>'231', 'LS'=>'266', 'LT'=>'370', 'LU'=>'352', 'LV'=>'371', 'LY'=>'218', 'MA'=>'212', 'MC'=>'377', 'MD'=>'373',
        'ME'=>'382', 'MF'=>'590', 'MG'=>'261', 'MH'=>'692', 'MK'=>'389', 'ML'=>'223', 'MM'=>'95', 'MN'=>'976', 'MO'=>'853', 'MP'=>'1',
        'MQ'=>'596', 'MR'=>'222', 'MS'=>'1', 'MT'=>'356', 'MU'=>'230', 'MV'=>'960', 'MW'=>'265', 'MX'=>'52', 'MY'=>'60', 'MZ'=>'258',
        'NA'=>'264', 'NC'=>'687', 'NE'=>'227', 'NF'=>'672', 'NG'=>'234', 'NI'=>'505', 'NL'=>'31', 'NO'=>'47', 'NP'=>'977', 'NR'=>'674',
        'NU'=>'683', 'NZ'=>'64', 'OM'=>'968', 'PA'=>'507', 'PE'=>'51', 'PF'=>'689', 'PG'=>'675', 'PH'=>'63', 'PK'=>'92', 'PL'=>'48',
        'PM'=>'508', 'PR'=>'1', 'PS'=>'970', 'PT'=>'351', 'PW'=>'680', 'PY'=>'595', 'QA'=>'974', 'RE'=>'262', 'RO'=>'40', 'RS'=>'381',
        'RU'=>'7', 'RW'=>'250', 'SA'=>'966', 'SB'=>'677', 'SC'=>'248', 'SD'=>'249', 'SE'=>'46', 'SG'=>'65', 'SH'=>'290', 'SI'=>'386',
        'SJ'=>'47', 'SK'=>'421', 'SL'=>'232', 'SM'=>'378', 'SN'=>'221', 'SO'=>'252', 'SR'=>'597', 'SS'=>'211', 'ST'=>'239', 'SV'=>'503',
        'SY'=>'963', 'SZ'=>'268', 'TC'=>'1', 'TD'=>'235', 'TG'=>'228', 'TH'=>'66', 'TJ'=>'992', 'TK'=>'690', 'TL'=>'670', 'TM'=>'993',
        'TN'=>'216', 'TO'=>'676', 'TR'=>'90', 'TT'=>'1', 'TV'=>'688', 'TW'=>'886', 'TZ'=>'255', 'UA'=>'380', 'UG'=>'256', 'US'=>'1',
        'UY'=>'598', 'UZ'=>'998', 'VA'=>'39', 'VC'=>'1', 'VE'=>'58', 'VG'=>'1', 'VI'=>'1', 'VN'=>'84', 'VU'=>'678', 'WF'=>'681', 'WS'=>'685',
        'XK'=>'383', 'YE'=>'967', 'YT'=>'262', 'ZA'=>'27', 'ZM'=>'260', 'ZW'=>'263'
    ];
    /** National trunk prefix that typed national numbers drop, from each country's numbering plan: 0 unless listed here.
     * Empty where there is none and a national number can start with 0, such as Benin's 01 numbers since 2024. */
    public const TRUNK_PREFIXES = ['BF'=>'', 'BJ'=>'', 'CG'=>'', 'CI'=>'', 'GA'=>'', 'HU'=>'06', 'IT'=>'', 'NE'=>'', 'NO'=>'', 'SJ'=>'', 'SM'=>'', 'TJ'=>'', 'VA'=>''];

    public static function limits(string $registrar): array
    { return array_combine(self::FIELDS, $registrar === 'namesilo' ? self::NS_LIMITS : array_fill(0, count(self::FIELDS), 255)); }

    /** Suggested codes for the countries whose registrar validation requires them. */
    public static function stateCodes(string $country): array
    {
        return match ($country) {
            'US' => explode(' ', 'AL AK AZ AR CA CO CT DE DC FL GA HI ID IL IN IA KS KY LA ME MD MA MI MN MS MO MT NE NV NH NJ NM NY NC ND OH OK OR PA RI SC SD TN TX UT VT VA WA WV WI WY AS GU MP PR VI'),
            'CA' => explode(' ', 'AB BC MB NB NL NS NT NU ON PE QC SK YT'),
            default => [],
        };
    }

    public static function collect(User $owner): array
    {
        $properties = $owner->properties()->whereIn('key', [...self::REQUIRED_PROPERTIES, 'company_name', 'address2'])->pluck('value', 'key');
        $get = static fn (string $key): string => is_string($properties[$key] ?? null) ? $properties[$key] : '';
        $country = self::country($get('country')); $phone = $get('phone');
        $contact = array_combine(self::FIELDS, [(string) $owner->first_name, (string) $owner->last_name, $get('company_name'),
            $get('address'), $get('address2'), $get('city'), $get('state'), $get('zip'), $country, (string) $owner->email, $phone]);
        return array_fill_keys(self::ROLES, $contact);
    }

    public static function missingRequiredProperties(): array
    {
        $defined = CustomProperty::where('model', User::class)->whereIn('key', self::REQUIRED_PROPERTIES)->pluck('key')->all();
        return array_values(array_diff(self::REQUIRED_PROPERTIES, $defined));
    }

    public static function validate(string $registrar, #[\SensitiveParameter] mixed $contacts): array
    {
        if (!in_array($registrar, ['enom', 'namesilo'], true)) { throw new \DomainException('Contact schema unavailable.'); }
        $limits = self::limits($registrar); $errors = []; $clean = [];
        if (!is_array($contacts) || array_diff(array_keys($contacts), self::ROLES)) { $errors[] = 'contacts'; }
        foreach (self::ROLES as $role) {
            $input = is_array($contacts) && is_array($contacts[$role] ?? null) ? $contacts[$role] : [];
            $row = [];
            if (array_diff(array_keys($input), self::FIELDS)) { $errors[] = 'contacts.'.$role; }
            foreach (self::FIELDS as $field) {
                $value = $input[$field] ?? ''; $limit = $limits[$field];
                if (!is_string($value) || strlen($value) > $limit || preg_match('/[\x00-\x1f\x7f]/', $value)) {
                    $errors[] = 'contacts.'.$role.'.'.$field; $value = '';
                }
                $row[$field] = trim($value);
                if ($row[$field] === '' && !in_array($field, ['organization_name', 'address2'], true)
                    && ($field !== 'state_province' || $registrar === 'namesilo')) { $errors[] = 'contacts.'.$role.'.'.$field; }
            }
            $country = strtoupper($row['country']); $row['country'] = $country;
            if (!preg_match('/^[A-Z]{2}$/D', $country) || !array_key_exists($country, config('app.countries', []))) { $errors[] = 'contacts.'.$role.'.country'; }
            if (!filter_var($row['email_address'], FILTER_VALIDATE_EMAIL) || preg_match('/\.(?:invalid|test|example|localhost|local)$/i', $row['email_address'])) { $errors[] = 'contacts.'.$role.'.email_address'; }
            if (in_array($country, self::STATE_REQUIRED_COUNTRIES, true) && $row['state_province'] === '') { $errors[] = 'contacts.'.$role.'.state_province'; }
            $phone = self::phone($row['phone'], $country);
            if ($phone === null) { $errors[] = 'contacts.'.$role.'.phone'; }
            else { $row['phone'] = $phone; }
            if ($registrar === 'namesilo' && in_array($country, ['US', 'CA'], true)) {
                if (!in_array($row['state_province'], self::stateCodes($country), true)) { $errors[] = 'contacts.'.$role.'.state_province'; }
                if ($phone === null || !preg_match('/^\+1\.([2-9][0-9]{2}[2-9][0-9]{6})$/D', $phone, $matches)) { $errors[] = 'contacts.'.$role.'.phone'; }
                else { $row['phone'] = $matches[1]; }
            }
            $clean[$role] = $row;
        }
        if ($errors) { throw new ContactValidation(array_values(array_unique($errors))); }
        return $clean;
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

    /** A phone as people type it, in registry form (+1.2065550100), or null. Without a leading +, the
     * country's calling code is used: the form shows it beside the field. The checkout form's script mirrors this. */
    public static function phone(string $value, string $country): ?string
    {
        $value = trim($value); $code = self::CALLING_CODES[$country] ?? null;
        if (preg_match('/^\+([1-9][0-9]{0,2})[. -]+([0-9() -]+)$/D', $value, $parts)) {
            $subscriber = preg_replace('/[() -]/', '', $parts[2]);
            if (preg_match('/^[0-9]{4,14}$/D', $subscriber) && strlen($parts[1].$subscriber) <= 15) { return '+'.$parts[1].'.'.$subscriber; }
        }
        if ($code === null || !preg_match('/^\+?[0-9() .-]+$/D', $value)) { return null; }
        $digits = preg_replace('/[^0-9]/', '', $value);
        if ($code === '1') {
            if (strlen($digits) === 11 && str_starts_with($digits, '1')) { $digits = substr($digits, 1); }
            elseif (str_starts_with($value, '+')) { return null; }
            return preg_match('/^[2-9][0-9]{2}[2-9][0-9]{6}$/D', $digits) ? '+1.'.$digits : null;
        }
        if (str_starts_with($value, '+')) { return null; }
        $trunk = self::TRUNK_PREFIXES[$country] ?? '0';
        if ($trunk !== '' && str_starts_with($digits, $trunk)) { $digits = substr($digits, strlen($trunk)); }
        return preg_match('/^[0-9]{4,14}$/D', $digits) && strlen($code.$digits) <= 15 ? '+'.$code.'.'.$digits : null;
    }

    /** A saved phone for the form field beside its country's code: 206 555 0100. A number under another code keeps it,
     * and so does one whose national form would save as a different number. */
    public static function phoneField(string $value, string $country): string
    {
        $country = strtoupper($country); $readable = self::readablePhone($value, $country);
        $code = self::CALLING_CODES[$country] ?? null;
        if ($code === null || !str_starts_with($readable, '+'.$code.' ')) { return $readable; }
        $national = substr($readable, strlen($code) + 2);
        $national = $code === '1' ? str_replace('-', ' ', $national) : $national;
        return self::phone($national, $country) === self::phone($readable, $country) ? $national : $readable;
    }
}
