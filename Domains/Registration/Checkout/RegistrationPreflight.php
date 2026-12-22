<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registration\Checkout;
use Paymenter\Extensions\Servers\Domains\Contracts\SealPreflight;
use Paymenter\Extensions\Servers\Domains\Data\{Action, Capabilities, RequestContext};
use Paymenter\Extensions\Servers\Domains\Operations\{DispatchReadiness, WriteHeld};
use Paymenter\Extensions\Servers\Domains\Operations\Work\BalanceRetries;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{
    AccountBindings, BalanceReads, WriteAcceptance, WriteFeatures, WriteMoney,
};
use Paymenter\Extensions\Servers\Domains\Registration\Execution\{
    AcquisitionSetup, RegistrationProfiles, SetupValidation,
};
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionAuthority, OperationClaims};
/** Fresh bound reads outside locks; the local acceptance is checked again under seal locks. */
final readonly class RegistrationPreflight implements SealPreflight
{
    public function __construct(private AccountBindings $bindings, private WriteFeatures $features, private WriteAcceptance $accepted, private ?RegistrationProfiles $profiles = null) {}
    public function usesPolicy(WriteFeatures $features, WriteAcceptance $accepted, $transport): bool
    {
        return $features === $this->features && $accepted === $this->accepted
            && (!$transport instanceof \Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Registration
                || ($this->profiles && $transport->usesProfiles($this->profiles) && $accepted->usesProfiles($this->profiles)));
    }
    public function inspect(Operation $op, Domain $domain, RequestContext $context): DispatchReadiness
    {
        $ready = $this->inspectFunds($op, $domain, $context);
        AcquisitionAuthority::requirePurchasePrice($op, $ready->cost);
        return $ready;
    }

    /** Return verified reads before evaluating the order's local price authority. */
    public function inspectFunds(Operation $op, Domain $domain, RequestContext $context): DispatchReadiness
    {
        OperationClaims::outside(); $query = OperationClaims::query($op, $domain);
        $this->features->requireEnabled($query->action); ContactSetup::requireReady($op);
        $privacy = $op->payload['privacy'] ?? false; $servers = $op->payload['nameservers'] ?? [];
        if (!is_bool($privacy)) { throw new WriteHeld('order_not_supported'); }
        $registrar = $context->binding->registrarKey;
        try { AcquisitionSetup::validate($domain, $op, $servers, $privacy, $registrar); }
        catch (SetupValidation $error) {
            if ($error->fields === ['nameservers']) { throw new WriteHeld('nameservers_required'); }
            throw new WriteHeld($registrar === 'enom' ? 'order_not_supported' : 'registry_details_unsupported');
        } catch (\DomainException) { throw new WriteHeld('registry_details_unsupported'); }
        $retryBalance = BalanceRetries::probe($op, $this->bindings, $context, Action::Register);
        if ($this->profiles && $context->binding->registrarKey === 'namesilo') {
            $this->accepted->requireCurrent($context->binding, $query, $op, profile: false);
            $this->profiles->prepare($op, $context);
        }
        $capability = $this->accepted->requireCurrent($context->binding, $query, $op);
        $reader = $this->bindings->acquisitionPreflightReader($context->binding, Action::Register);
        $observed = $context->now();
        $availability = $reader->availability($query, $context); $quote = $reader->quote($query, $context); $balance = $retryBalance??BalanceReads::read($reader, $context, 'preflight');
        WriteMoney::requireRead($context->binding, availability: $availability);
        if (!$availability->evidence()->allowsRegistrationTerm($query->years)) { throw new WriteHeld('order_not_supported'); }
        WriteMoney::requireRead($context->binding, price: $quote, balance: $balance);
        WriteMoney::requireAvailable($availability);
        $q = $quote->evidence()->quote; WriteMoney::requireFunds($q, $balance, $query, $observed, $context->now());
        return new DispatchReadiness($context->binding, $query,
            new Capabilities($context->binding, ['register' => $capability]),
            $q->cost, true, false, $observed, min($q->validUntil, $observed->modify('+120 seconds')), OperationClaims::payloadDigest($op));
    }
    public function requireAtSeal(Operation $op, Domain $domain, DispatchReadiness $ready): void
    {
        $this->features->requireEnabled($ready->query->action); ContactSetup::requireReady($op);
        $this->accepted->requireCurrent($ready->binding, OperationClaims::query($op, $domain), $op, true);
    }
}
