<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registration\Execution;
use Paymenter\Extensions\Servers\Domains\Catalogue\OfferState;
use Paymenter\Extensions\Servers\Domains\Models\{Operation,Tld};
use Paymenter\Extensions\Servers\Domains\Dns\CompanyLabels;
use Paymenter\Extensions\Servers\Domains\Management\Records\SiteDnsDefault;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Profiles;
/** Where a new registration's DNS starts, decided once and frozen with its order. Never creates a DNS zone.
 * With hosting for the name, on the same order or already active: the site's nameserver template, because the hosting's server holds the zone.
 * Without hosting, or without a template: the registrar's own nameservers, where the owner can edit records right away. */
final class NewDomainDns
{
    /** Freeze the actual registration payload and its origin together; equality alone never proves a customer choice. */
    public static function capture(string $action,Tld $tld,bool $hosted): array
    {
        if($action!=='register'){return [];}
        if($hosted && ($profile=SiteDnsDefault::profile())){
            return ['nameservers'=>$profile->nameservers,'nameservers_origin'=>['source'=>'site_default',
                'profile_id'=>(int)$profile->id,'profile_revision'=>(int)$profile->revision]];
        }
        $registrar=Profiles::of($tld->registrar_key);
        // An order that names none gets an implicit registrar's own set. A registry that requires nameservers wants them named.
        $implicit=$registrar->implicitNameservers && OfferState::savedFacts($tld->catalogue_facts)?->requiresNameservers!==true;
        return ['nameservers'=>$implicit?[]:$registrar->nameservers,'nameservers_origin'=>['source'=>'registrar']];
    }
    public static function forOperation(Operation $op): array
    { return $op->action==='register'?($op->payload['nameservers'] ?? []):[]; }
    /** Whose nameservers a new domain gets when its owner chooses none, as the customer reads it. */
    public static function label(array $payload): string
    { return ($payload['nameservers_origin']['source']??null)==='site_default'?CompanyLabels::nameservers():'the registrar’s nameservers'; }
}
