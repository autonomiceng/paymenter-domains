<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal;
use App\Models\Invoice;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Money\StripeGateway;
use Paymenter\Extensions\Servers\Domains\Services\FreshTransaction;
/** AE Stripe can hold a payment on an invoice before any native payment row exists. Renewal debt closes or gets a
 * replacement only after the configured owner cancelled every payment on it, rechecked under the owner scope before
 * the write. With no AE Stripe row at all, the native payment proofs decide alone. */
final readonly class PaymentClearance
{
    private function __construct(private ?StripeGateway $owner, private ?int $row, private int $user, private array $invoices) {}
    /** Outside every transaction, because cancelling may call Stripe. Null defers: a payment is still open. A configured
     * owner that cannot be read, even a disabled or deleted one, throws and never counts as cleared. */
    public static function clear(int $user, iterable $invoiceIds): ?self
    {
        if (DB::transactionLevel() !== 0) { throw new \LogicException('Renewal payments clear outside transactions.'); }
        if (($ids = self::ids($invoiceIds)) === []) { return new self(null, null, $user, []); }
        $row = StripeGateway::discover()[0] ?? null; $owner = $row ? StripeGateway::clearing($row) : null;
        if ($owner) {
            $invoices = Invoice::whereIn('id', $ids)->orderBy('id')->get();
            if ($invoices->count() !== count($ids) || $invoices->contains(fn ($invoice) => (int) $invoice->user_id !== $user)) {
                throw new \DomainException('Renewal invoice owner changed.');
            }
            foreach ($invoices as $invoice) { if (!$owner->cancel($invoice)) { return null; } }
        }
        return new self($owner, $row === null ? null : (int) $row->id, $user, $ids);
    }
    /** The outer transaction: the owner scope when invoices were cleared, else a Domains transaction. HoldingLocks go inside. */
    public function transaction(): \Closure
    {
        [$owner, $user] = [$this->owner, $this->user];
        return $owner && $this->invoices ? static fn (\Closure $work): mixed => $owner->scope($user, $work) : FreshTransaction::run(...);
    }
    /** Inside transaction() after HoldingLocks, before the terminal write or replacement issue. Callers check inside the
     * decision, so every contention retry checks again: same owner row, cleared invoices only, and no payment open. */
    public function allows(array $l, iterable $invoiceIds): bool
    {
        $ids = self::ids($invoiceIds);
        if ($ids === [] || array_diff($ids, $this->invoices)) { return $ids === []; }
        $row = StripeGateway::discover()[0] ?? null;
        if (($row === null ? null : (int) $row->id) !== $this->row) { return false; }
        foreach ($ids as $id) {
            $invoice = $l['invoices']->firstWhere('id', $id);
            if (!$invoice || (int) $invoice->user_id !== $this->user || $this->owner?->open($invoice)) { return false; }
        }
        return true;
    }
    private static function ids(iterable $ids): array
    { return collect($ids)->filter()->map(fn ($id) => (int) $id)->unique()->sort()->values()->all(); }
}
