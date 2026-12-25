<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registration\Execution;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Offers;
use Paymenter\Extensions\Servers\Domains\Models\{Operation,DnsTemplate};
use Paymenter\Extensions\Servers\Domains\Management\Records\SiteDnsDefault;
use Paymenter\Extensions\Servers\Domains\Staff\Access\AccountPageReads;
/** Site default for new registrations. Never creates a DNS zone.
 * Hosting-plan DNS zones are served by the hosting control panel (Plesk), provisioned by the hosting server
 * extension and never seen by this extension. Nameserver templates only name those nameservers.
 * Registrar DNS (Enom DNS, NameSilo DNSOwl) is used only while a domain points at the registrar's nameservers
 * and stops when the domain transfers out. */
final class NewDomainDns
{
    /** Freeze the actual registration payload and its origin together; equality alone never proves a customer choice. */
    public static function capture(string $action): array
    {
        if($action!=='register' || !($profile=SiteDnsDefault::profile())){return [];}
        return ['nameservers'=>$profile->nameservers,'nameservers_origin'=>['source'=>'site_default',
            'profile_id'=>(int)$profile->id,'profile_revision'=>(int)$profile->revision]];
    }
    /** Captured choices survive site default changes; legacy editable orders may use the current template. */
    public static function forOperation(Operation $op): array
    {
        if($op->action!=='register'){return [];}
        return ($op->payload['nameservers'] ?? []) ?: (self::compatibleProfile($op)?->nameservers ?? []);
    }
    public static function compatibleProfile(Operation $op): ?DnsTemplate
    {
        $profile = AccountPageReads::get(__METHOD__, 'site', static fn () => SiteDnsDefault::profile());
        try { if ($profile) { Offers::purchaseNameservers($op->registrar_key, $profile->nameservers, $op->domain->domain); } }
        catch (\InvalidArgumentException) { return null; }
        return $profile;
    }
}
