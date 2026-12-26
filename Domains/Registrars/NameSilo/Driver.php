<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;

use Paymenter\Extensions\Servers\Domains\Contracts\{AvailabilityList, Clock, RegistrarDriver};
use Paymenter\Extensions\Servers\Domains\Data\{
    AccountBinding, Action, AttemptEvidence, Capabilities, CostUnit, DateEvidence, Disposition, DomainSnapshot,
    DriverResult, Evidence, ExpiryPrecision, Money, NameserverEvidence, Query, QuoteEvidence,
    ReconciliationResult, RejectionBasis, RenewalEvidence, RenewalStatus, RequestContext, ResultReason, SendState,
    TransferStatus,
};
use Paymenter\Extensions\Servers\Domains\Support\SystemClock;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{CanonicalName, PriceSource, RefusalKind, StatusRead};
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\{Outcome, PurchaseMapping, RegistrarRequest as Request, RegistrarResult, RejectionScope, ReplyState, ResponseParser};

/** Named reads only. Construction/quotes do not prove provider identity, sale eligibility or renewal safety. */
final class Driver implements RegistrarDriver, AvailabilityList
{
    /** The API gives no restore price. NameSilo support, 2026-12-22: these costs, each with one year of renewal. */
    public const RESTORE = ['default' => '75.00', 'costs' => ['ai' => '119.99', 'co' => '160.00'], 'includes_year' => true];
    private readonly array $annualActions;
    /** Annual catalogue units/currency require independent account acceptance, default none. */
    public function __construct(private readonly Client $client, array $acceptedAnnualActions = [],
        private readonly Clock $clock = new SystemClock, private readonly int $freshSeconds = 300)
    {
        foreach ($acceptedAnnualActions as $action) {
            if (!in_array($action, ['register', 'renew', 'transfer'], true)) { throw new \InvalidArgumentException('Invalid annual price acceptance.'); }
        }
        if ($freshSeconds < 1 || $freshSeconds > 3600) { throw new \InvalidArgumentException('Invalid quote lifetime.'); }
        $copy = []; foreach ($acceptedAnnualActions as $action) { $copy[] = $action; } $this->annualActions = $copy;
    }
    /** One getPrices read: tld => {registration, renew, transfer}. */
    public function prices(RequestContext $context): array
    {
        $reply=$this->read(Request::prices(),$context);
        if($reply->outcome!==Outcome::Success){throw new \DomainException('Could not read NameSilo prices.');}
        return $reply->catalogueRows();
    }

    public function inventoryPage(int $page, RequestContext $context): array
    {
        $reply = $this->read(Request::listDomains($page), $context);
        if (!$reply->succeeded() || $reply->value('pager.page') !== (string) $page || $reply->value('pager.pageSize') !== '100') {
            throw new \DomainException('Incomplete domain list.');
        }
        return [$reply->value('pager.total'), $reply->value('domains')];
    }

    public function binding(): AccountBinding { return $this->client->binding; }
    public function accountCapabilities(#[\SensitiveParameter] RequestContext $context): Capabilities
    {
        $this->binding()->requireMatch($context->binding);
        return new Capabilities($this->binding(), [], Profile::PRIVACY);
    }
    private function read(Request $request, #[\SensitiveParameter] RequestContext $context): RegistrarResult
    {
        $this->binding()->requireMatch($context->binding);
        try { return $this->client->read($request, $context); }
        catch (\RuntimeException $error) { $context->requireReadSuccess($error); return new RegistrarResult(Outcome::Unknown); }
    }
    private function neutral(RegistrarResult $reply, Evidence $facts = new Evidence): DriverResult
    {
        if ($reply->replyState === ReplyState::NotSent) { return $this->unsent(ResultReason::Unsent); }
        return $reply->outcome === Outcome::Success
            ? new DriverResult($this->binding(), Disposition::Accepted, SendState::Sent, ResultReason::Acknowledged, $facts)
            : $this->unknown($reply->code !== null ? SendState::Sent : SendState::PossiblySent, $reply->code===null?null:(string)$reply->code,
                $reply->scope === RejectionScope::Domain ? ResultReason::Unverified : ResultReason::Unresolved);
    }
    private function unknown(SendState $sent = SendState::PossiblySent, ?string $code=null, ResultReason $reason = ResultReason::Unresolved): DriverResult
    {
        return new DriverResult($this->binding(), Disposition::Unknown, $sent, $reason, registrarCode:$code);
    }
    /** NameSilo answered, and the answer does not support the request. */
    private function unverified(Evidence $facts = new Evidence): DriverResult
    { return new DriverResult($this->binding(), Disposition::Unknown, SendState::Sent, ResultReason::Unverified, $facts); }
    private function unsent(ResultReason $reason): DriverResult
    {
        return new DriverResult($this->binding(), Disposition::Rejected, SendState::DefinitelyUnsent, $reason,
            rejectionBasis: RejectionBasis::DefinitelyUnsent);
    }
    public function balance(#[\SensitiveParameter] RequestContext $context): DriverResult
    {
        $reply = $this->read(Request::balance(), $context);
        if ($reply->outcome !== Outcome::Success) { return $this->neutral($reply); }
        try { return $this->neutral($reply, new Evidence(balance: new Money($reply->value('balance'), 'USD'))); }
        catch (\InvalidArgumentException) { return $this->unknown(SendState::Sent); }
    }
    public function availability(Query $query, #[\SensitiveParameter] RequestContext $context): DriverResult
    {
        $this->binding()->requireMatch($context->binding);
        if ($query->action === Action::Renew) { return $this->unsent(ResultReason::Unsupported); }
        return $this->answers([$query->name], $query->action === Action::Transfer, $context)[$query->name];
    }
    public function availabilityList(array $names, #[\SensitiveParameter] RequestContext $context): array
    {
        $this->binding()->requireMatch($context->binding);
        return $this->answers($names, false, $context);
    }
    /** One availability call. Each name reads its own row; a name without a usable row stays unknown. */
    private function answers(array $names, bool $transfer, #[\SensitiveParameter] RequestContext $context): array
    {
        $reply = $this->read(Request::availability($names, $transfer), $context);
        $results = [];
        foreach ($names as $name) { $results[$name] = $reply->outcome === Outcome::Success ? $this->unknown(SendState::Sent) : $this->neutral($reply); }
        if ($reply->outcome !== Outcome::Success) { return $results; }
        foreach (['available', 'unavailable', 'invalid'] as $field) {
            foreach ($reply->value($field, []) as $row) {
                if (isset($results[$row['domain']])) {
                    // An invalid registration lookup says nothing about whether the name is taken.
                    $available = !$transfer && $field === 'invalid' ? null : $field === 'available';
                    $results[$row['domain']] = $this->neutral($reply, new Evidence(available: $available, premium: $row['premium'] ?? null));
                }
            }
        }
        return $results;
    }
    public function quote(Query $query, #[\SensitiveParameter] RequestContext $context): DriverResult
    {
        $this->binding()->requireMatch($context->binding);
        if ($query->action === Action::Transfer && $query->years !== 1) { return $this->unsent(ResultReason::Unsupported); }
        if (!in_array($query->action->value, $this->annualActions, true)) { return $this->unsent(ResultReason::Unverified); }
        $reply = $this->read(Request::prices(), $context);
        if ($reply->outcome !== Outcome::Success) { return $this->neutral($reply); }
        $rows = $reply->catalogueRows();
        try { $parts = CanonicalName::parse($query->name, array_keys($rows)); }
        catch (\InvalidArgumentException) { return $this->unverified(); }
        try {
            if (!\Paymenter\Extensions\Servers\Domains\Catalogue\TermSupport::annualBilling($parts['tld'])) { return $this->unverified(); }
            $amount = OfferFeed::amount($rows[$parts['tld']], $query->action, $query->years);
            if ($amount === null) { return $this->unverified(); }
            $now = $this->clock->now();
            return $this->neutral($reply, new Evidence(quote: new QuoteEvidence($query, new Money($amount, 'USD'),
                $query->years === 1 ? CostUnit::Annual : CostUnit::TermTotal,
                ($query->years === 1 ? PriceSource::NameSiloAnnual : PriceSource::NameSiloTerm)->value, $now, $now->modify('+'.$this->freshSeconds.' seconds'))));
        } catch (\InvalidArgumentException) { return $this->unverified(); }
    }
    public function readDomain(string $name, #[\SensitiveParameter] RequestContext $context, bool $allowMissingPrivacy = false): DriverResult
    {
        Query::requireName($name); $reply = $this->read(Request::domainInfo($name, allowMissingExpiry: $context->observingPurchase(), allowMissingPrivacy: $allowMissingPrivacy), $context);
        if ($reply->outcome !== Outcome::Success) { return $this->neutral($reply); }
        $domain = $this->snapshot($name, $reply, $context->now()); $context->sawDomain($domain);
        // An ownership-only reply carries no domain projection for the existing settlement path.
        if ($reply->value('expires') === null) { return $this->neutral(new RegistrarResult(Outcome::Unknown, 300)); }
        $context->retainObservationReplies($name, ['getDomainInfo' => $reply]);
        return $this->neutral($reply, new Evidence(domain: $domain, renewal: self::renewalStatus($reply)));
    }
    /** Only registration reads can lack the flag. An omitted value never confirms public registration. */
    public static function privacy(RegistrarResult $reply): ?bool
    { return match ($reply->value('private')) { 'Yes' => true, 'No' => false, default => null }; }
    private function snapshot(string $name, RegistrarResult $reply, \DateTimeImmutable $observedAt): DomainSnapshot
    {
        $expiry = null;
        try { $expiry = new DateEvidence($reply->value('expires', ''), ExpiryPrecision::Date, 'namesilo_domain_info'); }
        catch (\InvalidArgumentException) {}
        // Successful account-scoped getDomainInfo observes ownership, not this attempt's execution.
        return new DomainSnapshot($this->binding(), $name, true, $expiry,
            $reply->value('auto_renew') === 'Yes', self::privacy($reply), $reply->value('locked') === 'Yes',
            active: $reply->value('status') === 'Active', nameservers: self::readNameservers($reply->value('nameservers'), $observedAt),
            verification: $reply->value('private') === null ? null : Profile::verification($reply));
    }
    /** The getDomainInfo rows as evidence, or null when any row is unusable. A context's clock is read only for usable rows. */
    public static function readNameservers(mixed $rows, \DateTimeImmutable|RequestContext $observed): ?NameserverEvidence
    {
        if (!is_array($rows) || !array_is_list($rows) || count($rows) < 2 || count($rows) > PurchaseMapping::MAX_NAMESERVERS
            || count(array_filter($rows, static fn ($row) => is_array($row) && is_string($row['nameserver'] ?? null))) !== count($rows)) { return null; }
        try { return NameserverEvidence::observed(array_column($rows, 'nameserver'), 'namesilo_domain_info', $observed instanceof RequestContext ? $observed->now() : $observed); }
        catch (\Throwable) { return null; }
    }
    /** The accepted batch command sends auto-renew off. Completion still requires fresh readback. */
    public static function renewalCommand(Query $query): array
    {
        $mapping = PurchaseMapping::renew($query->name, $query->years, false);
        $params = array_intersect_key($mapping->parameters(), ['domain' => true, 'years' => true, 'auto_renew' => true]);
        return [$mapping->command, $params, static function (#[\SensitiveParameter] string $body) use ($query, $mapping): RenewalEvidence|RefusalKind {
            $reply = (new ResponseParser)->parse($body, $mapping, '');
            if ($reply->outcome === Outcome::Rejected && $reply->code === 210) {
                RecordReply::decode($body);
                return RefusalKind::Restoration;
            }
            return $reply->succeeded() ? new RenewalEvidence($query, null, new Money($reply->value('order_amount'), 'USD')) : Registration::refusal($reply);
        }];
    }

    public function readRenewalDomain(string $name, #[\SensitiveParameter] RequestContext $context): DriverResult
    { return $this->readDomain($name, $context); }
    public function confirmRenewalExpiry(string $name, RequestContext $context): bool
    { return true; } // The ownership read already includes expiry.

    private static function renewalStatus(RegistrarResult $reply): RenewalStatus
    {
        return match ($reply->value('status')) {
            'Active' => RenewalStatus::Ordinary,
            'Expired (grace period)' => RenewalStatus::Grace,
            default => RenewalStatus::Unknown,
        };
    }

    /** Ordinary renewals stop a full day before the UTC expiry date. */
    public static function renewalUntil(string $expiry): \DateTimeImmutable
    { return new \DateTimeImmutable($expiry.'T00:00:00Z -1 day'); }

    public function renewalAssessment(Query $query, #[\SensitiveParameter] RequestContext $context): DriverResult
    {
        $this->binding()->requireMatch($context->binding);
        if ($query->action !== Action::Renew) { return $this->unsent(ResultReason::Unsupported); }
        $reply = $this->read(Request::domainInfo($query->name), $context);
        if ($reply->outcome !== Outcome::Success) { return $this->neutral($reply); }
        $domain = $this->snapshot($query->name, $reply, $context->now());
        $facts = new Evidence(domain: $domain);
        if (!$domain->expiry) { return $this->unverified($facts); }
        $expiry = $domain->expiry->value;
        $status = self::renewalStatus($reply);
        $until = match ($status) {
            RenewalStatus::Ordinary => self::renewalUntil($expiry),
            RenewalStatus::Grace => $query->years === 1 && $context->now() >= new \DateTimeImmutable($expiry.'T00:00:00Z')
                && Profile::facts()->allowsLate(explode('.', $query->name, 2)[1], $expiry, $context->now()) ? Profile::facts()->lateUntil($expiry) : null,
            default => null,
        };
        if ($until && $context->now() < $until) {
            $quote = $this->quote($query, $context);
            if ($quote->unread()) { return $quote; }
            if ($quote->disposition === Disposition::Accepted && $quote->evidence()->quote) {
                $q = $quote->evidence()->quote;
                // The margin must still hold when the engine finishes its unlocked read window.
                if ($context->now() >= $until) {
                    return $this->unverified($facts);
                }
                $facts = new Evidence(domain: $domain, quote: new QuoteEvidence($q->query, $q->cost, $q->unit,
                    $q->source, $q->observedAt, min($q->validUntil, $until)), renewal: $status, renewalUntil: $until);
                return new DriverResult($this->binding(), Disposition::Accepted, SendState::Sent, ResultReason::Acknowledged, $facts);
            }
        }
        // Premium remains unknown here; local completed nonpremium acquisition proof belongs to the engine.
        return $this->unverified($facts);
    }
    public function reconcile(AttemptEvidence $attempt, #[\SensitiveParameter] RequestContext $context, StatusRead $mode = StatusRead::Full): ReconciliationResult
    {
        $this->binding()->requireMatch($context->binding); $this->binding()->requireMatch($attempt->binding);
        $transfer = TransferStatus::Unknown; $privacyBlocked = false;
        if ($attempt->query->action === Action::Transfer) {
            $status = $this->read(Request::transferStatus($attempt->query->name), $context);
            if ($status->outcome === Outcome::Success) {
                $transfer = TransferState::read($status->value('status'));
                $context->sawTransfer($transfer);
                $privacyBlocked = $status->value('status') === 'Domain is Private';
            }
        }
        if ($mode->statusOnly($transfer)) {
            return new ReconciliationResult($attempt,new DriverResult($this->binding(),Disposition::Unknown,SendState::PossiblySent,
                ResultReason::Unresolved,new Evidence(transfer:$transfer)));
        }
        $history = (new Correlation($this->client))->inspect($attempt, $context);
        $domain = $this->readDomain($attempt->query->name, $context, allowMissingPrivacy: $attempt->query->action === Action::Register)->evidence()->domain;
        if ($transfer === TransferStatus::Completed
            && array_key_exists('expiration', $status->catalogueRows())) {
            try {
                $expiry = new DateEvidence($status->value('expiration'), ExpiryPrecision::Date, 'namesilo_transfer_status');
                if ($expiry->value !== $domain?->expiry?->value) { $transfer = TransferStatus::Unknown; }
            } catch (\InvalidArgumentException | \TypeError) { $transfer = TransferStatus::Unknown; }
        }
        return new ReconciliationResult($attempt, new DriverResult($this->binding(), Disposition::Unknown, SendState::PossiblySent,
            ResultReason::Unresolved, new Evidence(domain: $domain, candidates: $history->candidates, historyComplete: $history->historyComplete, transfer: $transfer, transferPrivacyBlocked: $privacyBlocked)));
    }
}
