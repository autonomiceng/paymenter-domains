<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Enom;

use Paymenter\Extensions\Servers\Domains\Data\{
    AccountBinding, Action, AttemptEvidence, Capabilities, DriverResult, Environment, Query, ReconciliationResult,
    RequestContext, SendState,
};
use Paymenter\Extensions\Servers\Domains\Operations\DispatchSeal;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\TestCatalogue;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Accounts;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\StatusRead;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLive;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\{EnomTestRenewal, EnomTestTransfer};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\ReadCommand;
/** Catalogue reads with separately admitted holding and sealed-attempt observation. */
final readonly class CataloguePreview implements \Paymenter\Extensions\Servers\Domains\Contracts\RegistrarDriver, \Paymenter\Extensions\Servers\Domains\Contracts\AcquisitionPriceReader
{
    public function __construct(private Driver $driver, public bool $allowsReconciliation = false) {}
    public function binding(): AccountBinding { return $this->driver->binding(); }
    public function accountCapabilities(RequestContext $context): Capabilities { return $this->driver->accountCapabilities($context); }
    public function catalogue(RequestContext $context): ReadResult { return $this->driver->catalogue($context); }
    public function bulkPricing(bool $domainPricing, int $years, RequestContext $context): ReadResult { return $this->driver->bulkPricing($domainPricing, $years, $context); }

    public function availability(Query $query, RequestContext $context): DriverResult { return $this->driver->availability($query, $context); }
    public function balance(RequestContext $context): DriverResult
    {
        return $this->allowsReconciliation ? $this->driver->balance($context)
            : throw new \DomainException('Use the separate account balance reader.');
    }
    public function quote(Query $query, RequestContext $context): DriverResult { throw new \DomainException('Preview quotes require saved catalogue prices.'); }
    public function acquisitionQuote(Query $query, RequestContext $context): DriverResult { return $this->driver->acquisitionQuote($query, $context); }
    public function readDomain(string $name, RequestContext $context): DriverResult
    {
        if ($this->renewalReads() || ($this->allowsReconciliation && (new Accounts($this->binding()))->featureAccepted('management'))) {
            return $this->driver->readDomain($name, $context);
        }
        throw new \DomainException('Domain reads require separate deployment composition.');
    }
    private function renewalReads(): bool
    { return $this->allowsReconciliation && EnomTestRenewal::enabled($this->binding()); }
    public function readRenewalDomain(string $name, RequestContext $context): DriverResult
    { return $this->renewalReads() ? $this->driver->readRenewalDomain($name, $context) : throw new \DomainException('Renewal reads require separate deployment composition.'); }
    public function renewalAssessment(Query $query, RequestContext $context): DriverResult
    { return $this->renewalReads() ? $this->driver->renewalAssessment($query, $context) : throw new \DomainException('Renewal reads require separate deployment composition.'); }
    public function confirmRenewalExpiry(string $name, RequestContext $context): bool
    { return $this->renewalReads() && $this->driver->confirmRenewalExpiry($name, $context); }
    public function reconcile(AttemptEvidence $attempt, RequestContext $context, StatusRead $mode = StatusRead::Full): ReconciliationResult
    {
        if (!$this->allowsReconciliation) { throw new \DomainException('Reconciliation reads require separate deployment composition.'); }
        // A sealed attempt that may have been sent can read its domain facts. Reads never settle the charge or result.
        $observation=$attempt->seal===DispatchSeal::Sealed&&$attempt->sendState!==SendState::DefinitelyUnsent;
        $renewal=$attempt->query->action===Action::Renew&&TestCatalogue::enabled($this->binding());
        $transfer=$attempt->query->action===Action::Transfer&&(EnomTestTransfer::enabled($this->binding())||EnomLive::enabled($this->binding(),'catalogue'))&&(ReadCommand::validOrderId($attempt->transferReference)||$observation&&$attempt->transferNumberLost());
        $captured = ReadCommand::validOrderId($attempt->providerReference) && $attempt->executionFacts;
        $history=($attempt->query->action===Action::Register||$renewal)&&$attempt->historyAcceptance?->covers($attempt,$context->now());
        if($attempt->binding->registrarKey!=='enom'||($attempt->binding->environment!==Environment::Test&&!EnomLive::enabled($this->binding(),'catalogue'))
            ||!($attempt->query->action===Action::Register||$renewal||$transfer)||!($captured||$history||$transfer||$observation)){
            throw new \DomainException($renewal?'Captured TEST order or accepted renewal history is required.':'Captured TEST Purchase OrderID is required.');
        }
        $attempt->executionFacts?->requireAttempt($attempt);
        if ($mode === StatusRead::Overdue && (!$transfer || !$observation)) {
            throw new \DomainException('A sealed transfer reference is required.');
        }
        return $this->driver->reconcile($attempt, $context, $mode === StatusRead::Poll ? StatusRead::Full : $mode);
    }
}
