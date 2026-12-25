<?php
// Adapted from Enom 444f31c TransferOrders; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Transfer\Input;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationTerminalProof;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Money\Returns\{RefundPayment, RefundProof, Refunds};
use Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryInvoices;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{AcquisitionRetirement, ContactSetup};
use Paymenter\Extensions\Servers\Domains\Support\FreshTransaction;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{
    OperationClaims, OperationEvent, Operations, OperationWriter, Transition,
};
use Paymenter\Extensions\Servers\Domains\Presentation\StaffTime;
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferPayments;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeDomainGuard;
/** Owner POST boundary. CSRF, form keys, rate limits and raw input belong to the routes and controllers. */
final class TransferInputs
{
    private static bool $writing = false;
    private static ?Operation $clearing = null;
    private const OPEN = ['waiting', 'queued', 'held'];
    public function __construct(private readonly Clock $clock, private readonly Refunds $refunds) {}
    public static function validCode(#[\SensitiveParameter] mixed $code): bool
    {
        return is_string($code) && strlen($code) >= 1 && strlen($code) <= 512 && !preg_match('/[\x00-\x1f\x7f]/', $code);
    }
    public static function deadline(Operation $op, \DateTimeImmutable $now): ?\DateTimeImmutable
    {
        $v = $op->policy['paid_at'] ?? null;
        if (!is_string($v) || !preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\+00:00$/D', $v)) { return null; }
        try { $at = new \DateTimeImmutable($v); } catch (\Throwable) { return null; }
        return $at->format(DATE_ATOM) === $v && $at <= $now && $at >= $op->created_at ? $at->modify('+30 days') : null;
    }
    /** The date every page and notice shows for that deadline: the last full day before it, or null once that day is over. */
    public static function lastDay(\DateTimeImmutable $deadline, \DateTimeImmutable $now): ?string
    {
        $day = StaffTime::local($deadline->getTimestamp())->modify('-1 day');
        return StaffTime::local($now->getTimestamp())->format('Y-m-d') > $day->format('Y-m-d') ? null : StaffTime::day($day);
    }
    /** The transfer can still go to the registrar: its payment date is verified and its 30 day deadline has not passed. */
    public static function beforeDeadline(Operation $op, \DateTimeImmutable $now): bool
    {
        $deadline = self::deadline($op, $now);
        return $deadline !== null && $now < $deadline;
    }
    /** A staff hold freezes a saved code, but a missing one can still come in: release needs it. */
    public static function holdTakesCode(Operation $op): bool
    {
        return in_array($op->safe_code, ['contact_details_required', 'transfer_setup_review_required', 'new_account_review_required'], true)
            || $op->safe_code === 'staff_review_required' && !self::validCode($op->payload['epp'] ?? null);
    }
    public static function requireEditable(Operation $op, \DateTimeImmutable $now): void
    {
        if (array_key_exists('paid_at', $op->policy ?? []) && (!($d = self::deadline($op, $now)) || $now >= $d)) {
            throw new \DomainException('Transfer input cutoff reached.');
        }
    }
    /** Code entry and setup keep their cutoff; only frozen-code contact correction can outlive it. */
    public static function contactsEditable(Operation $op, \DateTimeImmutable $now): bool
    {
        $deadline = self::deadline($op, $now);
        if (!$deadline) { return false; }
        if ($now < $deadline) { return true; }
        $saved = $op->policy['code_saved_at'] ?? null;
        if (!self::validCode($op->payload['epp'] ?? null) || !is_string($saved)
            || !preg_match('/^\\d{4}-\\d\\d-\\d\\dT\\d\\d:\\d\\d:\\d\\d\\+00:00$/D', $saved)) { return false; }
        try { $at = new \DateTimeImmutable($saved); } catch (\Throwable) { return false; }
        return $at->format(DATE_ATOM) === $saved && $at >= $op->created_at && $at < $deadline;
    }
    public static function neverEntered(#[\SensitiveParameter] Operation $op): bool
    {
        return !isset($op->payload['epp']) && !array_key_exists('code_saved_at', $op->policy ?? [])
            && !array_key_exists('code_cleared', $op->policy ?? []);
    }

    /** Called by the terminal writer after it has recorded its proof, in the same locked transaction. */
    public static function clearTerminalCode(#[\SensitiveParameter] Operation $op): void
    {
        if ($op->action !== 'transfer' || !isset($op->payload['epp'])) { return; }
        if (DB::transactionLevel() < 1 || !in_array($op->getRawOriginal('state'), ['succeeded', 'rejected'], true)) {
            throw new \LogicException('Clearing a transfer code requires a locked terminal decision.');
        }
        $payload = $op->payload;
        unset($payload['epp']);
        self::$clearing = $op;
        try {
            if (!Operations::apply($op, OperationEvent::Note, ['payload' => $payload, 'policy' => [...($op->policy ?? []), 'code_cleared' => true]])) {
                throw new \DomainException('Transfer code could not be cleared.');
            }
        } finally { self::$clearing = null; }
    }

    public static function clearingCode(#[\SensitiveParameter] Operation $op): bool
    {
        return self::$clearing === $op && ($op->policy['code_cleared'] ?? null) === true
            && $op->payload === array_diff_key($op->getOriginal('payload'), ['epp' => true]);
    }

    public static function guard(#[\SensitiveParameter] Operation $op): void
    {
        if ($op->action !== 'transfer') { return; }
        $before = $op->getOriginal('policy') ?? []; $after = $op->policy ?? [];
        $clearing = self::clearingCode($op);
        if ((array_key_exists('paid_at', $before) && ($after['paid_at'] ?? null) !== $before['paid_at'])
            || (!$clearing && array_intersect_key($after, ['code_cleared' => true]) !== array_intersect_key($before, ['code_cleared' => true]))
            || (($before['code_cleared'] ?? null) === true && $op->isDirty('payload'))
            || (!self::$writing && (($after['code_saved_at'] ?? null) !== ($before['code_saved_at'] ?? null)
                || array_key_exists('code_saved_at', $after) !== array_key_exists('code_saved_at', $before)
                || array_key_exists('paid_at', $after) !== array_key_exists('paid_at', $before)
                || (!$clearing && ($op->payload['epp'] ?? null) !== ($op->getOriginal('payload')['epp'] ?? null))))) {
            throw new \DomainException('Transfer inputs require the owner input authority.');
        }
    }
    private static function write(\Closure $call): mixed
    {
        $old = self::$writing; self::$writing = true;
        try { return $call(); } finally { self::$writing = $old; }
    }
    private static function open(Operation $op, array $l): void
    {
        if ($op->action !== 'transfer' || $op->term !== 1 || !in_array($op->state, self::OPEN, true)
            || $op->completed_at !== null || $op->acquisitionStart() !== null || $op->acquisitionAttempt()?->digest() !== null
            || $l['domain']->status !== 'transfer_pending' || !in_array($l['service']->status, ['pending', 'active'], true)
            || $l['cancel']->contains('service_id', $l['service']->id) || $op->returnDecided() || $op->closeAuthority() !== null
            || $l['operations']->contains(static fn ($peer) => $peer->id !== $op->id && !OperationTerminalProof::safe($peer, $l['domain']))) {
            throw new \DomainException('Transfer inputs unavailable.');
        }
        RefundProof::requireUnsent($op, $l['domain']);
        if($op->funding_basis==='complimentary'){ComplimentaryInvoices::require($op,$l);}else{RefundPayment::requireLine($op, $l);}
    }
    private function payment(Operation $op, array $l): void
    {
        $invoice = $l['invoices']->firstWhere('id', $op->invoice_id);
        if ($invoice->status === 'pending') {
            if (array_key_exists('paid_at', $op->policy ?? [])) { throw new \DomainException('Transfer payment changed.'); }
            return;
        }
        if($op->funding_basis==='complimentary'){ComplimentaryInvoices::require($op,$l);}else{RefundPayment::requireCurrent($op, $l);}
        if (!array_key_exists('paid_at', $op->policy ?? [])) {
            $at = $op->funding_basis==='complimentary'?$op->created_at->utc()->format(DATE_ATOM):TransferPayments::recover($op, $l, $this->clock->now());
            if ($at === null) { throw new \DomainException('Transfer payment time is unverified.'); }
            self::write(fn () => Operations::apply($op, OperationEvent::Note, ['policy' => [...($op->policy ?? []), 'paid_at' => $at]]));
        }
        if (!self::deadline($op, $this->clock->now())) { throw new \DomainException('Transfer payment time is unverified.'); }
    }
    /** Issuance already owns the outer checkout locks; validate the Paid zero receipt before freezing its input clock. */
    public function complimentaryIssued(Operation $seed): void
    {
        if(DB::transactionLevel()!==1||$seed->funding_basis!=='complimentary'){throw new \DomainException('Complimentary receipt issuance required.');}
        $l=HoldingLocks::take($seed->domain);$op=$l['operations']->firstWhere('id',$seed->id);
        self::open($op,$l);$this->payment($op,$l);
        if(!self::validCode($op->payload['epp']??null)){Operations::apply($op, OperationEvent::Wait, ['safe_code'=>Operations::CODE_WAIT]);}
    }
    public function paymentAccepted(int $id): void
    {
        OperationClaims::outside(); $seed = Operation::findOrFail($id)->domain()->firstOrFail();
        FreshTransaction::run(function () use ($seed, $id): void {
            $l = HoldingLocks::take($seed); $op = $l['operations']->firstWhere('id', $id);
            self::open($op, $l); $this->payment($op, $l);
            if (isset($op->policy['paid_at']) && !self::validCode($op->payload['epp'] ?? null) && $op->state !== 'held') {
                Operations::apply($op, OperationEvent::Wait, ['safe_code' => Operations::CODE_WAIT]);
            }
        });
    }
    /** Reads only the POST body; returns no model, code or request content. No exception retains its cause. */
    public function submitCode(#[\SensitiveParameter] Request $request, int $id): void
    {
        try {
            OperationClaims::outside();
            if (!$request->isMethod('POST') || !$request->user() || $request->query->has('transfer_code')) { throw new \DomainException; }
            $code = $request->request->get('transfer_code');
            if (!self::validCode($code)) { throw new \DomainException; }
            $seed = Operation::findOrFail($id)->domain()->firstOrFail();
            FreshTransaction::run(function () use ($request, $id, $seed, $code): void {
                $l = HoldingLocks::take($seed); $op = $l['operations']->firstWhere('id', $id);
                if ((int) $l['user']->id !== (int) $request->user()->id) { throw new \DomainException; }
                self::open($op, $l); $this->payment($op, $l); self::requireEditable($op, $this->clock->now());
                if ($op->state === 'held' && !self::holdTakesCode($op)) { throw new \DomainException; }
                // Saving input does not send a transfer or release a staff hold. Paid work waits for its worker.
                $waiting = Operations::waitsForCode($op);
                self::write(fn () => Operations::apply($op, OperationEvent::EditInputs, ['payload' => [...($op->payload ?? []), 'epp' => $code],
                    'policy' => [...($op->policy ?? []), 'code_saved_at' => $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM)],
                    ...($waiting ? ['safe_code' => null] : [])], $waiting ? 'queued' : $op->state));
            });
        } catch (\Throwable) { throw new \DomainException('Transfer code could not be saved.'); }
    }
    /** Explicit single-operation timeout, no scheduler. Disposition persists if the credit step fails. A held complimentary
     * transfer with a saved code also closes at the deadline once proven unsent: no try can run then, and it has nothing to return. */
    public function expireMissingCode(int $id): ?array
    {
        OperationClaims::outside(); $seed = Operation::findOrFail($id)->domain()->firstOrFail();
        $credit = FreshTransaction::run(function () use ($seed, $id): bool {
            $l = HoldingLocks::take($seed); $op = $l['operations']->firstWhere('id', $id);
            if ($op->state === 'rejected') { return $op->safe_code === 'transfer_code_timeout' && $op->funding_basis !== 'complimentary'; }
            // A claimed hold is past input editing (open), so requireClosable proves it instead.
            $entered = !self::neverEntered($op); $close = $entered && $op->state === 'held' && $op->funding_basis === 'complimentary';
            if (!$close) { self::open($op, $l); }
            $this->payment($op, $l);
            $now = $this->clock->now();
            $deadline = self::deadline($op, $now);
            if (!$deadline || $now < $deadline || $entered && !$close) { return false; }
            if ($entered) {
                try { $prior = OperationTerminalProof::requireClosable($op, $l['domain'], $l['operations'], $now); } catch (\DomainException) { return false; }
                ComplimentaryInvoices::require($op, $l); OperationTerminalProof::recordUnsent($op, $prior, $now);
            } elseif (OperationWriter::at($now)->recordTerminal((int) $op->id, 'transfer_timeout', [
                'operation_key' => $op->operation_key, 'generation' => $op->authority_generation, 'deadline' => $deadline->format(DATE_ATOM),
            ]) !== Transition::Applied) { throw new \DomainException('Terminal proof already recorded.'); }
            ContactSetup::recoveryWrite(fn () => Operations::apply($op, OperationEvent::Close, ['safe_code' => 'transfer_code_timeout', 'completed_at' => $now]));
            if ($entered) { self::clearTerminalCode($op); }
            AcquisitionRetirement::retainClosure($op,$l['transactions']->where('invoice_id',$op->invoice_id),
                $l['invoices']->firstWhere('id',$op->invoice_id)?->status,$this->clock->now(),cancelled:true);
            $l['domain']->update(['status' => 'transfer_rejected']);
            NativeDomainGuard::terminal($l, $op);
            return $op->funding_basis !== 'complimentary';
        });
        return $credit ? $this->refunds->creditRejected($id) : null;
    }
}
