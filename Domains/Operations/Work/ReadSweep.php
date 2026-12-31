<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations\Work;

use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\AccountBinding;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\FairDueScan;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationEvent;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget;
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferPolling;

/** The holding and catalogue producers share one window across accounts. Paid checks run in separate jobs. */
final class ReadSweep
{
    /** Headroom for the longer of the two routine read groups. */
    public const RESERVE = 255;
    private static ?self $current = null;
    private ?\DateTimeImmutable $until = null;
    private function __construct(private readonly Clock $clock) {}

    public static function run(Clock $clock, \Closure $run): mixed
    {
        if (self::$current) { return $run(); }
        self::$current = new self($clock);
        try { return $run(); } finally { self::$current = null; }
    }

    /** Stop starting new groups after 30 seconds. An admitted group keeps its own request deadline. */
    public static function room(): bool
    {
        $s = self::$current;
        if (!$s) { return true; }
        $s->until ??= $s->clock->now()->modify('+30 seconds');
        return $s->clock->now() < $s->until;
    }

    /** Record the next producer before starting one that might take the whole turn. */
    public static function rotate(Clock $clock, \Closure $start): void
    {
        self::run($clock, static function () use ($start): void {
            $next = (int) FairDueScan::position('read_sweep')->after_id;
            foreach ([$next, 1-$next] as $index) {
                if (!self::room() || !FairDueScan::room($index ? self::RESERVE : 250)) { break; }
                FairDueScan::save('read_sweep', 0, ['after_id'=>1-$index]);
                $start($index ? 'offer' : 'holding');
            }
        });
    }

    /** An enqueued check may run after this sweep. Keep its whole 25-read request inside the shared minute. */
    public static function ceiling(AccountBinding $binding, \DateTimeImmutable $at): int
    {
        $sent = Operation::where('server_id', $binding->serverId)->where('account_fingerprint', $binding->fingerprint)
            ->whereIn('state', OperationEvent::UNCONFIRMED);
        foreach ($sent->cursor() as $op) {
            if (RuntimeCandidates::handler($op, $at, true, true) !== null
                || $op->action === 'transfer' && TransferPolling::reading($op, $at->getTimestamp())) {
                return AccountReadBudget::SEARCH_AND_BACKGROUND_LIMIT - 25;
            }
        }
        return AccountReadBudget::SCHEDULED_LIMIT;
    }
}
