<?php
// Enom 444f31c TransferOrders::assertReady; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Transfer\Input;
use Paymenter\Extensions\Servers\Domains\Contracts\{SealPreflight, TransferProtocol};
use Paymenter\Extensions\Servers\Domains\Data\{Action, Capabilities, RequestContext};
use Paymenter\Extensions\Servers\Domains\Operations\{DispatchReadiness, WriteHeld};
use Paymenter\Extensions\Servers\Domains\Operations\Work\BalanceRetries;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{
    AccountBindings, BalanceReads, WriteAcceptance, WriteFeatures, WriteMoney,
};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{ContactSetup, SaleSelection};
use Paymenter\Extensions\Servers\Domains\Registration\Execution\RegistrationProfiles;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionAuthority, OperationClaims};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{Offers, Profiles};
/** Both observations are unlocked. The second immediately precedes the seal and local consumption. */
final readonly class TransferPreflight implements SealPreflight
{
    public function __construct(private AccountBindings $bindings, private WriteFeatures $features, private WriteAcceptance $accepted,
        private TransferPrecheck $precheck, private ?RegistrationProfiles $profiles = null) {}
    public function usesPolicy(WriteFeatures $features, WriteAcceptance $accepted, $transport): bool
    {
        return $features === $this->features && $accepted === $this->accepted
            && $transport instanceof TransferProtocol && $transport->usesProfilePolicy($this->profiles, $accepted);
    }
    public function readNameservers(Operation $op, \DateTimeImmutable $now): Operation { return TransferNameservers::read($op, $this->precheck, $now); }
    private static function selection(Operation $op, Domain $d): SaleSelection
    { return new SaleSelection($d->tld, (int) $op->server_id, $op->registrar_key, $op->account_fingerprint, 0, $op->action, $op->term, 'USD', 0, 0); }
    /** With $earlier, what this read of the registry leaves out stands as the read before it had it. */
    public function inspect(Operation $op, Domain $domain, RequestContext $context, ?DispatchReadiness $earlier = null): DispatchReadiness
    {
        $ready = $this->inspectFunds($op, $domain, $context, $earlier?->transfer);
        AcquisitionAuthority::requirePurchasePrice($op, $ready->cost);
        return $ready;
    }

    /** Return verified reads before evaluating the order's local price authority. */
    public function inspectFunds(Operation $op, Domain $domain, RequestContext $context, ?array $earlier = null): DispatchReadiness
    {
        OperationClaims::outside(); $query = OperationClaims::query($op, $domain); $this->features->requireEnabled(Action::Transfer);
        if ($query->action !== Action::Transfer || $query->years !== 1 || !TransferInputs::validCode($op->payload['epp'] ?? null)) { throw new \DomainException('Transfer inputs incomplete.'); }
        $retryBalance = BalanceRetries::probe($op, $this->bindings, $context, Action::Transfer);
        ContactSetup::requireReady($op); $privacy = $op->payload['privacy'] ?? false; $servers = $op->payload['nameservers'] ?? [];
        if (!is_bool($privacy)) { throw new WriteHeld('order_not_supported'); }
        $kept = TransferNameservers::kept($op); $profile = Profiles::of($context->binding->registrarKey);
        if ($profile?->transferCustomNameservers === false) {
            // Source PreConfig=0 keeps existing DNS; custom DNS/privacy need separate correction authority.
            if ($privacy || $servers) { throw new WriteHeld('order_not_supported'); }
        } else {
            Offers::purchaseInput($context->binding->registrarKey, $domain->domain, $domain->tld,
                $op->payload['registry'] ?? null, $query->years, $privacy, $kept ? $profile->nameservers : $servers, $op->payload['epp']);
            if (!$this->profiles) { throw new WriteHeld('contact_profile_proof_required'); }
            $this->accepted->requireCurrent($context->binding, $query, $op, profile: false);
            if (!$this->profiles->hasProof($op)) { $this->profiles->prepare($op, $context); }
        }
        $capability = $this->accepted->requireCurrent($context->binding, $query, $op);
        $reader = $this->bindings->acquisitionPreflightReader($context->binding, Action::Transfer);
        $observed = $context->now(); $transfer = $this->precheck->check($query->name, self::selection($op, $domain), $reader, $context);
        // The date proves the added year, so one that only the earlier read saw is still needed.
        if ($transfer['base_expiry'] === null && isset($earlier['base_expiry'])) { $transfer = [...$transfer, ...array_intersect_key($earlier, ['base_expiry' => 0, 'rdap_unchecked' => 0])]; }
        // The newest usable list goes, with or without a date: this read, the earlier one, the one saved before the claim. Without any, nothing is sent.
        if ($kept) { $servers = TransferNameservers::usable($op, $transfer['nameservers']) ?? $earlier['nameservers'] ?? TransferNameservers::saved($op) ?? throw new WriteHeld('nameservers_required'); }
        unset($transfer['nameservers']); if ($servers) { $transfer['nameservers'] = $servers; }
        $quote = $reader->quote($query, $context); $balance = $retryBalance??BalanceReads::read($reader, $context, 'preflight');
        WriteMoney::requireRead($context->binding, price: $quote, balance: $balance);
        $q = $quote->evidence()->quote; WriteMoney::requireFunds($q, $balance, $query, $observed, $context->now());
        return new DispatchReadiness($context->binding, $query, new Capabilities($context->binding, ['transfer' => $capability]),
            $q->cost, true, false, $observed, min($q->validUntil, $observed->modify('+120 seconds')), OperationClaims::payloadDigest($op),
            [...$transfer, 'premium' => false, 'privacy' => $privacy, 'name' => $query->name, 'years' => 1, 'cost' => ['amount' => $q->cost->amount, 'currency' => 'USD']]);
    }
    public function requireAtSeal(Operation $op, Domain $domain, DispatchReadiness $ready): void
    {
        $this->features->requireEnabled(Action::Transfer); ContactSetup::requireReady($op);
        $this->accepted->requireCurrent($ready->binding, OperationClaims::query($op, $domain), $op, true);
        if (!$ready->transfer || $ready->transfer['rules'] !== TransferPrecheck::rules(self::selection($op, $domain), true)) { throw new \DomainException('Transfer rules changed.'); }
    }
}
