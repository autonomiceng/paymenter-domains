<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;
use Paymenter\Extensions\Servers\Domains\Contracts\LiveReservationPolicy;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,Environment};
use Paymenter\Extensions\Servers\Domains\Models\Account;
/** Explicit deployment authority only. Feature acceptance and financial admission remain in the shared engines. */
final class NameSiloLiveReservationPolicy implements LiveReservationPolicy
{
    public function limits(AccountBinding $binding): array
    {
        if($binding->registrarKey!=='namesilo'||$binding->environment!==Environment::Live){throw new \DomainException('Live NameSilo binding required.');}
        return (new ActivationEvidence)->siteAccount($binding)[1];
    }
    public function requireFeature(AccountBinding $binding,string $feature): void
    {
        $this->limits($binding);
        if(!in_array($feature,['catalogue','registration','transfer','renewal','management'],true)
            ||config('domains.namesilo_live.catalogue')!==true||config('domains.namesilo_live.'.$feature)!==true){throw new \DomainException('Live NameSilo feature off.');}
        if($feature!=='catalogue'&&!Account::where('server_id',$binding->serverId)->sole()->processing_enabled){throw new \DomainException('NameSilo processing off.');}
    }
}
