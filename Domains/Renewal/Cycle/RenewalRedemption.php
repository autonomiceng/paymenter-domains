<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal\Cycle;
use Paymenter\Extensions\Servers\Domains\Data\{DomainSnapshot, RenewalStatus};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
/**
 * The registrar's renewal read put this holding in redemption. The read is saved beside the active status, so every later
 * read keeps running: a renewable read or a later registrar expiry (a restore) ends it, and so does a new confirmed expiry.
 */
final class RenewalRedemption
{
    /** Caller holds the holding locks. An unknown read keeps the last answer. */
    public static function read(Domain $d, RenewalStatus $status, \DateTimeImmutable $now): void
    {
        $p = $d->observation ?? [];
        if (in_array($status, [RenewalStatus::Redemption, RenewalStatus::ExtendedRedemption], true)) {
            $p['redemption'] = ['identity' => ObservationRecords::identity($d), 'expiry' => $d->provider_expires_at?->format('Y-m-d'), 'at' => $now->format(DATE_ATOM)];
        } elseif (isset($p['redemption']) && in_array($status, [RenewalStatus::Ordinary, RenewalStatus::Grace], true)) {
            unset($p['redemption']);
        } else { return; }
        $d->update(['observation' => $p]);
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
