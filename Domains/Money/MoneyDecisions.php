<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Money;

use Paymenter\Extensions\Servers\Domains\Money\Native\{
    MoneyDecisions as NativeDecisions, MoneyLockContext, MoneyRequest, MoneyResult,
};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReviewRefused;
use Paymenter\Extensions\Servers\Domains\Support\FreshTransaction;

/** Adapter for holding policies that take the shared facts array. */
final class MoneyDecisions
{
    public const BUSY = NativeDecisions::BUSY;

    public static function run(MoneyRequest $request, \Closure $decide, ?\Closure $transaction = null): MoneyResult
    {
        return NativeDecisions::run($request, static fn (MoneyLockContext $locks) => $decide($locks->facts()), $transaction);
    }

    /** One staff step in a transaction of its own. A row that stayed busy refuses it with nothing changed, so staff can try again. */
    public static function staffStep(\Closure $work, ?\Closure $transaction = null): mixed
    {
        try { return ($transaction ?? FreshTransaction::run(...))($work); }
        catch (\Throwable $error) { throw self::contention($error) ? new StaffReviewRefused(self::BUSY, 0, $error) : $error; }
    }

    public static function contention(\Throwable $error): bool { return NativeDecisions::contention($error); }

}
