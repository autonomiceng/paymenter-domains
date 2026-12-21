<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal\Cycle;
use Paymenter\Extensions\Servers\Domains\Data\{DomainSnapshot, RenewalStatus};
use Paymenter\Extensions\Servers\Domains\Support\FreshTransaction;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Renewal\{RenewalEligibility, RenewalRequest};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
/**
 * The registrar's renewal read put this holding in redemption. The read is saved beside the active status, so every later
 * read keeps running: a renewable read or a later registrar expiry (a restore) ends it, and so does a new confirmed expiry.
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
