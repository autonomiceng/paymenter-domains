<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Money\Allocations;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Money\Returns\{DisputeRecoveries, ReceiptReturns};

/** One account credit movement that a locked decision chose. Each kind fixes its direction and key; callers pass positive amounts.
 * $minor is the native invoice row amount: negative returns receipt shares as credit, positive takes credit. */
final readonly class Posting
{
    private function __construct(public ?Operation $op, public ?int $invoiceId, public string $increment, public int $minor, public array $split) {}

    /** The operation's return, or its next late return once the first is recorded; $money is the locked invoice record. */
    public static function returned(Operation $op, array $money, int $minor, array $split): self
    { return new self($op, null, ReceiptReturns::increment($op, $money), -$minor, $split); }

    /** Receipt shares received after the operation closed, keyed by payment row. */
    public static function late(Operation $op, array $money, array $payments): self
    { return new self($op, null, ReceiptReturns::nextLate($op, $money), -array_sum(array_column($payments, 'amount_minor')), array_column($payments, 'amount_minor', 'id')); }

    /** A voided gateway allocation returns its receipt share once. */
    public static function voidRelease(Operation $op, string $allocation, int $receipt, int $minor): self
    { return new self($op, null, 'void:'.hash('sha256', $allocation), -$minor, [$receipt => $minor]); }

    /** Returned credit applied to the lost dispute bill, retaining its original receipt share. */
    public static function recovery(Operation $op, int $increment, string $dispute, int $receipt, int $minor, int $bill): self
    { return new self($op, $bill, 'recovery:'.DisputeRecoveries::key((string) $increment, $dispute), $minor, [$receipt => $minor]); }

    /** Native auto-pay of a new invoice from account credit. */
    public static function autoPay(int $invoiceId, int $minor): self
    { return new self(null, $invoiceId, '', $minor, []); }
}
