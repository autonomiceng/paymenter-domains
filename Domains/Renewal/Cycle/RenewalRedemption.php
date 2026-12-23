<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal\Cycle;
use Illuminate\Support\{Collection, Facades\Cache};
use Paymenter\Extensions\Servers\Domains\Data\{DomainSnapshot, RenewalStatus};
use Paymenter\Extensions\Servers\Domains\Operations\{Authority\OperationClaims, FairDueScan};
use Paymenter\Extensions\Servers\Domains\Storefront\Search\Rdap;
use Paymenter\Extensions\Servers\Domains\Support\FreshTransaction;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Renewal\{RenewalEligibility, RenewalRequest};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{ObservationProjection, ObservationRecords};
use Paymenter\Extensions\Servers\Domains\Models\Domain;
/**
 * The registrar's renewal read or the registry put this holding in redemption. The answer is saved beside the active status, so
 * every later read keeps running: a renewable read, a later registrar expiry (a restore) or a new confirmed expiry ends it, and
 * a clean registry answer ends the registry's own.
 */
final class RenewalRedemption
{
    /** Saves one admission read (late quote or execution) under the holding locks, while the holding still has the read's
     * identity and expiry: redemption records it, a renewable read clears it, an unknown read keeps the last answer.
     * Returns the caller's holding stamp, moved past this write when it was current, so the read it proves stays usable. */
    public static function save(Domain $seed, RenewalRequest $request, RenewalStatus $status, \DateTimeImmutable $now, string $stamp = ''): string
    {
        $redemption = in_array($status, [RenewalStatus::Redemption, RenewalStatus::ExtendedRedemption], true);
        if (!$redemption && !(isset($seed->observation['redemption']) && in_array($status, [RenewalStatus::Ordinary, RenewalStatus::Grace], true))) { return $stamp; }
        return FreshTransaction::run(static function () use ($seed, $request, $redemption, $now, $stamp): string {
            $l = HoldingLocks::take($seed); $d = $l['domain'];
            if (!RenewalEligibility::current($l, $request)) { return $stamp; }
            $p = $d->observation ?? []; unset($p['redemption']);
            if ($redemption) { $p['redemption'] = ['identity' => ObservationRecords::identity($d), 'expiry' => $request->expiry, 'at' => $now->format(DATE_ATOM)]; }
            $d->update(['observation' => $p]);
            return hash_equals($l['stamp'], $stamp) ? $l['stampForHeldRows']() : $stamp;
        });
    }
    /** Asks the registry about a held name past its confirmed expiry: one read a UTC day, failed or not, and never from a page.
     * Redemption period or pending delete records it. Leaving needs an answer for this name that lists neither, and ends only
     * the registry's own record, since a registrar can hold a name in redemption longer. No usable answer changes nothing.
     * An open late invoice belongs to the registrar's own check before the send, so the registry never stops its payment. */
    public static function registry(Domain $seed, Rdap $rdap, \DateTimeImmutable $now): void
    {
        OperationClaims::outside();
        if (!in_array($seed->status, ['active', 'grace', 'expired'], true) || !DomainBilling::expired($seed, $now) || RenewalOwnership::blocked($seed) || ObservationProjection::restored($seed, $now) !== null
            || self::lateOpen($seed->operations()->where(['action' => 'renew', 'state' => 'waiting'])->get(), $now) || !FairDueScan::room(20)) { return; }
        $day = 'domains.registry-status:'.$seed->id.':'.$now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d');
        if (!Cache::add($day, true, 86400)) { return; }
        $answer = $rdap->precheck($seed->domain, today: $now);
        if ($rdap->failed === 'list') { Cache::forget($day); return; } // Its registry was never asked.
        $redemption = in_array($answer['code'], ['transfer_redemption', 'transfer_pending_delete'], true);
        if (!$redemption && ($answer['warning'] !== null || $answer['code'] === 'transfer_not_registered')) { return; }
        FreshTransaction::run(static function () use ($seed, $redemption, $now): void {
            $l = HoldingLocks::take($seed); $d = $l['domain']; $p = $d->observation ?? [];
            if (self::lateOpen($l['operations'], $now) || ObservationRecords::identity($d) !== ObservationRecords::identity($seed) || $d->provider_expires_at != $seed->provider_expires_at
                || self::current($d) === $redemption || !$redemption && ($p['redemption']['source'] ?? null) !== 'registry') { return; }
            unset($p['redemption']);
            if ($redemption) { $p['redemption'] = ['identity' => ObservationRecords::identity($d), 'expiry' => $d->provider_expires_at->format('Y-m-d'), 'at' => $now->format(DATE_ATOM), 'source' => 'registry']; }
            $d->update(['observation' => $p]);
        });
    }
    /** A late renewal invoice waits for its payment and its deadline is still open. */
    private static function lateOpen(Collection $operations, \DateTimeImmutable $now): bool
    { return $operations->contains(static fn ($op) => $op->state === 'waiting' && isset($op->policy['renewal']['late']) && !RenewalCycles::expiredInvoice($op, $now)); }
    /** Caller holds the observation locks. A registrar expiry past the one in redemption means the domain was restored. */
    public static function observe(Domain $d, ?DomainSnapshot $facts): void
    {
        $saved = $d->observation['redemption'] ?? null;
        if ($saved === null || $facts?->owned !== true || $facts->expiry === null || substr($facts->expiry->value, 0, 10) <= (string) ($saved['expiry'] ?? '')) { return; }
        $p = $d->observation; unset($p['redemption']); $d->update(['observation' => $p]);
    }
    /** The saved read still describes this holding and its confirmed expiry. */
    public static function current(Domain $d): bool
    {
        $saved = $d->observation['redemption'] ?? null;
        return is_array($saved) && ($saved['identity'] ?? null) === ObservationRecords::identity($d)
            && ($saved['expiry'] ?? null) === $d->provider_expires_at?->format('Y-m-d');
    }
}
