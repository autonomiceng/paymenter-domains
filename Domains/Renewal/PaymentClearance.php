<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal;
use App\Models\Invoice;
use Paymenter\Extensions\Servers\Domains\Contracts\ChangeReason;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Money\{MoneyDecisions, StripeGateway};
use Paymenter\Extensions\Servers\Domains\Support\FreshTransaction;

/** The debt writers demand clearance under the configured payment owner's scope. Only a rolled-back demand can
 * authorize cancellation; the next decision repeats all native proofs, with no retained clearance for any invoice. */
final class PaymentClearance
{
    private static ?self $active = null;
    private function __construct(private readonly int $user, private readonly ?int $row, private readonly ?StripeGateway $owner,
        private readonly ?\Throwable $failure = null) {}

    private static function configured(int $user): self
    {
        $row = null;
        try {
            $row = StripeGateway::clearanceRow();
            return new self($user, $row === null ? null : (int) $row->id, $row ? StripeGateway::checked($row) : null);
        } catch (\Throwable $e) {
            if (MoneyDecisions::contention($e)) { throw $e; }
            return new self($user, $row === null ? null : (int) $row->id, null, $e);
        }
    }

    private static function unavailable(\Throwable $e, bool $unreadable = true): never
    {
        if (MoneyDecisions::contention($e)) { throw $e; }
        throw new PaymentClearanceFailure(previous: $e, unreadable: $unreadable);
    }

    private function refresh(): self
    {
        $fresh = self::configured($this->user);
        if ($fresh->failure) { self::unavailable($fresh->failure); }
        if (!$fresh->owner || $fresh->row !== $this->row) { throw new PaymentClearanceFailure; }
        return $fresh;
    }

    private function decide(\Closure $work, ?PaymentClearanceFailure &$demand = null): mixed
    {
        $entered = false;
        $decision = function () use ($work, &$entered, &$demand): mixed {
            $entered = true; self::$active = $this;
            try { return $work(); }
            catch (PaymentClearanceFailure $e) { $demand = $e; throw $e; }
            finally { self::$active = null; }
        };
        try { return $this->owner ? $this->owner->scope($this->user, $decision) : FreshTransaction::run($decision); }
        catch (\Throwable $e) {
            // Even with an unreadable owner, validation and retained-invoice returns need no clearance.
            // A native decision may run, but any demand below will fail rather than accept absence.
            if (!$entered && $this->owner && DB::transactionLevel() === 0 && !MoneyDecisions::contention($e)) {
                return (new self($this->user, $this->row, null, $e))->decide($work, $demand);
            }
            throw $e;
        }
    }

    /** MoneyDecisions opens a new scope on each contention retry. Only a payment-open refusal is replayed here. */
    public static function transaction(int $user): \Closure
    { return static fn (\Closure $work): mixed => self::run($user, $work); }

    public static function manual(int $user, \Closure $work): mixed
    {
        try { return self::run($user, $work); }
        catch (PaymentClearanceFailure $e) { throw new \DomainException($e->getMessage(), 0, $e->openInvoices === null ? $e : null); }
    }

    /** A checked decision can inspect payments under the same locks. No second pass or cancellation. */
    public static function withoutCancellation(int $user, \Closure $work): mixed
    {
        if (DB::transactionLevel() !== 0) { throw new \LogicException('Renewal payments clear outside transactions.'); }
        try { return self::configured($user)->decide($work); }
        catch (\Exception $error) {
            // Only classify contention after the payment owner has rolled back the whole decision.
            if (DB::transactionLevel() === 0 && MoneyDecisions::contention($error)) { ChangeReason::BillingBusy->stop(); }
            throw $error;
        }
    }

    public static function run(int $user, \Closure $work): mixed
    {
        if (DB::transactionLevel() !== 0) { throw new \LogicException('Renewal payments clear outside transactions.'); }
        $scope = self::configured($user); $demand = null;
        try { return $scope->decide($work, $demand); }
        catch (PaymentClearanceFailure $e) {
            // A failure from an after-commit callback cannot authorize cancelling or replaying a committed decision.
            if ($demand !== $e || $e->openInvoices === null || DB::transactionLevel() !== 0) { throw $e; }
            $invoices = Invoice::whereIn('id', $e->openInvoices)->orderBy('id')->get();
            if ($invoices->count() !== count($e->openInvoices) || $invoices->contains(fn ($i) => (int) $i->user_id !== $user)) {
                throw new PaymentClearanceFailure;
            }
            $clear = true;
            foreach ($invoices as $invoice) {
                $fresh = $scope->refresh();
                try { if (!$fresh->owner->cancel($invoice)) { $clear = false; } }
                catch (\Throwable $error) { self::unavailable($error, unreadable: false); }
            }
            if (!$clear) { throw $e; }
            return $scope->refresh()->decide($work);
        }
    }

    /** The approval's payment state uses the same payment owner scope as its write checks. No HTTP here. */
    public static function awaitedPayment(Invoice $invoice): ?string
    {
        $scope = self::$active;
        if (!$scope || $scope->user !== (int) $invoice->user_id) {
            throw new \LogicException('Reading renewal payment state requires the invoice owner scope.');
        }
        if ($scope->failure) { self::unavailable($scope->failure); }
        try { return $scope->owner?->awaitedPayment($invoice); }
        catch (\Exception $error) { self::unavailable($error); }
    }

    /** Exact distinct paid invoice ids, selected by the locked native decision. No HTTP here. */
    public static function requireClear(array $l, iterable $invoiceIds): void
    {
        $ids = collect($invoiceIds)->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
        if (!$ids) { return; }
        if (DB::transactionLevel() !== 1 || ($l['advisory'] ?? true)) { throw new \LogicException('Renewal clearance requires writer locks.'); }
        $user = (int) $l['service']->user_id;
        $current = self::configured($user);
        if ($failure = self::$active?->failure ?? $current->failure) { self::unavailable($failure); }
        if (self::$active && (self::$active->row !== $current->row || self::$active->user !== $user)) {
            throw new PaymentClearanceFailure;
        }
        $open = [];
        foreach ($ids as $id) {
            $invoice = $l['invoices']->firstWhere('id', $id);
            if (!$invoice || (int) $invoice->user_id !== $user) { throw new PaymentClearanceFailure; }
            // AE refuses this read if the owner scope was not opened before HoldingLocks.
            try { if ($current->owner?->open($invoice)) { $open[] = $id; } }
            catch (\Throwable $e) { self::unavailable($e); }
        }
        if ($open) { throw new PaymentClearanceFailure($open); }
    }
}
