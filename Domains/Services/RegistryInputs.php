<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Services;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\UsNexus;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Offers;

final class RegistryInputs
{
    public const UNSUPPORTED='Registry details are not supported for this ending.';
    private const CATEGORY = ['C11'=>'US citizen', 'C12'=>'US permanent resident', 'C21'=>'US organization',
        'C31'=>'Foreign firm doing business in the US', 'C32'=>'Foreign entity with a US office'];
    private const PURPOSE = ['P1'=>'Business', 'P2'=>'Nonprofit', 'P3'=>'Personal', 'P4'=>'Education', 'P5'=>'Government'];
    public const FOREIGN = ['C31', 'C32'];

    public static function supported(string $registrar, string $tld, mixed $schema, string $action = 'register'): bool
    {
        if (!Offers::supportsSales($registrar) || !is_array($schema)) { return false; }
        if ($tld === 'us') {
            if ($registrar === 'namesilo') { return in_array($action, ['register','renew'], true) && $schema === ['usnc','usap']; }
            $names = array_column($schema, 'name');
            sort($names);
            return count($schema) === 3 && $names === ['global_cc_us','us_nexus','us_purpose'];
        }
        $parts = explode('.', $tld);
        return $schema === [] && !in_array(end($parts), ['us','ca','eu'], true);
    }

    /** Both checkout and the frozen request use only known options the registrar offers. */
    public static function choices(string $registrar, array $schema): array
    {
        $choices = ['category'=>self::CATEGORY, 'purpose'=>self::PURPOSE];
        if ($registrar === 'enom') {
            $fields = array_column($schema, 'options', 'name');
            $choices['country'] = array_diff_key(config('app.countries'), ['US'=>true, ''=>true]);
            foreach (['category'=>'us_nexus','purpose'=>'us_purpose','country'=>'global_cc_us'] as $key=>$wire) {
                $choices[$key] = array_intersect_key($choices[$key], array_flip(array_column($fields[$wire] ?? [], 'value')));
            }
        }
        return $choices;
    }

    public static function forOrder(string $registrar, array $schema, int $item, #[\SensitiveParameter] mixed $input): array
    {
        $messages = ['category'=>'Choose your connection to the US.', 'purpose'=>'Choose how you will use this domain.',
            'country'=>'Choose the country where the organization is registered.'];
        $errors = [];
        foreach (self::choices($registrar, $schema) as $key=>$options) {
            if ($key === 'country' && !in_array($input['category'] ?? null, self::FOREIGN, true)) { continue; }
            if (!is_string($input[$key] ?? null) || !isset($options[$input[$key]])) { $errors["us.$item.$key"] = $messages[$key]; }
        }
        if ($errors) { throw new ContactValidation(array_keys($errors), $errors); }
        if ($registrar === 'namesilo') { return ['usnc'=>$input['category'], 'usap'=>$input['purpose']]; }
        $values = ['us_nexus'=>$input['category'], 'us_purpose'=>$input['purpose']];
        if (in_array($input['category'], self::FOREIGN, true)) { $values['global_cc_us'] = $input['country']; }
        return $values;
    }

    public static function validate(string $registrar, string $tld, mixed $schema, #[\SensitiveParameter] mixed $values, string $action = 'register'): array
    {
        if (!self::supported($registrar, $tld, $schema, $action)) { throw new \DomainException(self::UNSUPPORTED); }
        if ($tld === 'us' && $action === 'register') {
            if ($registrar === 'namesilo') {
                self::nameSiloNexus($tld, $values);
                return $values;
            }
            try {
                $expected = self::forOrder($registrar, $schema, 0, ['category'=>$values['us_nexus'] ?? null,
                    'purpose'=>$values['us_purpose'] ?? null, 'country'=>$values['global_cc_us'] ?? null]);
                if ($expected === $values) { return $expected; }
            } catch (ContactValidation) { throw new \DomainException(self::UNSUPPORTED); }
        } elseif ($values === []) { return []; }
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
