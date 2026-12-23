<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Adoption;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalStop;

/** Ownership alone does not prove a standard renewal price. */
final class AdoptionRenewalEligibility
{
    public const STAFF = 'No renewal invoices until staff confirm the standard renewal price.';
    public static function priceLabel(string $domain, bool $showName = false): string
    {
        return 'I checked on NameSilo that '.($showName ? $domain : 'this domain').' renews at the standard '.strstr($domain, '.').' rate.';
    }
    public static function forRegistrar(string $registrar): array
    {
        return RegistrarRegistry::pricesImports($registrar) ? ['eligible'=>true,'reason'=>null]
            : ['eligible'=>false,'reason'=>'imported_renewal_unproven'];
    }
    public static function needsStaff(Domain $d): bool
    {
        return $d->provenance === 'adopted' && !self::forRegistrar($d->registrar_key)['eligible'];
    }
    public static function scope(Domain $d): array
    {
        return ['domain'=>$d->domain, 'registrar'=>$d->registrar_key, 'account'=>$d->account_fingerprint,
            'server'=>$d->server_id, 'generation'=>$d->authority_generation, 'holding'=>$d->id];
    }
    public static function confirmation(Domain $d): ?array
    {
        if (!self::needsStaff($d)) { return null; }
        $proof = RenewalStop::policy($d)['standard_price'] ?? null;
        return ($proof['scope'] ?? null) === self::scope($d) && isset($proof['actor_id'], $proof['name'], $proof['at']) ? $proof : null;
    }
    public static function unproven(Domain $d): bool
    {
        return self::needsStaff($d) && self::confirmation($d) === null;
    }
    public static function annualOnly(Domain $d): bool
    {
        return self::needsStaff($d) && ($d->renewal_policy['billing_anchor']['kind'] ?? null) === 'adoption';
    }
    public static function requireBilling(Domain $domain): void
    {
        if (self::unproven($domain)) {
            throw new \DomainException('Imported renewal eligibility is not proven.');
        }
    }
}
