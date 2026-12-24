<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Transfer\Input;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{OwnerFormValidation, OwnerNameservers};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionRetryProof, OperationEvent, Operations};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Profiles;
use Paymenter\Extensions\Servers\Domains\Support\FreshTransaction;
/** A transfer keeps the nameservers the domain has now. A registrar that would set its own is sent the registry's list, unless the customer
 * chose others. An order is claimed only with a list saved here. Until then it waits, and setup lets the customer name them. */
final class TransferNameservers
{
    public const ENTER = 'Enter your nameservers to start the transfer.';
    public static function kept(Operation $op): bool
    { return $op->action === 'transfer' && Profiles::of($op->registrar_key)?->transferCustomNameservers && !($op->payload['nameservers'] ?? []); }
    /** The registry's list as the registrar takes it, or null. */
    public static function usable(Operation $op, ?array $hosts): ?array
    { try { return OwnerNameservers::parse(implode("\n", $hosts ?? []), false, $op->registrar_key, $op->domain->domain); } catch (OwnerFormValidation) { return null; } }
    /** The list saved for the send, or null. */
    public static function saved(Operation $op): ?array { return self::usable($op, $op->policy['nameservers_read']['hosts'] ?? null); }
    public static function missing(Operation $op): bool { return self::kept($op) && self::saved($op) === null; }
    /** The registry lists a host under the domain itself, which the registrar can't take before it holds the domain. */
    public static function inside(Operation $op): bool
    { return array_filter($op->policy['nameservers_read']['hosts'] ?? [], static fn ($host) => str_ends_with('.'.$host, '.'.$op->domain->domain)) !== []; }
    /** Why the customer has to name the nameservers, or null. */
    public static function reason(Operation $op): ?string
    {
        $read = $op->policy['nameservers_read'] ?? null; $hosts = $read['hosts'] ?? null;
        if ($read === null || !self::missing($op)) { return null; }
        return match (true) {
            $hosts === null => 'We couldn’t read your nameservers. We’ll try again.',
            self::inside($op) => 'Ask your host for nameservers that don’t end in .'.$op->domain->domain.'.',
            count($hosts) === 1 => 'Your domain needs at least two nameservers.',
            default => self::ENTER,
        };
    }
    /** Setup takes the nameservers: 'checking' while the registry has not answered, as we ask again by ourselves and naming them is a choice, else 'required'.
     * Null when none are missing or the transfer cutoff passed. The status and the setup link both follow this. */
    public static function setup(Operation $op, ?\DateTimeImmutable $now = null): ?string
    {
        if ($op->state === 'held' || self::reason($op) === null || !TransferInputs::beforeDeadline($op, $now ?? app(Clock::class)->now())) { return null; }
        return $op->policy['nameservers_read']['hosts'] === null ? 'checking' : 'required';
    }
    /** Ask the registry before a paid order is first claimed, at most once in 15 minutes, as the sweep comes by more often. An answer we can't use never replaces a saved list. */
    public static function read(Operation $op, TransferPrecheck $registry, \DateTimeImmutable $now): Operation
    {
        $open = static fn (Operation $op): bool => self::kept($op) && isset($op->policy['paid_at']) && AcquisitionRetryProof::virgin($op);
        $last = $op->policy['nameservers_read']['at'] ?? null;
        if (!$open($op) || $last !== null && new \DateTimeImmutable($last) > $now->modify('-15 minutes')) { return $op; }
        $hosts = $registry->nameservers($op->domain->domain, $now);
        try {
            return FreshTransaction::run(static function () use ($op, $open, $hosts, $now): Operation {
                $op = HoldingLocks::take($op->domain)['operations']->firstWhere('id', $op->id);
                if ($open($op)) { Operations::apply($op, OperationEvent::Note, ['policy' => [...$op->policy, 'nameservers_read' => ['at' => $now->format(DATE_ATOM), 'hosts' => self::usable($op, $hosts) ?? self::saved($op) ?? $hosts]]]); }
                return $op;
            });
        } catch (\DomainException) { return $op; } // The account or the holding changed: the claim says how.
    }
}
