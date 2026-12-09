<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationSchema;
use Paymenter\Extensions\Servers\Domains\Services\TransferInputs;

/**
 * The waits a native operation can be in before its first attempt: unpaid, unpaid with a late receipt on its cancelled
 * invoice, paid and unclaimed, marked paid but short after a reversal, paid and missing its transfer code, and holding
 * a code before or after payment. Tests reach a wait through checkout, billing, payment, input or a worker, then check
 * it here. Each check reads every fact fresh: the stored state and reason, the native invoice and its line, the net
 * money settled on it, the transfer inputs, and no attempt row on any step. Two outcomes that are not waits take the
 * same facts: a row held before any attempt, and a paid transfer that its code released to the worker. Attempted
 * history keeps its own token checks, and label maps and history rows take a stored pair from seed().
 */
final class StoredWait
{
    private const PAIRS = [
        'payment' => ['state' => 'awaiting_payment', 'safe_code' => null],
        'code' => ['state' => 'awaiting_code', 'safe_code' => 'transfer_code_required'],
    ];

    /** $covered states whether succeeded money covers the invoice total (always, for a complimentary order). */
    private function __construct(private readonly string $kind, private readonly Operation $op, private readonly string $invoice,
        private readonly bool $covered, private readonly ?string $reason = null) {}

    /** Billed and not fully paid. The invoice status is stated: pending, or cancelled while closure still waits. */
    public static function unpaid(Operation $op, string $invoiceStatus): self
    {
        if (!in_array($invoiceStatus, ['pending', 'cancelled'], true)) { throw new InvalidArgumentException('An unpaid wait has a pending or cancelled invoice.'); }
        return new self('unpaid', $op, $invoiceStatus, false);
    }

    /** Still waiting after its invoice was cancelled, though a late receipt now covers it: closure refuses, money stays known. */
    public static function lateReceipt(Operation $op): self { return new self('late-receipt', $op, 'cancelled', true); }

    /** Marked paid, but a later reversal leaves its money short: the payment wait stays and nothing claims it. */
    public static function paidShort(Operation $op): self { return new self('paid-short', $op, 'paid', false); }

    /** Fully paid (or complimentary) and not yet claimed by its worker. */
    public static function paidUnclaimed(Operation $op): self { return new self('paid-unclaimed', $op, 'paid', true); }

    /** A paid transfer whose owner never entered a code: payment time and its 30 day deadline are exact. */
    public static function missingCode(Operation $op): self { return new self('missing-code', $op, 'paid', true); }

    /** An unpaid transfer whose owner saved a code first: the code has its saved time and there is no payment time. */
    public static function codeBeforePayment(Operation $op): self { return new self('code-before-payment', $op, 'pending', false); }

    /** A paid transfer that is still waiting for its worker after its owner saved a code: input facts and payment time exact. */
    public static function codeAfterPayment(Operation $op): self { return new self('code-after-payment', $op, 'paid', true); }

    /** Not a wait: a code saved on a paid transfer waiting for it releases the work to its worker, still with no attempt. */
    public static function codeQueued(Operation $op): self { return new self('code-queued', $op, 'paid', true); }

    /** Held before any attempt, with its stated reason and invoice status: not a wait, but the same facts apply. */
    public static function heldBeforeAttempt(Operation $op, string $reason, string $invoiceStatus): self
    {
        if (!in_array($invoiceStatus, ['pending', 'paid', 'cancelled'], true)) { throw new InvalidArgumentException('Unknown invoice status.'); }
        return new self('held', $op, $invoiceStatus, $invoiceStatus === 'paid', $reason);
    }

    /** The stored pair, only for label maps, transition and malformed-history rows. Never compare a wait with it. */
    public static function seed(string $wait): array { return self::PAIRS[$wait]; }

    public function check(string $label): void
    {
        $op = Operation::findOrFail($this->op->id);
        $label .= ' ('.$this->kind.' wait)';
        self::same($this->pair(), $op->only(['state', 'safe_code']), $label.': stored state and reason');
        $invoice = DB::table('invoices')->where('id', $op->invoice_id)->first();
        expect($invoice !== null, $label.': native invoice exists');
        $item = DB::table('invoice_items')->where('id', $op->invoice_item_id)->first();
        self::same([(int) $invoice->id, $op->currency], [(int) ($item?->invoice_id ?? 0), $invoice->currency_code], $label.': invoice line and currency');
        $total = (int) DB::table('invoice_items')->where('invoice_id', $invoice->id)->get()->sum(static fn ($row) => self::minor($row->price) * (int) $row->quantity);
        // Settled money is net of refunds, as native money reads it: a refunded receipt leaves the invoice short.
        $settled = (int) DB::table('invoice_transactions')->where('invoice_id', $invoice->id)->where('status', 'succeeded')->get()
            ->sum(static fn ($row) => self::minor($row->amount) - self::minor($row->refunded_amount ?? '0.00'));
        $complimentary = $op->funding_basis === 'complimentary';
        self::same([$this->invoice, $this->covered], [$invoice->status, $complimentary || $settled >= $total], $label.': invoice status and settled money');
        self::same(0, self::attemptRows($op), $label.': no attempt row on any step');
        $policy = $op->policy ?? [];
        if ($this->kind === 'missing-code') {
            self::same([false, false, false], [isset($op->payload['epp']), array_key_exists('code_saved_at', $policy), array_key_exists('code_cleared', $policy)], $label.': no code was ever entered');
        } elseif (in_array($this->kind, ['code-before-payment', 'code-after-payment', 'code-queued'], true)) {
            self::same([true, true], [TransferInputs::validCode($op->payload['epp'] ?? null), is_string($policy['code_saved_at'] ?? null)], $label.': saved code and its time');
        }
        if ($this->kind === 'code-before-payment') {
            self::same(false, array_key_exists('paid_at', $policy), $label.': no payment time before payment');
        } elseif (in_array($this->kind, ['missing-code', 'code-after-payment', 'code-queued'], true)) {
            $paidAt = $complimentary ? $op->created_at->utc()->format(DATE_ATOM) : self::fullSettlement($op, $total);
            expect($paidAt !== null, $label.': the invoice has a full settlement time');
            self::same([$paidAt, (new DateTimeImmutable((string) $paidAt))->modify('+30 days')->format(DATE_ATOM)],
                [$policy['paid_at'] ?? null, TransferInputs::deadline($op, new DateTimeImmutable('9999-12-31T00:00:00Z'))?->format(DATE_ATOM)], $label.': payment time and deadline');
        }
    }

    /** An action that returns an operation must return this one, in the expected state and reason. */
    public function returned(mixed $result, string $label): void
    {
        if (!$result instanceof Operation) { return; }
        self::same([(int) $this->op->id, $this->pair()], [(int) $result->id, $result->only(['state', 'safe_code'])], $label.' ('.$this->kind.' wait): returned operation');
    }

    private function pair(): array
    {
        return match ($this->kind) {
            'missing-code' => self::PAIRS['code'], 'code-queued' => ['state' => 'queued', 'safe_code' => null],
            'held' => ['state' => 'held', 'safe_code' => $this->reason], default => self::PAIRS['payment'],
        };
    }

    /** Every attempt row on every step of the operation, released and sealed ones included. */
    private static function attemptRows(Operation $op): int
    {
        return DB::table(OperationSchema::ATTEMPTS)->whereIn('step_id', DB::table(OperationSchema::STEPS)->where('operation_id', $op->id)->select('id'))->count();
    }

    /** When the invoice first became fully paid: its audited Paid change, else the succeeded receipt that completed it. */
    private static function fullSettlement(Operation $op, int $total): ?string
    {
        $utc = static fn ($at): string => (new DateTimeImmutable((string) $at))->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM);
        foreach (DB::table('audits')->where('auditable_type', App\Models\Invoice::class)->where('auditable_id', $op->invoice_id)->orderBy('id')->get() as $audit) {
            $old = json_decode($audit->old_values ?? '{}', true); $new = json_decode($audit->new_values ?? '{}', true);
            if (($new['status'] ?? null) === 'paid' && ($old['status'] ?? null) !== 'paid') { return $utc($audit->created_at); }
        }
        $net = 0;
        foreach (DB::table('invoice_transactions')->where('invoice_id', $op->invoice_id)->where('status', 'succeeded')->orderBy('created_at')->orderBy('id')->get() as $row) {
            $net += self::minor($row->amount);
            if ($net >= $total) { return $utc($row->created_at); }
        }
        return null;
    }

    /** A failed fact names what was found, so the report shows the actual row. */
    private static function same(mixed $expected, mixed $actual, string $label): void
    { same($expected, $actual, $label.': expected '.json_encode($expected).', found '.json_encode($actual)); }

    private static function minor(mixed $amount): int { return (int) round(((float) $amount) * 100); }
}

/**
 * Runs one direct wait proof action and checks its stated outcome: the send count unchanged, a returned operation
 * being this one in the expected state, and the expected wait afterwards. A refused action must throw a refusal and
 * leave the same wait.
 */
function checkedWait(StoredWait $expected, Closure $action, Closure $sends, string $label): mixed
{
    $before = $sends(); $result = $action();
    same($before, $sends(), $label.': no send'); $expected->returned($result, $label); $expected->check($label);
    return $result;
}

function refusedWait(StoredWait $expected, Closure $action, Closure $sends, string $label): void
{
    $before = $sends(); commerceReject($action);
    same($before, $sends(), $label.': no send'); $expected->check($label);
}

/**
 * Runs one attempted action and compares what its own consumers saw with what the test expects: $observed($result)
 * returns those observations (tokens by value, each callback reached, the outcome and the send count). An attempt is
 * proved by these observations only; it never stands in for a wait checkpoint.
 */
function checkedAttempt(array $expected, Closure $action, Closure $observed, string $label): mixed
{
    $result = $action();
    $actual = $observed($result);
    same($expected, $actual, $label.': expected '.json_encode($expected).', found '.json_encode($actual));
    return $result;
}

/** Every step, attempt and evidence row of one operation, in id order and exactly as stored. */
function retainedLedger(int $operationId): array
{
    $rows = static fn ($query): array => $query->orderBy('id')->get()->map(static fn ($row): array => (array) $row)->all();
    $steps = DB::table(OperationSchema::STEPS)->where('operation_id', $operationId);
    return ['steps' => $rows(clone $steps), 'attempts' => $rows(DB::table(OperationSchema::ATTEMPTS)->whereIn('step_id', (clone $steps)->select('id'))),
        'evidence' => $rows(DB::table(OperationSchema::EVIDENCE)->where('operation_id', $operationId))];
}
