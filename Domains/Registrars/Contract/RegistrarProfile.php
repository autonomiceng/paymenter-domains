<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Contract;

use Paymenter\Extensions\Servers\Domains\Data\PrivacyMode;

/** Registrar facts independent of the account, deployment and last successful read. */
final readonly class RegistrarProfile
{
    public const COMMON_DS = ['algorithm'=>[3,5,7,8,10,12,13,14], 'digest_type'=>[1,2]];

    /** @param array<string,string> $credentialLabels Staff label for each API credential field.
     * @param bool $editableCallLimits Staff can edit the call limits for a login. Otherwise the account shows a breakdown of calls.
     * @param array<string,int> $contactLimits
     * @param array{algorithm:list<int>,digest_type:list<int>} $dsTypes
     * @param list<string> $basicFamilies Record families returned without extended reads.
     * @param ?int $renewalRepeatHours Hours a finished renewal blocks the next one of the same domain.
     * @param bool $settlesWithAutoRenewOff A purchase settles only once the registrar's own auto-renew reads off.
     * @param bool $transferNumber A transfer reply carries the transfer's own number, which its status and rejection cite. Without one, a transfer is named by its domain and its billing order.
     * @param bool $replyNamesOrder A purchase reply can carry its order number, even when its result is unknown. Without that, or when none came back, only the order list or the registrar's support can place an order.
     * @param bool $rejectedTransferFee A rejected transfer can leave one charge, which proves neither finality nor a refund.
     * @param bool $profileFirst An order needs a contact profile saved at the registrar before its purchase is sent.
     * @param bool $reservesSends Every write runs inside the registrar's saved send reservation, which alone proves a stopped write unsent. Without one, only the attempt's unspent send grant proves it.
     * @param bool $pricesImports The registrar quotes the renewal price for an owned name. Without that, staff confirm the standard price of an imported domain before it gets a renewal invoice.
     * @param bool $testTransfersWaitForFunds A TEST transfer draws on TEST funds that can run short, so it waits for them as a registration does.
     * @param array<string,string> $usFields The registrar's own names for a .us order's category, purpose and, where it takes one, country.
     * @param bool $describesRegistryFields Its registry field list describes each field and its options. Otherwise the list is the bare field names.
     * @param bool $readsSavedDnsOnEdit While other nameservers answer, opening the editor fetches the saved lists.
     * @param bool $reportsDailyPurchaseLimits A local refusal identifies the daily call or spending limit before a purchase is sent.
     * @param ?array $testRenewalHistory Order history values staff may accept from a held TEST renewal. Synthetic, never measured, so never Live.
     */
    public function __construct(
        public string $name, public string $dnsName, public string $registryName, public string $authCodeTo, public array $credentialLabels, public bool $editableCallLimits,
        public array $contactLimits, public bool $stateRequired, public array $stateCodeCountries, public array $localPhoneCountries,
        public int $maxNameservers, public array $nameservers, public ?string $dnsSuffix,
        public bool $implicitNameservers, public bool $resetToDefault, public bool $transferCustomNameservers,
        public bool $externalPurchaseHosts, public bool $letterEnding,
        public string $nameserverSource, public PrivacyMode $privacy, public bool $privacyIncluded, public array $privacyClosed,
        public array $dnsTypes, public array $dsTypes, public bool $separateSrv, public bool $forwarding, public bool $nativeForwarding,
        public bool $renewalByName, public bool $readsPremiumAtRenewal, public ?array $lateEndings, public ?int $lateLastDay,
        public bool $pauseLateOnDifference, public bool $staffReturnAtCutoff, public ?int $renewalRepeatHours, public bool $settlesWithAutoRenewOff,
        public bool $transferNumber, public bool $replyNamesOrder, public bool $rejectedTransferFee, public OrderHistory $history, public array $usFields, public bool $describesRegistryFields, public bool $profileFirst, public bool $reservesSends, public bool $pricesImports, public bool $testTransfersWaitForFunds,
        public array $basicFamilies, public bool $glueByHost, public bool $ipv4GlueOnly, public ?string $lateWarning = null, public ?array $defaultRecord=null, public ?array $testRenewalHistory = null,
        public ?string $probeWarning = null, public ?string $connectionWarning = null, public ?string $verificationSubject = null,
        public bool $readsSavedDnsOnEdit = false, public bool $reportsDailyPurchaseLimits = false, public bool $optsOutOfContactLock = false,
    ) {}

    /** Null endings and day defer to the registrar's fresh per-TLD lifecycle and exact expiry instant. */
    public function lateUntil(string $expiry): ?\DateTimeImmutable
    {
        return $this->lateLastDay === null ? null
            : (new \DateTimeImmutable($expiry.'T00:00:00Z'))->modify('+'.($this->lateLastDay + 1).' days');
    }

    public function allowsLate(string $tld, string $expiry, \DateTimeImmutable $now): bool
    {
        return ($this->lateEndings === null || in_array($tld, $this->lateEndings, true))
            && (($until = $this->lateUntil($expiry)) === null || $now < $until);
    }

    public function spare(array $rows): bool
    { return !$rows || $this->defaultRecord && count($rows)===1 && !array_diff_assoc($this->defaultRecord,reset($rows)); }
    /** Some DNS services use a whole suffix, others just the listed hosts. */
    public function hostsDns(array $hosts): bool
    {
        return $hosts !== [] && ($this->dnsSuffix === null ? !array_diff($hosts, $this->nameservers)
            : !array_filter($hosts, fn($host) => !str_ends_with($host, $this->dnsSuffix)));
    }
    /** Nobody signs the registrar's own DNS, so one of its nameservers in a set is enough for a DS record to break the answers from it. */
    public function unsigned(array $hosts): bool
    { return (bool) array_filter($hosts, fn($host) => $this->hostsDns([$host])); }

    public function acceptsSuffix(string $host, bool $purchase = false): bool
    {
        return !$this->letterEnding || ($purchase ? !preg_match('/\.[0-9]+$/D',$host)
            : (bool) preg_match('/[a-z]/',substr($host,strrpos($host,'.')+1)));
    }
}
