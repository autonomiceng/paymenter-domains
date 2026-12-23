<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Adoption;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;

/** Import ownership/state is independent of domain-specific renewal cost and non-premium proof. */
final class AdoptionRenewalEligibility
{
    /** Staff words for imported_renewal_unproven. Check cannot change it: the refusal is per registrar. */
    public const STAFF = 'Renewal not confirmed for imports from this registrar. We send no renewal invoices, so it expires unless renewed at the registrar.';
    /** No setting bypasses the refusal. */
    public static function forRegistrar(string $registrar): array
    {
        return RegistrarRegistry::pricesImports($registrar) ? ['eligible'=>true,'reason'=>null]
            : ['eligible'=>false,'reason'=>'imported_renewal_unproven'];
    }
    /** An import whose renewal we refuse to bill, so no invoice or free renewal request will appear for it. */
    public static function unproven(Domain $domain): bool
    {
        return $domain->provenance === 'adopted'
            && !self::forRegistrar($domain->registrar_key)['eligible'];
    }
    public static function requireBilling(Domain $domain): void
    {
        if (self::unproven($domain)) {
            throw new \DomainException('Imported renewal eligibility is not proven.');
        }
    }
}
