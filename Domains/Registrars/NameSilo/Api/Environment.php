<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. See ../LICENSE.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api;

enum Environment: string
{
    case Live = 'live';
    case Sandbox = 'sandbox';

    public function origin(): string
    {
        return match ($this) {
            self::Live => 'https://www.namesilo.com',
            self::Sandbox => 'https://ote.namesilo.com',
        };
    }
    /** OTE's batch route answers these with code 107 "Invalid API operation" (probed 2026-12-16). NameSilo documents that the
     * batch route supports every call, so live keeps it. */
    private const OTE_BATCH_REFUSED = ['contactList', 'contactAdd', 'contactDomainAssociate', 'addPrivacy', 'removePrivacy',
        'dnsListRecords', 'dnsAddRecord', 'dnsUpdateRecord', 'dnsDeleteRecord', 'dnsSecListRecords', 'dnsSecAddRecord', 'dnsSecDeleteRecord'];
    /** NameSilo requires automated work on the batch route. OTE, which has no request limit, sends the calls its batch route refuses to /api. */
    public function route(string $command, bool $background): RequestContext
    {
        return $background && !($this === self::Sandbox && in_array($command, self::OTE_BATCH_REFUSED, true))
            ? RequestContext::Background : RequestContext::Interactive;
    }
    public function url(string $command, bool $background): string
    { return $this->origin().'/'.$this->route($command, $background)->value; }
}
