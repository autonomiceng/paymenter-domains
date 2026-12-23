<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Management\Changes;
use Paymenter\Extensions\Servers\Domains\Contracts\ManagementProtocol;
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain};
use Paymenter\Extensions\Servers\Domains\Registrars\{Accounts\AccountBindings, Dispatch\Accounts};
use Paymenter\Extensions\Servers\Domains\Staff\Access\AccountPageReads;
/** Trusted composition only; no default sender or installed factory. Never selects today's seller. */
final readonly class OwnerPorts
{
    public function __construct(private ?\Closure $factory = null) {}
    /** A page asks once per account. */
    public function forDomain(Domain $domain): ManagementProtocol
    { return AccountPageReads::get(__METHOD__, $domain->server_id.'|'.$domain->registrar_key.'|'.$domain->account_fingerprint, fn () => $this->read($domain)); }
    private function read(Domain $domain): ManagementProtocol
    {
        if (!Accounts::known($domain->registrar_key)) { throw new \DomainException('Unsupported owner setup.'); }
        $account = Account::where('server_id', $domain->server_id)->firstOrFail();
        $binding = AccountBindings::binding($account);
        if ($binding->fingerprint !== $domain->account_fingerprint || $binding->registrarKey !== $domain->registrar_key) { throw new \DomainException('Holding changed.'); }
        $port = $this->factory ? ($this->factory)($binding) : null;
        if (!$port instanceof ManagementProtocol || !$port->bindsTo($binding) || !$port->capabilities()->binding->matches($binding)) { throw new \DomainException('Management unavailable.'); }
        return $port;
    }
}
