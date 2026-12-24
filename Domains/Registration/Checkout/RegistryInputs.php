<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registration\Checkout;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\CanonicalName;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\UsNexus;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{Offers, Profiles};
use Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactValidation;

final class RegistryInputs
{
    public const UNSUPPORTED='Registry details are not supported for this ending.';
    private const CATEGORY = ['C11'=>'US citizen', 'C12'=>'US permanent resident', 'C21'=>'US organization',
        'C31'=>'Regular lawful activity in the US', 'C32'=>'Office or other facility in the US'];
    private const PURPOSE = ['P1'=>'For-profit business', 'P2'=>'Nonprofit, club, association or faith group',
        'P3'=>'Personal', 'P4'=>'Education', 'P5'=>'Government'];
    public const FOREIGN = ['C31', 'C32'];
    public const US_REQUIRED = ['category'=>'Choose your connection to the US.', 'purpose'=>'Choose how you will use this domain.',
        'country'=>'Choose the country where the organization is registered.'];

    public static function needsUsDetails(string $tld, string $action): bool
    {
        return $tld === 'us' && in_array($action, ['register','transfer'], true);
    }

    public static function usLines(array $lines): array
    {
        return array_filter($lines, static fn ($line) => self::needsUsDetails($line['tld']->tld, $line['action']));
    }

    public static function httpsLines(array $lines): array
    {
        return array_filter($lines, static fn ($line) => in_array($line['tld']->tld, CanonicalName::HTTPS_REQUIRED, true));
    }

    /** A described field list may hold one acknowledgement. Use its exact affirmative option, never a guessed value. */
    public static function httpsAttributes(string $registrar, string $tld, array $schema): ?array
    {
        if (!$schema) { return []; }
        $field = $schema[0] ?? [];
        if (!Profiles::of($registrar)?->describesRegistryFields || !in_array($tld, CanonicalName::HTTPS_REQUIRED, true) || count($schema) !== 1
            || ($field['name'] ?? null) !== $tld.'_agree' || ($field['required'] ?? null) !== true
            || ($field['child'] ?? null) !== false || ($field['text'] ?? null) !== false
            || !is_array($field['options'] ?? null) || count($field['options']) !== 1) { return null; }
        $option = $field['options'][0] ?? [];
        $value = $option['value'] ?? null;
        return is_string($value) && ($option['requires'] ?? null) === []
            && in_array(strtolower($value), ['yes','true','1','agree','i agree'], true)
            ? [$field['name']=>$value] : null;
    }

    public static function supported(string $registrar, string $tld, mixed $schema, string $action = 'register'): bool
    {
        if (!Offers::supportsSales($registrar) || !is_array($schema)) { return false; }
        if ($tld === 'us') {
            if ($action !== 'renew' && !self::needsUsDetails($tld, $action)) { return false; }
            $profile = Profiles::of($registrar); $wire = array_values($profile->usFields);
            if (!$profile->describesRegistryFields) { return $schema === $wire; }
            $names = array_column($schema, 'name'); sort($names); sort($wire);
            if (count($schema) !== count($wire) || $names !== $wire) { return false; }
            foreach ($schema as $field) {
                if ($field['name'] === ($profile->usFields['country'] ?? null) && ($field['child'] ?? false) && ($field['options'] ?? null) === []) { continue; }
                if (empty($field['options'])) { return false; }
            }
            return true;
        }
        if ($schema) { return self::httpsAttributes($registrar, $tld, $schema) !== null; }
        $parts = explode('.', $tld);
        return !in_array(end($parts), ['us','ca','eu'], true);
    }

    /** Both checkout and the frozen request use only known options the registrar offers. */
    public static function choices(string $registrar, array $schema): array
    {
        $choices = ['category'=>self::CATEGORY, 'purpose'=>self::PURPOSE];
        if (($profile = Profiles::of($registrar))?->describesRegistryFields) {
            $fields = array_column($schema, 'options', 'name');
            $choices['country'] = array_diff_key(config('app.countries'), ['US'=>true, ''=>true]);
            foreach ($profile->usFields as $key=>$wire) {
                if ($key === 'country' && $fields[$wire] === []) { continue; }
                $choices[$key] = array_intersect_key($choices[$key], array_flip(array_column($fields[$wire] ?? [], 'value')));
            }
        }
        return $choices;
    }

    public static function usAttributes(string $registrar, array $schema, #[\SensitiveParameter] mixed $input, ?int $item = null): array
    {
        $errors = $values = [];
        $names = Profiles::of($registrar)->usFields;
        foreach (self::choices($registrar, $schema) as $key=>$options) {
            if ($key === 'country' && !in_array($input['category'] ?? null, self::FOREIGN, true)) { continue; }
            $value = $input[$key] ?? null;
            if (is_string($value) && isset($options[$value])) { $values[$names[$key]] = $value; }
            else { $errors["us.$item.$key"] = self::US_REQUIRED[$key]; }
        }
        if ($errors && $item === null) { throw new \DomainException(self::UNSUPPORTED); }
        if ($errors) { throw new ContactValidation(array_keys($errors), $errors); }
        return $values;
    }

    public static function validate(string $registrar, string $tld, mixed $schema, #[\SensitiveParameter] mixed $values, string $action = 'register'): array
    {
        if (!self::supported($registrar, $tld, $schema, $action)) { throw new \DomainException(self::UNSUPPORTED); }
        if (self::needsUsDetails($tld, $action)) {
            if (!Profiles::of($registrar)->describesRegistryFields) {
                self::nameSiloNexus($tld, $values);
                return $values;
            }
            $input = array_map(static fn ($wire) => $values[$wire] ?? null, Profiles::of($registrar)->usFields);
            $expected = self::usAttributes($registrar, $schema, $input);
        } else {
            $expected = self::httpsAttributes($registrar, $tld, $schema);
        }
        if ($values === $expected) { return $expected; }
        throw new \DomainException(self::UNSUPPORTED);
    }

    /** Explicit frozen category/purpose only; no defaults or arbitrary registry attributes. */
    public static function nameSiloNexus(string $tld, #[\SensitiveParameter] mixed $values): ?UsNexus
    {
        if ($tld !== 'us') {
            if ($values !== []) { throw new \DomainException(self::UNSUPPORTED); }
            return null;
        }
        if (!is_array($values) || count($values) !== 2 || !is_string($values['usnc'] ?? null) || !is_string($values['usap'] ?? null)) {
            throw new \DomainException(self::UNSUPPORTED);
        }
        try { return new UsNexus($values['usnc'], $values['usap']); }
        catch (\InvalidArgumentException) { throw new \DomainException(self::UNSUPPORTED); }
    }
}
