<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Management\Contacts;

use libphonenumber\{CountryCodeToRegionCodeMap, NumberParseException, PhoneNumberUtil, ValidationResult};

/**
 * A typed phone read with the selected country: the registry form (+44.2079460958), or a refusal that says what is
 * wrong and how to enter the number. Without a + the country's calling code and its own international prefix apply;
 * 00 works from any country, and compact forms and digits in any script work. An extension is read apart from the
 * number, and registrars get the number alone. Other letters and symbols are refused, never converted or dropped.
 * Every contact form and signup read phones here. Numbering plans come from the bundled libphonenumber (Phone/README.md).
 */
final class PhoneNumber
{
    public const TEN_DIGITS = 'Enter 10 digits after +1.';
    public const TOO_MANY_DIGITS = 'Too many digits. Use 10 after +1, then "ext" for an extension.';
    public const DIGITS_ONLY = 'Enter one phone number in digits. Write an extension as "ext 123".';
    /** Characters a form takes, enough for a number written out with its extension. */
    public const TYPED_LIMIT = 64;
    /**
     * What makes one phone number, written so that a browser reads each pattern as PHP does (flags iu). EXTENSION is a
     * number and the word or sign that names its extension: "ext. 12", "x12", "#12", ";ext=12". A comma or slash alone
     * never does. CHARACTERS is all a number holds. SECOND finds a bracket or slash too late to be about the area code,
     * so another number follows: "030 1234 / 030 5678".
     */
    public const EXTENSION = '^(.*?\p{Nd}[\s).]*?)[\s,;(]*(?:e?xt(?:n|ensi[oó]n)?|x|#)[\s.:=#]*(\p{Nd}{0,8})[\s)]*$';
    public const CHARACTERS = '^\+?[\p{Nd}\s().\/\p{Pd}]+$';
    public const SECOND = '^(?:(?:\+|00)\P{Nd}*\p{Nd}|(?!\+|00))(?:\P{Nd}*\p{Nd}){7}.*[(\/]|\/\P{Nd}*0|\/.*\/';
    /** The unmodified upstream archive beside this class, and its source folder. */
    public const LIBRARY = 'Phone/libphonenumber-for-php-lite-9.0.45.zip';
    public const LIBRARY_ROOT = 'giggsey-libphonenumber-for-php-lite-093bd3a/src/';

    private function __construct(public readonly ?string $number, public readonly ?string $refusal, public readonly ?string $extension = null) {}

    public static function read(string $typed, string $country): self
    {
        if (mb_strlen($typed) > self::TYPED_LIMIT) { return new self(null, self::DIGITS_ONLY); }
        $extension = null; $region = strtoupper(trim($country)); $util = self::util();
        // Outer spaces and invisible marks, a copied link's "tel:", and brackets around the country code.
        $typed = (string) preg_replace(['/^[\s\p{Cf}]+|[\s\p{Cf}]+$/u', '/^tel:/i', '/^\((\+\p{Nd}+)\)/u'], ['', '', '$1 '], $typed);
        if (preg_match('/'.self::EXTENSION.'/iuD', $typed, $parts)) { $typed = trim($parts[1]); $extension = $parts[2] === '' ? null : self::ascii($parts[2]); }
        // Digits in any script, separated by spaces, dashes, dots, slashes and brackets; anything else could change the number.
        if ($typed !== '' && (!preg_match('/'.self::CHARACTERS.'/uD', $typed) || preg_match('/'.self::SECOND.'/u', $typed))) { return new self(null, self::DIGITS_ONLY); }
        // Each digit becomes 0-9 first: the bundled library maps only some scripts and drops the others' digits.
        $typed = self::ascii($typed);
        // 00 is read with the country's own international prefix (001 in Singapore) and as + (any country).
        $attempts = str_starts_with($typed, '00') ? [$typed, '+'.substr($typed, 2)] : [$typed];
        $refusal = 'Enter the number with + and its country code.'; $valid = [];
        foreach ($attempts as $text) {
            $international = str_starts_with($text, '+');
            $code = $international ? 0 : $util->getCountryCodeForRegion($region);
            if (!$international && $code === 0) { continue; }
            // The digits alone: around a non-breaking space or a long dash the library cuts digits off the end.
            $digits = PhoneNumberUtil::normalizeDigitsOnly($text);
            try {
                $number = $util->parse(($international ? '+' : '').$digits, $international ? null : $region);
            } catch (NumberParseException $error) {
                if ($error->getErrorType() === NumberParseException::INVALID_COUNTRY_CODE) { $refusal = 'Enter a valid country code after the +.'; continue; }
                // Calling codes are prefix-free, so a typed number starts with at most one.
                foreach ([1, 2, 3] as $size) { if (!$code && isset(array_flip(self::callingCodes())[substr($digits, 0, $size)])) { $code = (int) substr($digits, 0, $size); } }
                $refusal = self::length($code, $error->getErrorType() === NumberParseException::TOO_LONG);
                continue;
            }
            if ($util->isValidNumber($number)) {
                $national = $util->getNationalSignificantNumber($number);
                // Codes and prefixes come first, so a number ends as it was typed, or digits were lost. Some countries rewrite
                // the start of a local number, as Argentina does for mobiles.
                $plans = [$region, $util->getRegionCodeForCountryCode($number->getCountryCode())];
                $rewritten = array_filter($plans, static fn (string $plan): bool => (string) $util->getMetadataForRegion($plan)?->getNationalPrefixTransformRule() !== '');
                if (!str_ends_with($digits, $rewritten ? substr($national, -5) : $national)) { return new self(null, self::DIGITS_ONLY); }
                $valid['+'.$number->getCountryCode().'.'.$national] = true;
                continue;
            }
            $reason = $util->isPossibleNumberWithReason($number); $code = (int) $number->getCountryCode();
            // With one digit missing, the parser treats a typed 1 as part of a ten-digit national number.
            if ($code === 1 && !$international && preg_match('/^1\d{9}$/D', $digits)) {
                $refusal = self::TEN_DIGITS;
                continue;
            }
            // A possible length with an unknown area code or prefix is a mistyped digit, not a short number.
            $refusal = $reason === ValidationResult::IS_POSSIBLE
                ? 'Check the area code and number: this is not a valid +'.$code.' number.'
                : self::length($code, $reason === ValidationResult::TOO_LONG);
        }
        // Two readings that name different numbers are never guessed between.
        return count($valid) === 1 ? new self(array_key_first($valid), null, $extension)
            : new self(null, $valid ? 'Enter the number with + and its country code.' : $refusal);
    }

    private static function ascii(string $text): string
    { return preg_replace_callback('/\p{Nd}/u', static fn (array $digit): string => (string) \IntlChar::charDigitValue($digit[0]), $text); }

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
        if ($code === 1) { return $tooLong ? self::TOO_MANY_DIGITS : self::TEN_DIGITS; }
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
