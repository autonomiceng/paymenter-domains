<?php
// Adapted from autonomiceng/paymenter-enom 444f31c; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Enom;

use Paymenter\Extensions\Servers\Domains\Catalogue\TermSupport;
use Paymenter\Extensions\Servers\Domains\Contracts\RegistrarDriver;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Action, AttemptEvidence, Capabilities, Capability, CostUnit, Discrepancy, Disposition, DomainSnapshot,
    DriverResult, Evidence, ExpiryPrecision, Money, NameserverEvidence, Query, QuoteEvidence, ReconciliationResult, RenewalStatus, TransferStatus, RejectionBasis, RequestContext, ResultReason, SendState, Support};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{CanonicalName, PriceSource, StatusRead};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\{ProtocolResult, ReadCommand};
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\ReconciliationEvidence;

/** Named read adapter only; no admission, charging, persistence or account adoption. */
final class Driver implements RegistrarDriver, \Paymenter\Extensions\Servers\Domains\Contracts\AcquisitionPriceReader
{
    /** Its price sync gives each TLD's restore cost, and the renewal is charged on top. */
    public const RESTORE = ['default' => '250.00', 'costs' => [], 'includes_year' => false];
    private array $suffixes;
    public function __construct(private readonly ReadAdapter $client, array $suffixes, private readonly int $priceMaxAgeSeconds = 300)
    {
        if ($priceMaxAgeSeconds < 1 || $priceMaxAgeSeconds > 86400) { throw new \InvalidArgumentException('Invalid local price freshness policy.'); }
        foreach ($suffixes as $tld) { if (!is_string($tld)) { throw new \InvalidArgumentException('Invalid ending.'); } Catalogue::tld($tld); }
        $this->suffixes = array_values(array_unique($suffixes));
    }

    public function binding(): AccountBinding { return $this->client->binding; }
    public function accountCapabilities(#[\SensitiveParameter] RequestContext $context): Capabilities
    {
        $this->binding()->requireMatch($context->binding);
        // Provider-wide paid privacy semantics survive; eligibility is a separate per-TLD read.
        return new Capabilities($this->binding(), [], Profile::PRIVACY);
    }
    public static function flag(mixed $value): ?bool
    {
        return is_string($value) ? match (strtolower($value)) { '1', 'true', 'yes' => true, '0', 'false', 'no' => false, default => null } : null;
    }
    /** Enom sends this setting under two names. Unknown when they disagree. */
    public static function autoRenew(ProtocolResult $renew): ?bool
    {
        if ($renew->status !== 'success') { return null; }
        $auto = self::flag($renew->value('auto-renew', $renew->value('renewname')));
        if ($renew->value('auto-renew') !== null && $renew->value('renewname') !== null && self::flag($renew->value('renewname')) !== $auto) { return null; }
        return $auto;
    }
    private function read(ReadCommand $command, array $parameters, #[\SensitiveParameter] RequestContext $context): ProtocolResult
    {
        $this->binding()->requireMatch($context->binding);
        try { return $this->client->read($command, $parameters, $context); }
        catch (\RuntimeException $error) { $context->requireReadSuccess($error); return new ProtocolResult('unknown', 'context_refused'); }
    }
    private function parts(string $name): array
    {
        CanonicalName::requireCanonical($name); $parts = CanonicalName::parse($name, $this->suffixes);
        return ['SLD' => $parts['sld'], 'TLD' => $parts['tld']];
    }
    private function result(?array $facts): ReadResult { return new ReadResult($this->binding(), $facts === null ? 'unknown' : 'success', $facts ?? []); }
    public function balance(#[\SensitiveParameter] RequestContext $context): DriverResult
    {
        $reply = $this->read(ReadCommand::Balance, [], $context);
        if ($reply->status !== 'success') { return $this->neutral($reply); }
        $balance = Balance::read($reply);
        if ($balance === null) { return $this->neutral(new ProtocolResult('unknown', 'invalid_payload')); }
        return $this->neutral($reply, new Evidence(balance: $balance));
    }
    public function catalogue(#[\SensitiveParameter] RequestContext $context): ReadResult
    {
        $names = Catalogue::names($this->read(ReadCommand::Tlds, [], $context));
        return $this->result($names === null ? null : ['tlds' => $names]);
    }
    /** Observation only: bulk reseller fields are not accepted cost evidence yet. */
    public function bulkPricing(bool $domainPricing, int $years, RequestContext $context): ReadResult
    {
        $started = hrtime(true);
        $reply = $this->read($domainPricing ? ReadCommand::DomainPricing : ReadCommand::RetailPricing,
            ($domainPricing ? ['UseQtyEngine' => 1] : ['TLDOnly' => 1]) + ['Years' => $years], $context);
        $rows = BulkPricing::rows($reply);
        return $this->result($rows === null ? null : ['rows' => $rows, 'response_bytes' => $reply->responseBytes,
            'seconds' => (hrtime(true) - $started) / 1000000000, 'max_period' => $reply->value('maxperiod')]);
    }
    public function tldCapabilities(string $tld, #[\SensitiveParameter] RequestContext $context): ReadResult
    {
        Catalogue::tld($tld);
        return $this->result(Catalogue::details($this->read(ReadCommand::TldInfo, ['TLD' => $tld], $context), $tld, $this->binding()));
    }
    public function registrySchema(string $tld, #[\SensitiveParameter] RequestContext $context): ReadResult
    {
        Catalogue::tld($tld); $reply = $this->read(ReadCommand::Attributes, ['TLD' => $tld], $context);
        if ($reply->status !== 'success') { return $this->result(null); }
        try { $schema = RegistryFields::normalize($reply); }
        catch (\Throwable) { return $this->result(null); }
        return $this->result(['fields' => $schema, 'supported' => RegistryFields::supported($schema)]);
    }
    /** Selected-term annual account rate; only explicit disablement means no price. */
    public function productPrice(string $tld, string $action, int $years, #[\SensitiveParameter] RequestContext $context): ReadResult
    {
        $price = $this->readProductPrice($tld, $action, $years, $context);
        return $price instanceof ReadResult ? $price : $this->result(null);
    }

    private function readProductPrice(string $tld, string $action, int $years, #[\SensitiveParameter] RequestContext $context): ReadResult|DriverResult
    {
        Catalogue::tld($tld);
        $type = match ($action) { 'register' => 10, 'renew' => 16, 'transfer' => 19, default => throw new \InvalidArgumentException('Invalid price action.') };
        if ($years < 1 || $years > 10) { throw new \InvalidArgumentException('Invalid price term.'); }
        $reply = $this->read(ReadCommand::ProductPrice, ['TLD' => $tld, 'ProductType' => $type, 'Years' => Pricing::bracket($years)], $context);
        if ($reply->status !== 'success') { return $this->neutral($reply); }
        $enabled = $reply->value('productprice.productenabled'); $price = $reply->value('productprice.price');
        if (is_string($enabled) && in_array(strtolower($enabled), ['false', '0'], true)) {
            return new ReadResult($this->binding(), 'no_price');
        }
        // Malformed replies, including unsupported precision, retain prior costs.
        if (is_string($price) && preg_match('/^[0-9]+\.[0-9]{5,}$/D', $price)) { return $this->result(null); }
        $currency = $reply->value('productprice.currency');
        if ($currency !== null && (!is_string($currency) || strtoupper($currency) !== 'USD')) { return $this->result(null); }
        if (!is_string($enabled) || !in_array(strtolower($enabled), ['true', '1'], true) || !is_string($price) || Pricing::annual($price) === null) {
            return $this->result(null);
        }
        return $this->result(['tld' => $tld, 'action' => $action, 'years' => $years, 'price' => $price]);
    }
    public function availability(Query $query, #[\SensitiveParameter] RequestContext $context): DriverResult
    {
        if (!in_array($query->action, [Action::Register, Action::Transfer], true) || ($query->action === Action::Transfer && $query->years !== 1)) { return $this->unsupported($context); }
        $parts = $this->parts($query->name);
        $reply = $this->read(ReadCommand::Check, $parts + ['Version' => 2, 'IncludePrice' => 1, 'IncludeProperties' => 1, 'IncludeEAP' => 1], $context);
        if ($reply->status !== 'success') { return $this->neutral($reply); }
        $row = $reply->value('domains.domain');
        if (is_array($row) && array_is_list($row)) { $row = count($row) === 1 ? $row[0] : null; }
        if ($reply->status !== 'success' || !is_array($row) || !is_string($row['name'] ?? null) || strtolower($row['name']) !== $query->name || !in_array($row['rrpcode'] ?? null, ['210', '211'], true)) {
            return $this->neutral(new ProtocolResult('unknown', 'invalid_payload'));
        }
        // Name-specific Check restrictions override the account/TLD catalogue. Missing bounds
        // retain the source 1..10 defaults; malformed or conflicting evidence is unknown.
        $properties = $row['properties'] ?? [];
        if ($properties === '') { $properties = []; }
        if (!is_array($properties) || ($properties !== [] && array_is_list($properties))) { return $this->neutral(new ProtocolResult('unknown', 'invalid_payload')); }
        $registrationTerms = null;
        if ($query->action === Action::Register) {
            $min = $properties['minregyear'] ?? '1'; $max = $properties['maxregyear'] ?? '10';
            if (!is_string($min) || !is_string($max) || !preg_match('/^(?:[1-9]|10)$/D', $min)
                || !preg_match('/^(?:[1-9]|10)$/D', $max) || (int) $min > (int) $max) {
                return $this->neutral(new ProtocolResult('unknown', 'invalid_payload'));
            }
            $registrationTerms = new Capability(Support::Supported, range((int) $min, (int) $max));
        }
        // Premium includes platinum/EAP; missing any exclusion flag remains unknown.
        $flags = array_map(self::flag(...), [$row['ispremium'] ?? null, $row['isplatinum'] ?? null, $row['iseap'] ?? null]);
        $premium = in_array(true, $flags, true) ? true : (in_array(null, $flags, true) ? null : false);
        // A missing or unreadable Transferable stays unknown: only a stated no is a negative.
        return $this->neutral($reply, new Evidence(available: $query->action === Action::Transfer ? ($row['rrpcode'] === '211' ? self::flag($properties['transferable'] ?? null) : false) : $row['rrpcode'] === '210', premium: $premium, registrationTerms: $registrationTerms));
    }
    /** @return array{Api\ProtocolResult, array, ?DomainSnapshot} Fresh account ownership proof before private reads. */
    private function identity(string $name, #[\SensitiveParameter] RequestContext $context): array
    {
        $parts = $this->parts($name); $reply = $this->read(ReadCommand::Info, $parts, $context);
        if ($reply->status !== 'success') { return [$reply, $parts, null]; }
        $domain = Identity::read($this->binding(), $name, $parts, $reply);
        if ($domain) { $context->sawDomain($domain); }
        return [$domain === null ? new ProtocolResult('unknown', 'invalid_payload') : $reply, $parts, $domain];
    }

    public function readDomain(string $name, #[\SensitiveParameter] RequestContext $context): DriverResult
    { return $this->domainFrom($name, $this->identity($name, $context), $context); }
    private function domainFrom(string $name, array $identity, #[\SensitiveParameter] RequestContext $context): DriverResult
    {
        [$reply, $parts, $domain] = $identity;
        if ($domain?->owned !== true) { return $this->neutral($reply, new Evidence(domain: $domain)); }
        $renew = $this->read(ReadCommand::Renewal, $parts, $context);
        if ($renew->status !== 'success') { return $this->neutral($renew, new Evidence(domain: $domain)); }
        $lock = $this->read(ReadCommand::Lock, $parts, $context);
        if ($lock->status !== 'success') { return $this->neutral($lock, new Evidence(domain: $domain)); }
        $privacy = $this->read(ReadCommand::Privacy, $parts, $context);
        if ($privacy->status !== 'success') { return $this->neutral($privacy, new Evidence(domain: $domain)); }
        $auto = self::autoRenew($renew);
        $privacyFlag = self::flag($privacy->value('getwppsinfo.wppsenabled'));
        $allowed = self::flag($privacy->value('getwppsinfo.wppsallowed')); $exists = self::flag($privacy->value('getwppsinfo.wppsexists'));
        if ($allowed === null || $exists === null || ($privacyFlag === true && (!$allowed || !$exists))) { $privacyFlag = null; }
        $nameservers = $context->readNameservers ? $this->read(ReadCommand::Nameservers, $parts, $context) : null;
        if ($nameservers?->status === 'success') {
            $context->retainObservationReplies($name, [
                ReadCommand::Info->value => $reply, ReadCommand::Nameservers->value => $nameservers,
                ReadCommand::Renewal->value => $renew, ReadCommand::Lock->value => $lock, ReadCommand::Privacy->value => $privacy,
            ]);
        }
        $snapshot = new DomainSnapshot($this->binding(), $name, true, $domain->expiry, $auto,
            $privacyFlag, self::flag($lock->value('reg-lock')), $domain->providerReference,
            nameservers: $nameservers ? self::readNameservers($nameservers, $context->now()) : null);
        return $this->neutral($reply, new Evidence(domain: $snapshot));
    }
    public function readRenewalDomain(string $name, #[\SensitiveParameter] RequestContext $context): DriverResult
    { return $this->renewalDomainFrom($name, $this->identity($name, $context), $context); }
    private function renewalDomainFrom(string $name, array $identity, #[\SensitiveParameter] RequestContext $context): DriverResult
    {
        [$reply, $parts, $domain] = $identity;
        if ($domain?->owned !== true) { return $this->neutral($reply, new Evidence(domain: $domain)); }
        $renew = $this->read(ReadCommand::Renewal, $parts, $context);
        if ($renew->status !== 'success') { return $this->neutral($renew, new Evidence(domain: $domain)); }
        $snapshot = new DomainSnapshot($this->binding(), $name, true, $domain->expiry, self::autoRenew($renew),
            providerReference: $domain->providerReference);
        return $this->neutral($reply, new Evidence(domain: $snapshot));
    }
    public function confirmRenewalExpiry(string $name, RequestContext $context): bool
    { return $this->expiry($name, $context)->status === 'success'; }

    public function expiry(string $name, #[\SensitiveParameter] RequestContext $context, ?string $termDay = null): ReadResult
    {
        [, $parts, $domain] = $this->identity($name, $context);
        if ($domain?->owned !== true) { return $this->result(null); }
        $reply = $this->read(ReadCommand::Expiry, $parts, $context);
        $expiry = Expiry::read($reply);
        if ($expiry !== null) { $context->sawDomain(new DomainSnapshot($this->binding(), $name, true, $expiry, providerReference: $domain->providerReference)); }
        // Keep even a conflicting observation above to prevent another send. Only agreement proves completion.
        if (!Expiry::same($domain->expiry, $expiry)) { return $this->result(null); }
        $verified = $domain->expiry->precision === ExpiryPrecision::Instant ? $domain->expiry : $expiry;
        // Rounding can straddle UTC midnight. Use an observed instant on the exact term day, never an adjacent day as a substitute.
        if ($expiry->precision === ExpiryPrecision::Instant && substr($verified->value, 0, 10) !== $termDay
            && substr($expiry->value, 0, 10) === $termDay) {
            $verified = $expiry;
        }
        return $this->result(['name' => $name, 'owned' => true, 'provider_reference' => $domain->providerReference, 'expiry' => $verified]);
    }
    public function contacts(string $name, #[\SensitiveParameter] RequestContext $context): ReadResult
    {
        [, $parts, $domain] = $this->identity($name, $context);
        if ($domain?->owned !== true) { return $this->result(null); }
        $contacts = Contacts::read($this->read(ReadCommand::Contacts, $parts, $context));
        return $this->result($contacts === null ? null : ['name' => $name, 'owned' => true, 'provider_reference' => $domain->providerReference] + $contacts);
    }
    /** Only named, validated read paths may acknowledge; never financial evidence. */
    private function neutral(ProtocolResult $reply, Evidence $facts = new Evidence): DriverResult
    {
        if ($facts->charge !== null || $facts->quote !== null || $facts->candidates) { throw new \LogicException('Invalid read evidence.'); }
        return $reply->status === 'success'
            ? new DriverResult($this->binding(), Disposition::Accepted, SendState::Sent, ResultReason::Acknowledged, $facts)
            : new DriverResult($this->binding(), Disposition::Unknown, in_array($reply->code, ['transport', 'context_refused'], true)
                ? SendState::PossiblySent : SendState::Sent, $reply->code === 'domain_not_in_account' ? ResultReason::Unverified : ResultReason::Unresolved, $facts, registrarCode:preg_match('/^[0-9]{3,9}$/D',(string)$reply->code)?(string)$reply->code:null);
    }
    private function unsupported(#[\SensitiveParameter] RequestContext $context): DriverResult
    {
        $this->binding()->requireMatch($context->binding);
        return new DriverResult($this->binding(), Disposition::Rejected, SendState::DefinitelyUnsent, ResultReason::Unsupported, rejectionBasis: RejectionBasis::DefinitelyUnsent);
    }
    public function quote(Query $query, #[\SensitiveParameter] RequestContext $context): DriverResult
    {
        if ($query->action === Action::Renew) { return $this->renewalAssessment($query, $context); }
        return $this->acquisitionQuote($query, $context);
    }

    /** Account price for acquisition and its future annual renewal, without owned-domain reads. */
    public function acquisitionQuote(Query $query, #[\SensitiveParameter] RequestContext $context): DriverResult
    {
        if ($query->action === Action::Transfer && $query->years !== 1) { return $this->unsupported($context); }
        $parts = $this->parts($query->name);
        $price = $this->productPrice($parts['TLD'], $query->action->value, $query->years, $context);
        $quote = $this->productQuote($query, $price, $context);
        if (!$quote) { return $this->neutral(new ProtocolResult('unknown', 'price_unconfirmed')); }
        // Account/TLD price is advisory: it proves neither ordinary-name nor availability eligibility.
        return new DriverResult($this->binding(), Disposition::Accepted, SendState::Sent, ResultReason::Acknowledged, new Evidence(quote: $quote));
    }

    private function productQuote(Query $query, ReadResult $price, #[\SensitiveParameter] RequestContext $context): ?QuoteEvidence
    {
        $annual = Pricing::annual($price->facts()['price'] ?? null);
        if ($annual === null || $annual === '0.0000') { return null; }
        return new QuoteEvidence($query, Pricing::total($annual, $query->years), CostUnit::TermTotal,
            PriceSource::EnomProductPrice->value, $now = $context->now(), $now->modify('+'.$this->priceMaxAgeSeconds.' seconds'));
    }

    public function renewalAssessment(Query $query, #[\SensitiveParameter] RequestContext $context): DriverResult
    {
        if ($query->action !== Action::Renew) { return $this->unsupported($context); }
        [$reply, $parts, $domain] = $this->identity($query->name, $context);
        if ($domain?->owned !== true) { return $this->neutral($reply, new Evidence(domain: $domain)); }
        $extend = $this->read(ReadCommand::RenewalInfo, $parts, $context);
        if ($extend->status !== 'success') { return $this->neutral($extend); }
        $now = $context->now(); $expired = null; $lifecycle = null; $bracket = null;
        if ($domain->expiry?->precision === ExpiryPrecision::Instant && new \DateTimeImmutable($domain->expiry->value) <= $now) {
            $expired = $this->read(ReadCommand::Expired, [], $context);
        }
        // The term and the domain's state decide first. Prices and TLD details are read only for a renewal that can still go.
        $status = Renewal::standing($query, $domain, $reply, $extend, $expired, $now);
        if ($status === RenewalStatus::Unknown && $expired !== null && $expired->status !== 'success') { return $this->neutral($expired); }
        if (!in_array($status, [RenewalStatus::Ordinary, RenewalStatus::Grace], true)) {
            return new DriverResult($this->binding(), Disposition::Accepted, SendState::Sent, ResultReason::Acknowledged, new Evidence(domain: $domain, renewal: $status));
        }
        $check = $this->read(ReadCommand::Check, $parts + ['Version' => 2, 'IncludePrice' => 1, 'IncludeProperties' => 1, 'IncludeEAP' => 1], $context);
        if ($check->status !== 'success') { return $this->neutral($check); }
        if ($status === RenewalStatus::Grace) {
            $lifecycle = $this->read(ReadCommand::TldInfo, ['TLD'=>$parts['TLD']], $context);
            if ($lifecycle->status !== 'success') { return $this->neutral($lifecycle); }
        } elseif ($query->years > 1) {
            $price = $this->readProductPrice($parts['TLD'], $query->action->value, $query->years, $context);
            if ($price instanceof ReadResult) { $bracket = $this->productQuote($query, $price, $context); }
            else { return $price; }
        }
        return new DriverResult($this->binding(), Disposition::Accepted, SendState::Sent, ResultReason::Acknowledged,
            Renewal::assess($query, $domain, $status, $extend, $check, $now, $now->modify('+'.$this->priceMaxAgeSeconds.' seconds'), $lifecycle, $parts['TLD'], $bracket));
    }
    /** Actual charge read for an original attempt plus retained successful execution, never a purchase path. */
    public function orderCharge(AttemptEvidence $attempt, #[\SensitiveParameter] \Paymenter\Extensions\Servers\Domains\Operations\PersistedExecution $execution,
        #[\SensitiveParameter] RequestContext $context): DriverResult
    {
        $this->binding()->requireMatch($context->binding); $this->binding()->requireMatch($attempt->binding);
        $id = $attempt->providerReference;
        if (!ReadCommand::validOrderId($id)) { return $this->neutral(new ProtocolResult('unknown', 'order_unconfirmed')); }
        $order = $this->read(ReadCommand::Order, ['OrderID' => $id], $context);
        $candidate = OrderCharge::read($attempt, $execution, $order);
        if (!$candidate) { return $this->neutral(new ProtocolResult('unknown', 'order_unconfirmed')); }
        $context->sawCandidate($candidate);
        $expected = $attempt->expectedCharge;
        $difference = $expected && ($expected->currency !== 'USD' || rtrim(rtrim($expected->amount, '0'), '.') !== rtrim(rtrim($candidate->charge->amount, '0'), '.'));
        return new DriverResult($this->binding(), $difference ? Disposition::AcceptedWithDiscrepancy : Disposition::Accepted,
            SendState::Sent, $difference ? ResultReason::Fallback : ResultReason::Acknowledged,
            new Evidence(charge: $candidate->charge, candidates: [$candidate], billZoneSample: OrderCharge::billZoneSample($attempt, $order)), $difference ? [Discrepancy::Charge] : []);
    }
    private function transferStatus(AttemptEvidence $attempt,RequestContext $context): TransferStatus
    {
        if($attempt->query->action===Action::Transfer && ReadCommand::validOrderId($attempt->transferReference)){
            $status = TransferState::read($attempt,$this->read(ReadCommand::Transfer,['TransferOrderID'=>$attempt->transferReference],$context));
            $context->sawTransfer($status, $attempt->transferReference);
            return $status;
        }
        return TransferStatus::Unknown;
    }
    /** The attempt with its order number and status once Enom proves which order is ours, else unchanged and Unknown. A known status also proves the order holds our domain alone. */
    private function findTransfer(AttemptEvidence $attempt, RequestContext $context): array
    {
        $asked = $context->now();
        $list = $this->read(ReadCommand::TransferOrders, $this->parts($attempt->query->name), $context);
        $row = TransferState::sentOrder($attempt, $list, $asked, $context->now());
        if (!$row) { return [$attempt, TransferStatus::Unknown]; }
        $found = $attempt->withTransferReference($row['transferorderid']);
        $order = $this->read(ReadCommand::Transfer, ['TransferOrderID' => $row['transferorderid']], $context);
        $status = TransferState::read($found, $order);
        return $status !== TransferStatus::Unknown && $order->value('transferorder.ordertypeid') === '1'
            && $order->value('transferorder.orderdate') === $row['orderdate'] ? [$found, $status] : [$attempt, TransferStatus::Unknown];
    }
    public function reconcile(AttemptEvidence $attempt, #[\SensitiveParameter] RequestContext $context, StatusRead $mode = StatusRead::Full): ReconciliationResult
    {
        $this->binding()->requireMatch($context->binding); $this->binding()->requireMatch($attempt->binding);
        $original = $attempt; $transfer = null;
        if ($attempt->transferNumberLost()) { [$attempt, $transfer] = $this->findTransfer($attempt, $context); }
        if ($attempt->transferNumberLost()) { $mode = StatusRead::Overdue; } // Without the number, stop at its unknown status.
        $transfer ??= $mode === StatusRead::Full ? null : $this->transferStatus($attempt, $context);
        if ($transfer !== null && $mode->statusOnly($transfer)) {
            return new ReconciliationResult($original,new DriverResult($this->binding(),Disposition::Unknown,SendState::PossiblySent,
                ResultReason::Unresolved,new Evidence(transfer:$transfer,transferReference:$attempt->transferReference)));
        }
        $identity = $this->identity($attempt->query->name, $context);
        $domain = ($attempt->query->action === Action::Renew
            ? $this->renewalDomainFrom($attempt->query->name, $identity, $context)
            : $this->domainFrom($attempt->query->name, $identity, $context))->evidence()->domain;
        // Enom's exact not-found reply: the domain is not in this account. Recorded for a lost Register or Renew only.
        if ($domain === null && $identity[0]->code === 'domain_not_in_account' && in_array($attempt->query->action, [Action::Register, Action::Renew], true)) {
            $domain = new DomainSnapshot($this->binding(), $attempt->query->name, false);
        }
        if ($domain?->owned === true) {
            // The expiry read can fail or lag after the info read showed a renewed date; the context keeps that date.
            $termDay = $attempt->beforeExpiry
                ? TermSupport::extend(new \DateTimeImmutable($attempt->beforeExpiry->value), $attempt->query->years)->format('Y-m-d')
                : null;
            $expiry = $this->expiry($attempt->query->name, $context, $termDay)->facts();
            $domain = new DomainSnapshot($this->binding(), $attempt->query->name, true,
                ($expiry['provider_reference'] ?? null) === $domain->providerReference ? ($expiry['expiry'] ?? null) : null,
                $domain->providerAutoRenew, $domain->privacy, $domain->locked, $domain->providerReference,
                active: $domain->active, nameservers: $domain->nameservers);
        }
        $transfer ??= $this->transferStatus($attempt,$context);
        $candidates = []; $sample = null;
        if ($attempt->executionFacts && $attempt->providerReference) {
            // The normal reply's own order detail, already read for its charge, also calibrates the Live bill clock.
            $charge = $this->orderCharge($attempt, $attempt->executionFacts, $context);
            $candidates = $charge->evidence()->candidates; $sample = $charge->evidence()->billZoneSample;
        }
        $complete = false; $scan = null;
        if ($attempt->replyLost() && $attempt->historyAcceptance?->covers($attempt, $context->now())) {
            $history = new History($this->client);
            $facts = $history->inspect($attempt, $context); $candidates = $facts->candidates; $complete = $facts->historyComplete; $scan = $facts->historyScan;
        }
        $proofFacts = new Evidence(domain: $domain, candidates: $candidates, historyComplete: $complete,
            transfer: $transfer, transferReference: $attempt->transferReference);
        if (ReconciliationEvidence::completion($attempt, $proofFacts, $context->now()) !== null
            && ($attempt->query->action === Action::Register
                || ($attempt->query->action === Action::Transfer && $transfer === TransferStatus::Completed))
            && $domain?->owned === true) {
            $reply = null;
            try {
                // The general read wrapper neutralizes RuntimeException; optional enrichment must expose unexpected failures.
                $reply = $this->client->read(ReadCommand::Nameservers, $this->parts($attempt->query->name), $context);
            } catch (\Paymenter\Extensions\Servers\Domains\Data\RequestDeadlineReached
                |\Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred|\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomSendRefused) {
                // Expected local admission failures cannot discard proven completion.
            } catch (\DomainException $error) {
                // RequestContext throws this for a refused provider read.
                if (!$error instanceof \Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadFailed) { throw $error; }
            } catch (\RuntimeException $error) {
                // Keep the request budget failure neutral without hiding programming errors; deadlines are caught above.
                if ($error::class !== \RuntimeException::class || $error->getMessage() !== \Paymenter\Extensions\Servers\Domains\Data\RequestBudget::EXHAUSTED) { throw $error; }
            }
            if ($reply !== null) {
                $nameservers = self::readNameservers($reply, $context->now());
                if ($nameservers) {
                    $domain = new DomainSnapshot($domain->binding, $domain->name, $domain->owned, $domain->expiry,
                        $domain->providerAutoRenew, $domain->privacy, $domain->locked, $domain->providerReference,
                        active: $domain->active, nameservers: $nameservers);
                }
            }
        }
        return new ReconciliationResult($original, new DriverResult($this->binding(), Disposition::Unknown,
            SendState::PossiblySent, ResultReason::Unresolved, new Evidence(domain: $domain, candidates: $candidates, historyComplete: $complete, transfer: $transfer, transferReference: $attempt->transferReference, historyScan: $scan, billZoneSample: $sample)));
    }
    private static function readNameservers(ProtocolResult $reply, \DateTimeImmutable $observedAt): ?NameserverEvidence
    {
        if ($reply->status !== 'success') { return null; }
        $rows = $reply->value('dns');
        if (is_string($rows)) { $rows = [$rows]; }
        if (!is_array($rows) || !array_is_list($rows) || count(array_filter($rows, 'is_string')) !== count($rows)) { return null; }
        try { return NameserverEvidence::observed($rows, 'enom_getdns', $observedAt); }
        catch (\InvalidArgumentException) { return null; }
    }
}
