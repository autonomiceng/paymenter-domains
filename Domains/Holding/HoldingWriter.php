<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding;

use Paymenter\Extensions\Servers\Domains\Models\Domain;

/**
 * The one writer of a holding's confirmed status, expiry and billing anchor. Callers hold the holding lock and pass a
 * verified completion readback (with its operation key), a committed adoption (null key) or a restore staff confirmed
 * (the key the holding had). The operation keeps its own outcome and order id; observations record drift beside the confirmed expiry and never call this.
 */
final class HoldingWriter
{
    public static function confirm(Domain $d, string $expiry, ?string $operationKey, array $changes = [], array $policy = []): void
    {
        $revision = $d->confirmed_revision + 1;
        $anchor = $operationKey === null ? ['kind' => 'adoption', 'expiry' => $expiry, 'confirmed_revision' => $revision]
            : ['expiry' => $expiry, 'operation_key' => $operationKey,
                ...($d->provenance === 'adopted' ? ['kind' => 'completed_operation', 'confirmed_revision' => $revision] : [])];
        $d->update([...$changes, 'status' => 'active', 'provider_expires_at' => $expiry, 'confirmed_revision' => $revision,
            'renewal_policy' => [...($d->renewal_policy ?? []), ...$policy, 'billing_anchor' => $anchor]]);
    }
}
