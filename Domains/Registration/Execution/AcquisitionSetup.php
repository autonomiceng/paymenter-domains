<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registration\Execution;
use Paymenter\Extensions\Servers\Domains\Catalogue\{OfferState,TermSupport};
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Operation,Tld};
use Paymenter\Extensions\Servers\Domains\Data\PrivacyMode;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{Offers, Profiles};
/** Local purchase grammar for owner input and frozen paid preflight. */
final class AcquisitionSetup
{
    /** A blank owner form can retain real hosts, or use implicit Enom defaults unless the registry requires nameservers. */
    public static function ownerDefaults(Domain $domain, Operation $op, array $servers, ?Tld $tld = null): bool
    {
        if ($servers !== []) { return true; }
        if (!Profiles::of($domain->registrar_key)?->implicitNameservers) { return false; }
        if ($op->action !== 'register') { return true; }
        $tld ??= Tld::where(['server_id'=>$domain->server_id, 'tld'=>$domain->tld,
            'registrar_key'=>$domain->registrar_key, 'account_fingerprint'=>$domain->account_fingerprint])->first();
        return OfferState::savedFacts($tld?->catalogue_facts)?->requiresNameservers !== true;
    }
    public static function validate(Domain $domain, Operation $op, mixed $servers, bool $privacy, ?string $registrar = null): array
    {
        $registrar ??= $domain->registrar_key;
        $profile = Profiles::of($registrar) ?? throw new SetupValidation(['nameservers']);
        if ($privacy && ($profile->privacy !== PrivacyMode::Free || in_array($domain->tld, $profile->privacyClosed, true))) { throw new SetupValidation(['privacy']); }
        if ($op->action === 'transfer' && !$profile->transferCustomNameservers && $servers) { throw new SetupValidation(['nameservers']); }
        try {
            $servers = Offers::purchaseInput($registrar, $domain->domain, $domain->tld, $op->payload['registry'] ?? null,
                (int) $op->term, $privacy, $servers, $op->action === 'transfer' ? 'validation-only' : null);
        } catch (\InvalidArgumentException) { throw new SetupValidation(['nameservers']); }
        return ['nameservers' => $servers, 'privacy' => $privacy];
    }

    public static function ready(Operation $op): bool
    {
        if (!in_array($op->action,['register','transfer'],true)) { return true; }
        try {
            $domain = $op->domain; $servers = $op->payload['nameservers'] ?? [];
            try { self::validate($domain, $op, $servers, $op->payload['privacy'] ?? false); return true; }
            catch (SetupValidation $error) {
                // A usable late template lets a legacy order reach its frozen-input hold.
                return $servers === [] && $op->action === 'register' && Profiles::of($domain->registrar_key)?->implicitNameservers === false
                    && $error->fields === ['nameservers'] && TermSupport::valid((int) $op->term)
                    && NewDomainDns::compatibleProfile($op) !== null;
            }
        } catch (\PDOException $error) { throw $error; } catch (\Exception) { return false; }
    }
}
