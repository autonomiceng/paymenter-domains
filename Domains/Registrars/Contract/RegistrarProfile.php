<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Contract;

use Paymenter\Extensions\Servers\Domains\Data\PrivacyMode;

/** Registrar facts independent of the account, deployment and last successful read. */
final readonly class RegistrarProfile
{
    public const COMMON_DS = ['algorithm'=>[3,5,7,8,10,12,13,14], 'digest_type'=>[1,2]];

    /** @param array<string,int> $contactLimits
     * @param array{algorithm:list<int>,digest_type:list<int>} $dsTypes
     * @param list<string> $basicFamilies Record families returned without extended reads.
     * @param list<string> $weeklyDiscovery Complete reads reusable until a change or the next weekly check.
     */
    public function __construct(
        public string $name, public string $dnsName, public string $registryName, public string $authCodeTo,
        public array $contactLimits, public bool $stateRequired, public array $stateCodeCountries, public array $localPhoneCountries,
        public int $maxNameservers, public array $nameservers, public ?string $dnsSuffix,
        public bool $implicitNameservers, public bool $resetToDefault,
        public bool $transferCustomNameservers,
        public bool $externalPurchaseHosts, public bool $letterEnding,
        public string $nameserverSource, public PrivacyMode $privacy, public array $privacyClosed,
        public array $dnsTypes, public array $dsTypes, public bool $dnsRecordIds, public bool $separateSrv,
        public array $basicFamilies,
        public bool $glueByHost, public bool $ipv4GlueOnly, public array $weeklyDiscovery,
    ) {}

    /** Some DNS services use a whole suffix, others just the listed hosts. */
    public function hostsDns(array $hosts): bool
    {
        return $hosts !== [] && ($this->dnsSuffix === null ? !array_diff($hosts, $this->nameservers)
            : !array_filter($hosts, fn($host) => !str_ends_with($host, $this->dnsSuffix)));
    }

    public function acceptsSuffix(string $host, bool $purchase = false): bool
    {
        return !$this->letterEnding || ($purchase ? !preg_match('/\.[0-9]+$/D',$host)
            : (bool) preg_match('/[a-z]/',substr($host,strrpos($host,'.')+1)));
    }
}
