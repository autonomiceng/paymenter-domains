<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Money\Native;

use Paymenter\Extensions\Servers\Domains\Services\{FreshTransaction, MoneyOutcome, MoneyRequest, MoneyResult, MoneyScope, MoneyScopeChanged};
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Facades\DB;
/** One outer transaction under HoldingLocks per money decision. Contention rolls the whole transaction back and retries
 * once with fresh rows, then defers. The closure leaves provider calls and notifications to after commit and lets
 * database errors through: a caught one would let later statements commit without the locks the database released. */
final class MoneyDecisions
{
    public const BUSY='The system was busy and nothing changed. Try again.';
    /** @param \Closure(MoneyLockContext): mixed $decide
     * @param ?\Closure(\Closure): mixed $transaction opens each attempt's outer transaction in place of FreshTransaction */
    public static function run(MoneyRequest $request, \Closure $decide, ?\Closure $transaction = null): MoneyResult
    {
        if (DB::transactionLevel() !== 0) { throw new \LogicException('Money decisions do not nest.'); }
        $invoiceId = $request->scope === MoneyScope::Invoice ? $request->invoiceId : null;
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                $value = ($transaction ?? FreshTransaction::run(...))(static fn () => MoneyLockContext::decide($request, $invoiceId, $decide));
                return new MoneyResult($value === null ? MoneyOutcome::NoChange : MoneyOutcome::Applied, $value);
            } catch (\Throwable $e) {
                // A lock wait timeout may have undone only its statement. Retry after the outer rollback.
                // A scope miss reacquires every owner invoice in a fresh transaction.
                if ($invoiceId !== null && self::caused($e, MoneyScopeChanged::class)) { $invoiceId = null; continue; }
                if (!self::contention($e)) { return new MoneyResult(MoneyOutcome::Failed, error: $e); }
            }
        }
        return new MoneyResult(MoneyOutcome::Deferred);
    }
    private static function caused(\Throwable $error, string $class): bool
    {
        for (; $error !== null; $error = $error->getPrevious()) { if ($error instanceof $class) { return true; } }
        return false;
    }
    /** SQLSTATE 40001 or driver 1213/1205, on the error or any previous cause. No message matching. */
    public static function contention(\Throwable $error): bool
    {
        for (; $error !== null; $error = $error->getPrevious()) {
            if ($error instanceof DeadlockException) { return true; }
            if ($error instanceof \PDOException && ((string) $error->getCode() === '40001' || ($error->errorInfo[0] ?? null) === '40001'
                || in_array((int) ($error->errorInfo[1] ?? 0), [1213, 1205], true))) { return true; }
        }
        return false;
    }

}
