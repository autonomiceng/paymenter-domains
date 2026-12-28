<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Enom;

use Paymenter\Extensions\Servers\Domains\Data\PrivacyMode;
use Paymenter\Extensions\Servers\Domains\Management\{Contacts\ContactDetails, Records\DnsRecord};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\RegistrarProfile;

final class Profile
{
    private const DNS_SUFFIX = '.name-services.com';
    public const PRIVACY = PrivacyMode::Paid;
    public const NAME = 'Enom';
    public static function facts(): RegistrarProfile
    {
        return new RegistrarProfile(
            name: self::NAME, dnsName: 'Enom DNS', registryName: 'enom', authCodeTo: 'registrant',
            credentialLabels: ['uid'=>'Enom user ID','token'=>'Enom API token'], editableCallLimits: true,
            contactLimits: array_fill_keys(ContactDetails::FIELDS, ContactDetails::FIELD_LIMIT),
            stateRequired: false, stateCodeCountries: [], localPhoneCountries: [], usFields: ['category'=>'us_nexus','purpose'=>'us_purpose','country'=>'global_cc_us'], describesRegistryFields: true, profileFirst: false, reservesSends: false, pricesImports: true, testTransfersWaitForFunds: true,
            maxNameservers: Registration::MAX_NAMESERVERS, nameservers: array_map(static fn(int $i) => 'dns'.$i.self::DNS_SUFFIX, range(1,5)),
            dnsSuffix: self::DNS_SUFFIX, implicitNameservers: true, resetToDefault: true, transferCustomNameservers: false,
            externalPurchaseHosts: false, letterEnding: false,
            nameserverSource: 'enom_getdns', privacy: self::PRIVACY, privacyIncluded: false, privacyClosed: ['us'],
            dnsTypes: [...DnsRecord::SHARED, 'URL', 'FRAME', 'MXE'], dsTypes: RegistrarProfile::COMMON_DS, separateSrv: true, forwarding: true, nativeForwarding: false,
            renewalByName: false, readsPremiumAtRenewal: true, lateEndings: null, lateLastDay: null,
            pauseLateOnDifference: false, staffReturnAtCutoff: false, renewalRepeatHours: 24, settlesWithAutoRenewOff: false, transferNumber: true, replyNamesOrder: true, rejectedTransferFee: true, history: new OrderProof, testRenewalHistory: ['timezone' => 'America/Los_Angeles', 'lag' => 60, 'retention' => 86400],
            readsSavedDnsOnEdit: true, reportsDailyPurchaseLimits: true,
            verificationSubject: 'IMMEDIATE VERIFICATION required for %s',
            basicFamilies: ['dns','srv','ds','glue'], glueByHost: true, ipv4GlueOnly: false,
        );
    }
}
