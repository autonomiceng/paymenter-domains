<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;

use Paymenter\Extensions\Servers\Domains\Data\PrivacyMode;
use Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactDetails;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\RegistrarProfile;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\{PurchaseMapping, RegistrarResult};

final class Profile
{
    private const SUSPENSIONS = ['Suspended (no email verification)'=>'email', 'Suspended (default contact values)'=>'contacts', 'Suspended (both cases)'=>'email'];
    public const WHILE_SUSPENDED = ['discovery', 'contact_profile', 'contacts'];
    public const PRIVACY = PrivacyMode::Free;
    public const NAME = 'NameSilo';
    public const SOURCE = 'namesilo_domain_info';
    public static function verification(RegistrarResult $info): array
    {
        $required=$info->value('private')==='No'
            ? match ($info->value('email_verification_required')) { 'Yes'=>true,'No'=>false,default=>null } : false;
        return ['required'=>$required,'suspension'=>self::SUSPENSIONS[$info->value('status')]??null];
    }
    public static function facts(): RegistrarProfile
    {
        return new RegistrarProfile(
            name: self::NAME, dnsName: 'NameSilo DNSOwl', registryName: 'namesilo', authCodeTo: 'admin', optsOutOfContactLock: true,
            credentialLabels: ['api_key'=>'NameSilo API key'], editableCallLimits: false,
            probeWarning: 'For NameSilo, a successful balance read confirms the key works. It does not confirm who owns the account. Registrar requests and sales stay unchanged.',
            connectionWarning: 'Checks the key with one balance read, then saves it. This does not confirm who owns the account.',
            contactLimits: array_combine(ContactDetails::FIELDS,[32,32,64,128,128,64,64,16,4,128,32]),
            stateRequired: true, stateCodeCountries: ['US','CA'], localPhoneCountries: ['US','CA'], usFields: ['category'=>'usnc','purpose'=>'usap'], describesRegistryFields: false, profileFirst: true, reservesSends: true, pricesImports: false, testTransfersWaitForFunds: false,
            maxNameservers: PurchaseMapping::MAX_NAMESERVERS, nameservers: Dns::DEFAULT_NAMESERVERS,
            dnsSuffix: null, implicitNameservers: false, resetToDefault: false, transferCustomNameservers: true,
            externalPurchaseHosts: true, letterEnding: true,
            nameserverSource: self::SOURCE, privacy: self::PRIVACY, privacyIncluded: true, privacyClosed: ['us','in','tickets','ca','nl','eu','uk','at'],
            dnsTypes: Dns::TYPES, separateSrv: false, forwarding: false, nativeForwarding: true,
            defaultRecord: ['name'=>'_domainconnect','type'=>'TXT','address'=>parse_url(Api\Environment::Live->origin(),PHP_URL_HOST).'/domainconnect'],
            dsTypes: ['algorithm'=>[...RegistrarProfile::COMMON_DS['algorithm'],15,16], 'digest_type'=>[...RegistrarProfile::COMMON_DS['digest_type'],4]],
            renewalByName: true, readsPremiumAtRenewal: false, lateEndings: ['com'], lateLastDay: 25,
            pauseLateOnDifference: true, staffReturnAtCutoff: true, renewalRepeatHours: null, settlesWithAutoRenewOff: true, transferNumber: false, replyNamesOrder: false, rejectedTransferFee: false, history: new OrderProof,
            lateWarning:'First, turn on Block Restorations in API Manager for each '.self::NAME.' account to avoid restore fees. We can’t check this setting.',
            basicFamilies: ['glue'], glueByHost: false, ipv4GlueOnly: true,
        );
    }
}
