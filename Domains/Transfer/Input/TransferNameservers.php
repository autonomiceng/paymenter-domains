<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Transfer\Input;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{OwnerFormValidation, OwnerNameservers};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionRetryProof, OperationEvent, Operations};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Profiles;
use Paymenter\Extensions\Servers\Domains\Support\FreshTransaction;
/** A transfer keeps the nameservers the domain has now. A registrar that would set its own is sent the registry's list, read just before
 * the send and saved with the attempt, unless the customer chose others. Without a list it can take, the order waits and the customer is asked. */
final class TransferNameservers
{
    public static function kept(Operation $op): bool
    { return $op->action === 'transfer' && Profiles::of($op->registrar_key)?->transferCustomNameservers && !($op->payload['nameservers'] ?? []); }
    /** The registry's list as the registrar takes it, or null. */
    public static function usable(Operation $op, ?array $hosts): ?array
    { try { return OwnerNameservers::parse(implode("\n", $hosts ?? []), false, $op->registrar_key, $op->domain->domain); } catch (OwnerFormValidation) { return null; } }
    /** Why the customer has to name the nameservers, or null. */
    public static function reason(Operation $op): ?string
    {
        $read = $op->policy['nameservers_read'] ?? null;
        if ($read === null || !self::kept($op) || self::usable($op, $read['hosts']) !== null) { return null; }
        return match (true) {
            $read['hosts'] === null => 'We couldn’t read your current nameservers. We’ll try again, or you can enter them.',
            count($read['hosts']) < 2 => 'The registry lists fewer than two nameservers for this domain.',
            default => 'We can’t keep your current nameservers ('.implode(', ', $read['hosts']).') during this transfer.',
        };
    }
    /** Ask the registry before a paid order is first claimed, because a claim closes setup. At most once in 15 minutes, as the sweep comes by more often. */
    public static function read(Operation $op, TransferPrecheck $registry, \DateTimeImmutable $now): Operation
    {
        $open = static fn (Operation $op): bool => self::kept($op) && isset($op->policy['paid_at']) && AcquisitionRetryProof::virgin($op);
        $last = $op->policy['nameservers_read']['at'] ?? null;
        if (!$open($op) || $last !== null && new \DateTimeImmutable($last) > $now->modify('-15 minutes')) { return $op; }
        $hosts = $registry->nameservers($op->domain->domain, $now);
        try {
            return FreshTransaction::run(static function () use ($op, $open, $hosts, $now): Operation {
                $op = HoldingLocks::take($op->domain)['operations']->firstWhere('id', $op->id);
                if ($open($op)) { Operations::apply($op, OperationEvent::Note, ['policy' => [...$op->policy, 'nameservers_read' => ['at' => $now->format(DATE_ATOM), 'hosts' => $hosts]]]); }
                return $op;
            });
        } catch (\DomainException) { return $op; } // The account or the holding changed: the claim says how.
    }
}
