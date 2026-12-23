<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registration\Execution;
use Paymenter\Extensions\Servers\Domains\Catalogue\{OfferState,TermSupport};
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Operation,Tld};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Accounts;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Registration as EnomRegistration;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\PurchaseMapping;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\RegistryInputs;
/** Local purchase grammar for owner input and frozen paid preflight. */
final class AcquisitionSetup
{
    public static function nameservers(string $registrar, array $servers, ?string $domain = null): array
    {
        return array_values($registrar === 'enom' ? EnomRegistration::nameservers($servers) : PurchaseMapping::nameservers($servers, $domain));
    }
    /** A blank owner form can retain real hosts, or use implicit Enom defaults unless the registry requires nameservers. */
    public static function ownerDefaults(Domain $domain, Operation $op, array $servers, ?Tld $tld = null): bool
    {
        if ($servers !== []) { return true; }
        if ($domain->registrar_key !== 'enom') { return false; }
        if ($op->action !== 'register') { return true; }
        $tld ??= Tld::where(['server_id'=>$domain->server_id, 'tld'=>$domain->tld,
            'registrar_key'=>$domain->registrar_key, 'account_fingerprint'=>$domain->account_fingerprint])->first();
        return OfferState::savedFacts($tld?->catalogue_facts)?->requiresNameservers !== true;
    }
    public static function validate(Domain $domain, Operation $op, mixed $servers, bool $privacy, ?string $registrar = null): array
    {
        $registrar ??= $domain->registrar_key;
        if (!Accounts::known($registrar)) { throw new SetupValidation(['nameservers']); }
        if ($privacy && ($registrar === 'enom' || $domain->tld === 'us')) { throw new SetupValidation(['privacy']); }
        try {
            if ($registrar === 'enom') {
                if ($op->action === 'transfer' && $servers) { throw new \InvalidArgumentException; }
                $servers = self::nameservers($registrar, $servers);
            } else {
                if ($op->action === 'transfer') { self::validateTransfer($domain, $op, 'validation-only', $privacy, $servers); }
                else {
                    $nexus = RegistryInputs::nameSiloNexus($domain->tld, $op->payload['registry'] ?? null);
                    PurchaseMapping::register($domain->domain, (int) $op->term, $privacy, '1', $servers, $nexus);
                }
                $servers = array_map('strtolower', $servers);
            }
        } catch (\InvalidArgumentException) { throw new SetupValidation(['nameservers']); }
        return ['nameservers' => $servers, 'privacy' => $privacy];
    }
    public static function validateTransfer(Domain $domain, Operation $op, #[\SensitiveParameter] string $code, bool $privacy, array $servers): void
    {
        $nexus = RegistryInputs::nameSiloNexus($domain->tld, $op->payload['registry'] ?? null);
        PurchaseMapping::transfer($domain->domain, $code, $privacy, '1', $servers, $nexus);
    }

    public static function ready(Operation $op): bool
    {
        if (!in_array($op->action,['register','transfer'],true)) { return true; }
        try {
            $domain = $op->domain; $servers = $op->payload['nameservers'] ?? [];
            try { self::validate($domain, $op, $servers, $op->payload['privacy'] ?? false); return true; }
            catch (SetupValidation $error) {
                // A usable late template lets a legacy order reach its frozen-input hold.
                return $servers === [] && $op->action === 'register' && $domain->registrar_key === 'namesilo'
                    && $error->fields === ['nameservers'] && TermSupport::valid((int) $op->term)
                    && NewDomainDns::compatibleProfile($op) !== null;
            }
        } catch (\PDOException $error) { throw $error; } catch (\Exception) { return false; }
    }
}
