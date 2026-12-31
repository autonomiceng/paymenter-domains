<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Data;

use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\CallReservations;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{PurchaseReadFact, ReadFailure};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer;
use Paymenter\Extensions\Servers\Domains\Support\SystemClock;

final class RequestContext
{
    public const DEADLINE_REACHED = 'Registrar request deadline reached.';
    public const READ_FAILED = 'Registrar read failed.';
    /** $consumer: who these calls are for. Every wire and reservation of this context is counted under it. */
    public function __construct(public readonly AccountBinding $binding, private CallConsumer $consumer, public readonly RequestOrigin $origin,
        public readonly \DateTimeImmutable $deadline, public readonly RequestBudget $budget, private readonly Clock $clock = new SystemClock, private readonly ?\Paymenter\Extensions\Servers\Domains\Contracts\ReadLimiter $limiter = null, private readonly bool $stopOnReadFailure = false, public readonly bool $readNameservers = false, private readonly ?\Closure $current = null,
        public readonly bool $deferOnReservationLimit = false, private readonly ?string $observationName = null,
        public readonly array $retainDiscovery = [], public readonly ?string $observationCredential = null,
        private readonly ?\Closure $reserveRead = null, public readonly bool $deferOnDailyLimit = false) {}

    /** The context's later calls are for someone else. */
    public function readsFor(CallConsumer $consumer): void { $this->consumer = $consumer; }

    /** Parsed primary replies for record discovery in this account-bound observation only. */
    private array $observationReplies = [];
    /** @param array<string,object> $replies */
    public function retainObservationReplies(string $name, #[\SensitiveParameter] array $replies): void
    {
        if ($name === $this->observationName) { $this->observationReplies = $replies; }
    }
    public function observationReply(string $name, string $command): ?object
    {
        return $name === $this->observationName ? ($this->observationReplies[$command] ?? null) : null;
    }

    /** Drivers must call before each wire request, not just once per logical operation. */
    public function claimRead(#[\SensitiveParameter] AccountBinding $driver): int
    {
        if($this->current){($this->current)();}
        $driver->requireMatch($this->binding);
        $now = $this->clock->now();
        $remaining = intdiv(((int) $this->deadline->format('U') - (int) $now->format('U')) * 1000000
            + (int) $this->deadline->format('u') - (int) $now->format('u'), 1000);
        if ($remaining < 1) { throw new RequestDeadlineReached(self::DEADLINE_REACHED); }
        $this->budget->consume();
        return $remaining;
    }

    /** Sent under the account's shared call budget, where a refused login is saved. */
    public function limited(): bool { return $this->limiter !== null; }
    private int $completedReads = 0;
    public function completedReads(): int { return $this->completedReads; }
    private int $exchanges = 0;
    /** Physical exchanges entered, failed ones included. Reader construction, limiter and send refusals never count. */
    public function exchanges(): int { return $this->exchanges; }
    private ?DomainSnapshot $seenDomain = null;
    private ?\Closure $observer = null;
    private ?\Closure $purchaseObserver = null;
    public function observePurchase(\Closure $observer): void { $this->purchaseObserver = $observer; }
    public function observingPurchase(): bool { return $this->purchaseObserver !== null; }
    public function sawAmbiguity(OrderEvidence $order): void
    { if ($this->purchaseObserver) { ($this->purchaseObserver)(PurchaseReadFact::ambiguity($order)); } }
    public function sawTransfer(TransferStatus $status, ?string $reference = null): void
    {
        if ($this->purchaseObserver && in_array($status, [TransferStatus::Pending, TransferStatus::NeedsAction, TransferStatus::Completed], true)) {
            ($this->purchaseObserver)(PurchaseReadFact::transfer($status, $reference));
        }
    }
    /** Called with each owned expiry and charge candidate as its read returns (RenewalProof saves renewal evidence). */
    public function observe(\Closure $observer): void { $this->observer = $observer; }
    /** Renewal proof sink: every registrar read reports here what it saw, before any later read in the check can fail. */
    public function sawDomain(DomainSnapshot $domain): void
    {
        if ($this->purchaseObserver && ($domain->owned === true || $domain->expiry)) { ($this->purchaseObserver)(PurchaseReadFact::ownership($domain)); }
        if ($domain->owned !== true || $domain->expiry === null) { return; }
        if ($this->observer) { ($this->observer)($domain); }
        if ($this->seenDomain === null || substr($domain->expiry->value, 0, 10) > substr($this->seenDomain->expiry->value, 0, 10)) { $this->seenDomain = $domain; }
    }
    public function sawCandidate(OrderEvidence $candidate, ?string $credited = null, ?string $gross = null, bool $open = false): void
    {
        if ($this->purchaseObserver) { ($this->purchaseObserver)(PurchaseReadFact::order($candidate, $credited, $gross, $open)); }
        if (!$open && $this->observer) { ($this->observer)($candidate); }
    }

    public function highestExpiry(): ?DomainSnapshot { return $this->seenDomain; }
    private int $failedExchanges = 0;
    /** Unusable replies or listed orders left unread in the bounded read; any count interrupts it. */
    public function failedExchanges(): int { return $this->failedExchanges; }
    public function exchangeFailed(): void { $this->failedExchanges++; }
    private ?array $unread = null;
    /** Names the first required read without a full answer, with its safe cause. It grants no proof and changes no retry. */
    public function readMissed(string $read, ?\Throwable $failure = null): void
    { $this->unread ??= ['read' => $read, 'cause' => $failure === null ? null : ReadFailure::detail($failure)]; }
    public function unread(): ?array { return $this->unread; }
    /** A transport may prove that the current admitted exchange stopped before dispatch. */
    public function exchangeNotSent(): void { $this->exchanges--; }
    /** Both real read clients use this scope once per physical request. */
    public function withinRead(AccountBinding $driver, \Closure $wire): mixed
    {
        $this->claimRead($driver);
        $before = $this->exchanges;
        $return = $this->reserveRead !== null ? ($this->reserveRead)() : null;
        try {
            return $this->withinClaimedWire($driver, $wire);
        } finally {
            if ($return !== null && $this->exchanges === $before) { $return(); }
        }
    }

    private bool $reserved=false;
    private ?string $token=null;
    private ?\DateTimeImmutable $leaseUntil=null;
    /** Reserve the first physical exchange before financial sealing; unused reservations are released. */
    public function withReservedWire(\Closure $work): mixed
    {
        if($this->reserved){throw new \LogicException('Nested wire reservation.');}
        $this->leaseUntil=$this->clock->now()->modify('+30 seconds');$this->token=$this->limiter?->acquire($this->binding,$this->origin);$this->reserved=true;
        try{return CallReservations::forConsumer($this->consumer,$work);}finally{if($this->reserved&&$this->token!==null){$this->limiter->release($this->binding,$this->origin,$this->token);}$this->reserved=false;$this->token=null;$this->leaseUntil=null;}
    }
    public function requireReservedCapacity(): void
    {if(!$this->reserved||$this->leaseUntil<$this->clock->now()->modify('+25 seconds')){throw new \Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred('Reservation headroom exhausted.');}}
    private ?\DateTimeImmutable $wireUntil=null;
    /** Milliseconds left in the current claimed wire's slot. Work inside the wire, such as a locked spend, rechecks before the exchange. */
    public function wireRemaining(): int
    {
        if(!$this->wireUntil){throw new \LogicException('No claimed wire.');}
        return (int) floor(((float)$this->wireUntil->format('U.u') - (float)$this->clock->now()->format('U.u')) * 1000);
    }
    /** Physical write exchanges already consumed their admitted per-operation budget. */
    public function withinClaimedWire(AccountBinding $driver, \Closure $wire): mixed
    {
        $driver->requireMatch($this->binding);
        $reserved=$this->reserved;$token=$reserved?$this->token:$this->limiter?->acquire($driver,$this->origin);if($reserved){$this->reserved=false;}
        try {
            $this->wireUntil=$reserved?min($this->deadline,$this->leaseUntil):$this->deadline;
            $remaining = $this->wireRemaining();
            if ($remaining < 1) { throw new RequestDeadlineReached(self::DEADLINE_REACHED); }
            if($this->current){($this->current)();}
            // A refusal or database error inside the wire comes before sending, so it is not an exchange; any other failure may have reached the registrar.
            $this->exchanges++;
            try { return CallReservations::forConsumer($this->consumer, static fn () => $wire($remaining)); }
            catch (\Paymenter\Extensions\Servers\Domains\Registrars\Contract\LoginRefused $answered) { throw $answered; }
            catch (\Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadRefusal|\PDOException $refused) { $this->exchanges--; throw $refused; }
        }
        finally { $this->wireUntil=null; if ($token !== null) { $this->limiter->release($driver, $this->origin, $token); } }
    }

    /** Observation opts into conservative failure holds even when adapters return failure values. A database error is never an answer. */
    /** $failure: null when the read succeeded, else the failure the reply or refusal carries (a ReadFailed holds its fixed cause). */
    public function requireReadSuccess(#[\SensitiveParameter] ?\Throwable $failure): void
    {
        if ($failure===null) { $this->completedReads++; }
        elseif ($this->stopOnReadFailure || $failure instanceof \PDOException) { throw $failure; }
    }

    /** Observation/freshness checks must use the same accepted clock as request deadlines. */
    public function now(): \DateTimeImmutable { return $this->clock->now(); }
}
