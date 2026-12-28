<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal;

use Paymenter\Extensions\Servers\Domains\Holding\Adoption\AdoptionRenewalEligibility;
use Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryAccounts;
use Paymenter\Extensions\Servers\Domains\Registrars\{Accounts\AccountBindings, Dispatch\Profiles};
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingAnchor;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAuthority;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalStop;

/** The one base renewal eligibility rule for a locked holding, read in the same order in every phase.
 * Billing (Issue), funding and release (Collection), the registrar send (Execution) and reconciliation (Settlement) use it;
 * their own identity, invoice and account checks and the error each refusal becomes stay with them. Pure: it reads the caller's HoldingLocks rows. */
final class RenewalEligibility
{
    /** The first refusal, or the resolved holding anchor when the holding may renew in this phase. Refusals are Authority
     * (domain or service no longer renews, renewal stopped, or new debt without a funded price mode), Anchor (the request
     * no longer names the holding), Paused (staff paused spending), Prior (another request is unresolved) or Cost.
     * $obligation is the issued debt being worked: it keeps its authority through future-only stops and never blocks itself.
     * $manual marks an owner or staff request for new debt, which only hard stops refuse.
     * HoldingAnchor errors propagate unchanged. */
    public static function decide(array $l, RenewalPhase $phase, ?Operation $obligation = null, bool $manual = false,
        ?RenewalRequest $request = null): RenewalCode|HoldingAnchor
    {
        $d = $l['domain'];
        if (!in_array($d->status, Domain::REGISTERED, true)
            || $phase !== RenewalPhase::Settlement && ($l['service']->status !== 'active'
                || ($obligation !== null ? RenewalStop::blocksRenewal($l) : ($manual ? RenewalStop::blocked($l) : RenewalStop::stopped($l))))
            || $phase === RenewalPhase::Issue && !self::funded($l)) {
            return RenewalCode::Authority;
        }
        if ($phase !== RenewalPhase::Settlement && AdoptionRenewalEligibility::unproven($d)) { return RenewalCode::Authority; }
        if ($request && $request->years !== 1 && AdoptionRenewalEligibility::annualOnly($d)) { return RenewalCode::Term; }
        if ($phase === RenewalPhase::Execution && ($request === null || !self::current($l, $request))) { return RenewalCode::Anchor; }
        $spends = $phase === RenewalPhase::Issue || $phase === RenewalPhase::Execution;
        if ($spends && self::spendingPaused($d)) { return RenewalCode::Paused; }
        $anchor = HoldingAnchor::resolve($l); $prior = $anchor->operation;
        if ($l['operations']->contains(static fn (Operation $op) => $op->id !== $prior?->id && $op->id !== $obligation?->id
            && RenewalAuthority::blocksRenewal($op, $l))) { return RenewalCode::Prior; }
        if ($spends && $prior && !RenewalAuthority::costAnchored($prior)) { return RenewalCode::Cost; }
        return $anchor;
    }

    /** New renewals have a price: the ordinary one, or none while the customer's domains are complimentary.
     * $l['complimentary']: that answer when a page has already read it. */
    public static function funded(array $l): bool
    {
        return match ($l['domain']->price_mode) { 'standard' => true,
            'complimentary' => $l['complimentary'] ?? ComplimentaryAccounts::authorization((int) $l['service']->user_id) !== null, default => false };
    }
    public static function spendingPaused(Domain $d): bool
    { return (bool) ($d->renewal_policy['automatic_spend_paused'] ?? false); }

    /** The request still names the holding's generation, confirmed revision, expiry and registrar id. */
    public static function current(array $l, RenewalRequest $request): bool
    {
        $d = $l['domain'];
        return $d->authority_generation === $request->generation && $d->confirmed_revision === $request->revision
            && $d->provider_expires_at?->format('Y-m-d') === $request->expiry && $d->provider_domain_id === $request->providerId
            && (Profiles::of(AccountBindings::binding($l['account'])->registrarKey)?->renewalByName !== false || preg_match('/^[1-9][0-9]{0,19}$/D', $request->providerId ?? ''));
    }
}
