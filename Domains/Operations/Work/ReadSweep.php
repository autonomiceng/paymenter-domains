<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations\Work;

use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\AccountBinding;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationEvent;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget;

/** The holding and catalogue producers share one window across accounts. Paid checks run in separate jobs. */
final class ReadSweep
{
    private static ?self $current = null;
    private ?\DateTimeImmutable $until = null;
    private function __construct(private readonly Clock $clock) {}

    public static function run(Clock $clock, \Closure $run): mixed
    {
        if (self::$current) { return $run(); }
        self::$current = new self($clock);
        try { return $run(); } finally { self::$current = null; }
    }

    /** Start counting at the first routine producer, whichever the ring reaches first. */
    public static function deadline(): ?\DateTimeImmutable
    {
        $s = self::$current;
        if (!$s) { return null; }
        return $s->until ??= $s->clock->now()->modify('+30 seconds');
    }

    /** Leave a full wire timeout before starting another domain or catalogue group. */
    public static function room(int $seconds = 25): bool
    {
        $until = self::deadline();
        return !$until || self::$current->clock->now()->modify("+$seconds seconds") < $until;
    }

    /** An enqueued check may run after this sweep. Keep its whole 25-read request inside the shared minute. */
    public static function ceiling(AccountBinding $binding, \DateTimeImmutable $at): int
    {
        $sent = Operation::where('server_id', $binding->serverId)->where('account_fingerprint', $binding->fingerprint)
            ->whereIn('state', OperationEvent::UNCONFIRMED);
        foreach ($sent->cursor() as $op) {
            if (RuntimeCandidates::handler($op, $at, true, true) !== null) {
                return AccountReadBudget::SEARCH_AND_BACKGROUND_LIMIT - 25;
            }
        }
        return AccountReadBudget::SCHEDULED_LIMIT;
    }
}
