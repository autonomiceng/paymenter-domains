<?php
// Adapted from Enom 444f31c RenewalAdmission.php; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal\Execution;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\{
    Action, Disposition, Environment, ExpiryPrecision, Query, RenewalStatus, RequestBudget, RequestContext, RequestOrigin,
};
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Operations\Work\EntryDeadline;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, BalanceReads, WriteMoney};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{CallRefused, ReadDeferred};
use Paymenter\Extensions\Servers\Domains\Renewal\{RenewalCode, RenewalDecision, RenewalRequest};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{LateRenewal, Profiles};
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalAcceptance;
/** Prospective admission only: no obligation, invoice, claim, seal, funding grant or provider write. */
final readonly class RenewalAdmission
{
    public const MAX_READS = 10;
    public const READ_SECONDS = 250;
    public function __construct(private RenewalAuthority $authority, private AccountBindings $bindings,
        private RenewalAcceptance $accepted, private Clock $clock) {}
    public function check(RenewalRequest $request, ?\DateTimeImmutable $finishCap = null): RenewalDecision
    {
        return $this->entered($request, true, $finishCap);
    }
    /** Final executor refresh carries the original reservation; no transferable grant is returned. */
    public function refresh(RenewalRequest $request, ?\DateTimeImmutable $finishCap = null): RenewalDecision
    { return $this->entered($request, false, $finishCap); }
    private function entered(RenewalRequest $request, bool $reserve, ?\DateTimeImmutable $finishCap): RenewalDecision
    {
        return $finishCap !== null ? $this->assess($request, $reserve, $finishCap)
            : EntryDeadline::run($this->clock, fn ($deadline) => $this->assess($request, $reserve, $deadline), self::READ_SECONDS);
    }
    private function assess(RenewalRequest $request, bool $reserve, \DateTimeImmutable $finishCap): RenewalDecision
    {
        OperationClaims::outside(); $status = RenewalStatus::Unknown; $renewalUntil = null;
        try {
            [$binding, $name, $stamp, $retail, $nonpremium, $capabilityUntil, $termRule] = $this->authority->capture($request);
            if (!$termRule) {throw new RenewalRefused(RenewalCode::Term);}
            if ($reserve) { $this->accepted->reserve($binding); } else { $this->accepted->requireCurrent($binding); }
            $reader = $this->bindings->boundReader($binding);
            $started = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
            $context = new RequestContext($binding, CallConsumer::Renewal, RequestOrigin::Background, min($finishCap, $started->modify('+'.self::READ_SECONDS.' seconds')), new RequestBudget(self::MAX_READS), $this->clock, Runtime::limiter(),
                deferOnDailyLimit: $binding->environment === Environment::Live);
            $query = new Query($name, Action::Renew, $request->years);
            $assessment = $reader->renewalAssessment($query, $context); $binding->requireMatch($assessment->binding);
            $facts = $assessment->evidence(); $status = $facts->renewal;
            if ($assessment->unread()) { throw new RenewalRefused(RenewalCode::Reads); }
            // Provider state alone never establishes local authority or a safe restoration path.
            if (in_array($status, [RenewalStatus::Redemption, RenewalStatus::ExtendedRedemption], true)) { throw new RenewalRefused(RenewalCode::Restore); }
            if ($status === RenewalStatus::Ineligible) { throw new RenewalRefused(RenewalCode::Term); }
            if ($assessment->disposition !== Disposition::Accepted || !in_array($status, [RenewalStatus::Ordinary, RenewalStatus::Grace], true)) {
                throw new RenewalRefused(RenewalCode::State);
            }
            $profile = Profiles::of($binding->registrarKey) ?? throw new RenewalRefused(RenewalCode::Acceptance);
            if ($status === RenewalStatus::Grace) {
                if ($request->years !== 1) { throw new RenewalRefused(RenewalCode::Term); }
                $expiry = $facts->domain?->expiry;
                $now = $this->clock->now();
                $cutoff = $profile->lateUntil($request->expiry);
                if (!LateRenewal::accepted($binding) || !$profile->allowsLate(explode('.', $name, 2)[1], $request->expiry, $now)
                    || $expiry?->precision !== ($cutoff ? ExpiryPrecision::Date : ExpiryPrecision::Instant)
                    || $now < new \DateTimeImmutable($expiry->value, new \DateTimeZone('UTC'))
                    || !$facts->renewalUntil || $facts->renewalUntil <= $now->modify('+25 seconds')
                    || ($cutoff && $facts->renewalUntil != $cutoff)) { throw new RenewalRefused(RenewalCode::Grace); }
            }
            $this->owned($facts->domain, $request, $binding, $name);
            if ($profile->readsPremiumAtRenewal ? $facts->premium !== false : !$nonpremium) { throw new RenewalRefused(RenewalCode::Cost); }
            $cost = WriteMoney::cost($facts->quote, $query, $started, $this->clock->now());
            if (!$cost) { throw new RenewalRefused(RenewalCode::Cost); }
            // For date-only grace the last read before sealing must still confirm the exact status.
            $balance = $profile->renewalByName && $status === RenewalStatus::Grace ? BalanceReads::read($reader, $context, 'renewal') : null;
            $flags = $reader->readRenewalDomain($name, $context); $binding->requireMatch($flags->binding);
            if ($flags->disposition !== Disposition::Accepted) { throw new RenewalRefused($flags->unread() ? RenewalCode::Reads : RenewalCode::Owner); }
            $this->owned($flags->evidence()->domain, $request, $binding, $name);
            if ($profile->renewalByName && $flags->evidence()->renewal !== $status) { throw new RenewalRefused(RenewalCode::State); }
            if ($flags->evidence()->domain->expiry != $facts->domain->expiry) { throw new RenewalRefused(RenewalCode::Anchor); }
            if ($flags->evidence()->domain->providerAutoRenew !== false) { throw new RenewalRefused(RenewalCode::AutoRenew); }
            $renewalUntil = $facts->renewalUntil ?? ($status === RenewalStatus::Ordinary && $facts->domain->expiry->precision === ExpiryPrecision::Instant
                ? new \DateTimeImmutable($facts->domain->expiry->value) : null);
            $balance ??= BalanceReads::read($reader, $context, 'renewal'); $binding->requireMatch($balance->binding);
            $funds = $balance->disposition === Disposition::Accepted ? $balance->evidence()->balance : null;
            if ($funds?->currency !== 'USD') { throw new RenewalRefused(RenewalCode::Reads); }
            if (!WriteMoney::sufficient($funds, $cost)) { throw new RenewalRefused(RenewalCode::Balance); }
            $until = min($context->deadline, $facts->quote->validUntil, $started->modify('+120 seconds'));
            if ($renewalUntil !== null) { $until = min($until, $renewalUntil); }
            if ($capabilityUntil !== null) { $until = min($until, $capabilityUntil); }
            $this->authority->recheck($request, $stamp, $this->accepted, $until);
            return new RenewalDecision(RenewalCode::Admitted, $status, $cost, $until,
                $retail !== null && WriteMoney::compare($cost->amount, $retail) > 0 ? 'below_cost' : null, $renewalUntil, $facts->domain->expiry->value);
        } catch (RenewalRefused $error) { return new RenewalDecision($error->reason, $status, renewalUntil: $renewalUntil); }
        catch (CallRefused $refusal) {
            return new RenewalDecision($refusal->limit ? RenewalCode::Rate : RenewalCode::Reads, $status, limit: $refusal->limit);
        }
        catch (ReadDeferred) { return new RenewalDecision(RenewalCode::Rate, $status); }
        catch (\Throwable) { return new RenewalDecision(RenewalCode::Reads, $status); }
    }
    private function owned($snapshot, RenewalRequest $request, $binding, string $name): void
    {
        if (!$snapshot || $snapshot->binding->fingerprint !== $binding->fingerprint || $snapshot->owned !== true
            || $snapshot->name !== $name
            || (Profiles::of($binding->registrarKey)->renewalByName
                ? $snapshot->providerReference !== null || $request->providerId !== null
                : $snapshot->providerReference !== $request->providerId)) { throw new RenewalRefused(RenewalCode::Owner); }
        // Store the normalized evidence calendar date without inventing a new timezone.
        $day = $snapshot->expiry ? substr($snapshot->expiry->value, 0, 10) : null;
        if ($day !== $request->expiry) { throw new RenewalRefused(RenewalCode::Anchor); }
    }
}
