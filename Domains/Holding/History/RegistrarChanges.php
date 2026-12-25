<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\History;
use Illuminate\Support\Collection;
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use Paymenter\Extensions\Servers\Domains\Data\DomainSnapshot;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementProgress;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Presentation\RequestStatus;
/** A setting that a registrar read found changed while no request of ours could have changed it: one event each, for the domain's history. */
final class RegistrarChanges
{
    public const KIND = 'registrar_change';
    /** Requests that also change a setting other than their own. */
    private const ALSO = ['nameservers' => ['forwarding'], 'expiry' => ['register', 'transfer', 'renew']];
    /** Compares two complete reads of the same holding. The first one, or the first after the registrar said the domain isn't there, has nothing to differ from.
     * The caller holds the domain's locks and its transaction. */
    public static function record(Domain $d, ?DomainSnapshot $read, bool $absent, Collection $operations, \DateTimeImmutable $now): void
    {
        $saved = $d->observation ?? []; $last = $saved['complete_read'] ?? null; $holding = ObservationRecords::identity($d);
        if ($absent || $read?->owned === false) { if ($last !== null) { unset($saved['complete_read']); $d->update(['observation' => $saved]); } return; }
        // A reply without a usable nameserver list was not read in full either.
        if (!$read?->complete() || $read->nameservers?->state !== 'observed' || $d->provider_domain_id !== null && $read->providerReference !== $d->provider_domain_id) { return; }
        $servers = array_map(static fn (string $host) => strtolower(rtrim($host, '.')), $read->nameservers->nameservers); sort($servers);
        $same = ($last['holding'] ?? null) === $holding; $since = $same ? strtotime($last['at']) : 0;
        // A request of ours that was open at any time since the last complete read may have made the change.
        $ours = $operations->filter(static fn (Operation $op) => !in_array($op->state, RequestStatus::FINISHED, true) || $op->completed_at?->getTimestamp() >= $since)
            ->map(static fn (Operation $op) => ManagementProgress::setting($op->action))->all();
        // A registrar can answer everything but the privacy. The last known one then stays to compare with, unless a request of ours may have changed it.
        $known = $same && !in_array('privacy', $ours, true) ? $last['values']['privacy'] : null;
        $values = ['nameservers' => $servers, 'lock' => $read->locked, 'privacy' => $read->privacy ?? $known, 'expiry' => substr($read->expiry->value, 0, 10)];
        $d->update(['observation' => [...$saved, 'complete_read' => ['holding' => $holding, 'at' => $now->format(DATE_ATOM), 'values' => $values]]]);
        if (!$same) { return; }
        foreach ($values as $setting => $to) {
            $from = $last['values'][$setting];
            if ($from === null || $to === null || $from === $to || array_intersect([$setting, ...self::ALSO[$setting] ?? []], $ours)) { continue; }
            // Our own renewal reaches the holding before the registrar's read shows it.
            if ($setting === 'expiry' && $to === $d->provider_expires_at?->format('Y-m-d')) { continue; }
            Audit::append((int) $d->id, self::KIND, ['data' => compact('setting', 'from', 'to'), 'at' => $now->format(DATE_ATOM)], type: 'domain', owner: (int) $d->user_id);
        }
    }
}
