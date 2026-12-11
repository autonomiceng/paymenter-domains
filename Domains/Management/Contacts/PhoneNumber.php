<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Management\Contacts;

use libphonenumber\{CountryCodeToRegionCodeMap, NumberParseException, PhoneNumberUtil, ValidationResult};

/**
 * A typed phone read with the selected country: the registry form (+44.2079460958), or a refusal that says what is
 * wrong and how to enter the number. Without a + or 00 the country's calling code applies, and compact forms work.
 * Letters, extensions and other symbols are refused, never converted or dropped. Every contact form and signup read
 * phones here. Numbering plans come from the bundled libphonenumber (Phone/README.md).
 */
final class PhoneNumber
{
    /** Every +1 refusal: these numbers have ten digits. */
    public const TEN_DIGITS = 'Enter a full phone number, such as 206 555 0100.';
    public const DIGITS_ONLY = 'Enter one phone number using digits only, without letters or an extension.';
    /** The unmodified upstream archive beside this class, and its source folder. */
    public const LIBRARY = 'Phone/libphonenumber-for-php-lite-9.0.45.zip';
    public const LIBRARY_ROOT = 'giggsey-libphonenumber-for-php-lite-093bd3a/src/';

    private function __construct(public readonly ?string $number, public readonly ?string $refusal) {}

    public static function read(string $typed, string $country): self
    {
        $typed = trim($typed);
        // Spaces, dashes, dots, slashes and brackets separate digits; anything else could change the number.
        if ($typed !== '' && !preg_match('/^\+?[0-9\h().\/\p{Pd}]+$/uD', $typed)) { return new self(null, self::DIGITS_ONLY); }
        if (str_starts_with($typed, '00')) { $typed = '+'.substr($typed, 2); }
        $util = self::util(); $international = str_starts_with($typed, '+');
        $code = $international ? 0 : $util->getCountryCodeForRegion(strtoupper(trim($country)));
        if (!$international && $code === 0) { return new self(null, 'Enter the number with + and its country code.'); }
        try {
            $number = $util->parse($typed, $international ? null : strtoupper(trim($country)));
        } catch (NumberParseException $error) {
            if ($error->getErrorType() === NumberParseException::INVALID_COUNTRY_CODE) {
                return new self(null, 'Enter a valid country code after the +.');
            }
            // Calling codes are prefix-free, so a typed number starts with at most one.
            $digits = preg_replace('/[^0-9]/', '', $typed);
            foreach ([1, 2, 3] as $size) { if (!$code && isset(array_flip(self::callingCodes())[substr($digits, 0, $size)])) { $code = (int) substr($digits, 0, $size); } }
            return new self(null, self::length($code, $error->getErrorType() === NumberParseException::TOO_LONG));
        }
        if ($util->isValidNumber($number)) {
            return new self('+'.$number->getCountryCode().'.'.$util->getNationalSignificantNumber($number), null);
        }
        return new self(null, self::length((int) $number->getCountryCode(), $util->isPossibleNumberWithReason($number) === ValidationResult::TOO_LONG));
    }

    /** Calling codes by country, for the label beside the phone field. */
    public static function callingCodes(): array
    {
        static $codes = null;
        if ($codes === null) {
            self::util(); $codes = [];
            foreach (CountryCodeToRegionCodeMap::COUNTRY_CODE_TO_REGION_CODE_MAP as $code => $regions) {
                foreach ($regions as $region) { if (preg_match('/^[A-Z]{2}$/D', $region)) { $codes[$region] = (string) $code; } }
            }
            ksort($codes);
        }
        return $codes;
    }

    /** The number's digit counts after its calling code, from the main country's fixed and mobile plans. */
    private static function length(int $code, bool $tooLong): string
    {
        $util = self::util(); $region = $util->getRegionCodeForCountryCode($code);
        if ($code === 1) { return self::TEN_DIGITS; }
        $plan = $region === PhoneNumberUtil::REGION_CODE_FOR_NON_GEO_ENTITY ? $util->getMetadataForNonGeographicalRegion($code) : $util->getMetadataForRegion($region);
        if ($plan === null) { return 'Enter a valid country code after the +.'; }
        $counts = array_filter([...$plan->getFixedLine()->getPossibleLength(), ...$plan->getMobile()->getPossibleLength()], static fn (int $n) => $n > 0)
            ?: array_filter($plan->getGeneralDesc()->getPossibleLength(), static fn (int $n) => $n > 0);
        $counts = array_values(array_unique($counts)); sort($counts);
        $last = array_pop($counts);
        $digits = count($counts) > 1 && $last - $counts[0] === count($counts) ? $counts[0].' to '.$last
            : ($counts ? implode(', ', $counts).' or ' : '').$last;
        return ($tooLong ? 'Enter one number: ' : 'Enter the full number, with its area code: ').$digits.' digits after the country code +'.$code.'.';
    }

    /** The bundled library, unless Composer already loads a copy: its autoloader comes after Composer's. */
    private static function util(): PhoneNumberUtil
    {
        static $loaded = false;
        if (!$loaded && !class_exists(PhoneNumberUtil::class)) {
            $root = 'zip://'.__DIR__.'/'.self::LIBRARY.'#'.self::LIBRARY_ROOT;
            // The zip wrapper cannot stat members, so a name the library lacks fails quietly and falls through.
            spl_autoload_register(static function (string $class) use ($root): void {
                if (str_starts_with($class, 'libphonenumber\\')) { @include $root.strtr(substr($class, 15), '\\', '/').'.php'; }
            });
        }
        $loaded = true;
        return PhoneNumberUtil::getInstance();
    }
}
