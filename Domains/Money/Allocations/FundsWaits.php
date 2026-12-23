<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Money\Allocations;
use Paymenter\Extensions\Servers\Domains\Data\Money;
use Paymenter\Extensions\Servers\Domains\Operations\FairDueScan;
use Paymenter\Extensions\Servers\Domains\Operations\Work\BalanceRetry;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountReadBudget, WriteMoney};
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationTerminalProof;
use App\Enums\InvoiceTransactionStatus;
use Illuminate\Support\Facades\{DB,Schema};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionResult, OperationAttempts, OperationWriter, StepKey, Transition, OperationEvent, Operations};
use Paymenter\Extensions\Servers\Domains\Models\{Account,Operation};
use Paymenter\Extensions\Servers\Domains\Money\Returns\{RefundPayment, RefundProof, Refunds};
use Paymenter\Extensions\Servers\Domains\Money\MoneyDecisions;
use Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryInvoices;
use Paymenter\Extensions\Servers\Domains\Money\Native\{MoneyOutcome, MoneyRequest};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\AcquisitionRetirement;
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\Renewal\{PaymentClearance,PaymentClearanceFailure,RenewalCode};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Profiles;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\{DomainBilling, LateRenewalQuote, RenewalCycles};
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\{RenewalDecision, RenewalRetries};
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeDomainGuard;
/** Acquisition funds deadline and the existing provider-safe renewal boundary. No provider I/O. */
final class FundsWaits
{
    public const RENEWAL_CLOSED = 'renewal_funds_expired';
    /** Days a new order waits for registrar funds before its money returns as account credit. */
    public const WAIT_DAYS = 3;
    public static function closedRenewal(Operation $op,\Paymenter\Extensions\Servers\Domains\Models\Domain $d): bool
    {
        return $op->action==='renew'&&$op->safe_code===self::RENEWAL_CLOSED&&OperationTerminalProof::safe($op,$d);
    }
    public static function elapsed(Operation $op,\DateTimeImmutable $now,bool $lock=false): bool
    {
        if($op->action==='renew'){
            return (($deadline=LateRenewalQuote::deadline($op))!==null&&$deadline<=$now)
                ||self::deadlinePassed(self::renewalDeadline($op),$now);
        }
        return self::deadlinePassed(AcquisitionResult::continuation($op, $lock)?->deadlineAt, $now);
    }

    /** A new order's funds wait ends this long after its first confirmed shortfall. */
    public static function deadline(\DateTimeImmutable $shortfall): int
    {
        return $shortfall->getTimestamp() + self::WAIT_DAYS * 86400;
    }

    public static function deadlinePassed(?int $deadline, \DateTimeImmutable $now): bool
    {
        return $deadline !== null && $deadline <= $now->getTimestamp();
    }

    /** A renewal's funds deadline, set once by its first balance refusal. */
    public static function renewalDeadline(Operation $op): ?int
    {
        return ($at = $op->getRawOriginal('deadline_at')) === null ? null : (int) $at;
    }

    /** The first balance refusal sets the renewal's funds deadline; a later one keeps it. The caller holds the operation lock. */
    public static function startRenewalWait(Operation $op, \DateTimeImmutable $until): void
    {
        if (self::renewalDeadline($op) === null) { Operations::schedule($op, ['deadline_at' => $until->getTimestamp()]); }
    }

    /** A refused login hides a top-up. A new order whose wait it cut into is decided by the first balance read after it: enough money lets the order go on. */
    private static function staysOpen(Operation $op, Account $account): bool
    {
        $wait = AcquisitionResult::continuation($op, true);
        if ((AccountReadBudget::lastRefused((int) $account->server_id) ?? 0) <= $wait->deadlineAt - self::WAIT_DAYS * 86400) { return false; }
        if (AccountReadBudget::balanceUnseen($account)) { return true; }
        $cost = BalanceRetry::from($op)?->cost; $seen = $account->balance_observation;
        if ($cost === null || !WriteMoney::sufficient(new Money($seen['amount'], $seen['currency']), $cost)) { return false; }
        AcquisitionResult::clearShortfall($op, $wait);
        return true;
    }

    private static function due(Operation $op, \DateTimeImmutable $now, bool $lock = false): bool
    {
        $waiting = $op->action === 'renew' ? in_array($op->state, ['held', 'queued', 'waiting'], true)
            : in_array($op->state, ['held', 'queued'], true) && $op->completed_at === null && Operations::worker($op) === null;
        return $waiting && (self::elapsed($op, $now, $lock) || RenewalRetries::refusedTooLate($op, $now));
    }

    /** Only staff return the payment of a renewal the registrar refused. One released too late to send goes back on hold with that answer. */
    private static function holdRefused(Operation $op, array $l, string $refusal, \DateTimeImmutable $now): void
    {
        OperationWriter::at($now)->releaseCurrent((int) $op->id, StepKey::renew());
        $hold = RenewalDecision::hold($refusal, false, array_sum(RenewalFunding::payments($op, $l)) > 0);
        Operations::apply($op, OperationEvent::Defer, ['safe_code' => $refusal, 'policy' => [...$op->policy, 'renewal_execution' => $hold['renewal_execution']]], $hold['state']);
    }

    /** Same unsent closure for a collection deadline and a cancelled receipt already in flight. */
    public static function closeRenewal(Operation $op,array $l,\DateTimeImmutable $now,?array $receipts=null): void
    {
        if($op->action!=='renew'||!RenewalCycles::registrarVirgin($op)||!in_array($op->funding_basis,['paid_invoice','complimentary'],true)
            ||$op->base_expires_at?->format('Y-m-d')!==$l['domain']->provider_expires_at?->format('Y-m-d')){throw new \DomainException('Renewal funds outcome needs review.');}
        RefundProof::requireUnsent($op,$l['domain']);
        $complimentary=$op->funding_basis==='complimentary';
        if($complimentary){ComplimentaryInvoices::require($op,$l);$receipts=null;}
        if(!$complimentary&&$receipts===null&&($deadline=LateRenewalQuote::deadline($op))!==null&&$deadline<=$now){
            $rows=$l['transactions']->where('invoice_id',$op->invoice_id);
            if($rows->contains('status',InvoiceTransactionStatus::Processing)){throw new \DomainException('Renewal payment is still processing.');}
            // The cutoff closes collection, even when settled receipts could not fund a renewal.
            $receipts=$rows->pluck('id')->all();
        }
        if(!$complimentary){
            if($receipts===null){RefundPayment::requireCurrent($op,$l,closing:true);}else{RefundPayment::requireLine($op,$l);}
            PaymentClearance::requireClear($l,[$op->invoice_id]);
        }
        // The closure proof is the terminal row alone.
        $terminal=['operation_key'=>$op->operation_key,'generation'=>$op->authority_generation,'invoice_id'=>$op->invoice_id];
        // These are retained receipt identities, never the empty zero-money retirement proof.
        if($receipts!==null){$terminal['transactions']=$receipts;}
        Operations::apply($op, OperationEvent::Close, ['safe_code'=>self::RENEWAL_CLOSED,'completed_at'=>$now]);
        if(OperationWriter::at($now)->recordTerminal((int)$op->id,self::RENEWAL_CLOSED,$terminal)
            !==Transition::Applied){throw new \DomainException('Renewal already has terminal proof.');}
        if(!$complimentary){$l['invoices']->firstWhere('id',$op->invoice_id)->update(['status'=>'cancelled']);}
    }
    public static function sweep(Account $a,\DateTimeImmutable $now): void
    {
        $alerts=Schema::hasTable('domains_obligation_alerts');
        if($alerts){ObligationAlerts::resolveRenewalFunds((int)$a->server_id,$now->getTimestamp());}
        $q=Operation::where('server_id',$a->server_id)->where('account_fingerprint',$a->account_fingerprint)
            ->where(fn($q)=>$q->where(fn($renew)=>$renew->where('action','renew')->whereIn('state',['held','queued','waiting']))
                ->orWhere(fn($purchase)=>$purchase->whereIn('action',['register','transfer'])->whereIn('state',['held','queued'])
                    ->whereNotNull('deadline_at')));
        $failure=null;
        foreach(FairDueScan::rows('funds_wait',(int)$a->server_id,$q,100) as $op){try {
            if($op->action==='renew'){
                if($alerts&&$op->safe_code==='registrar_balance_insufficient_or_unknown'){
                    DB::transaction(function()use($op,$now):void {
                        $d=$op->domain()->lockForUpdate()->firstOrFail();$current=Operation::whereKey($op->id)->lockForUpdate()->firstOrFail();
                        if(!in_array($current->state,['held','queued','waiting'],true)||$current->safe_code!=='registrar_balance_insufficient_or_unknown'){return;}
                        ObligationAlerts::record($d,'renewal_funds',$now->getTimestamp(),(int)$current->id);
                        if(self::renewalDeadline($current)===null&&DomainBilling::expired($d,$now)){ObligationAlerts::record($d,'funds_wait_review',$now->getTimestamp(),(int)$current->id);}
                    });
                }
            }
            self::close($op,$now,$alerts);
        }catch(\Throwable $error){$failure??=$error;}}
        if($failure!==null){throw $failure;}
    }
    /** One elapsed wait through the money runner. Contention twice leaves it due with no review; a real failure keeps
     * today's funds_wait_review. A review that cannot be written throws, so the next scan can revisit the operation. */
    private static function close(Operation $op,\DateTimeImmutable $now,bool $alerts): void
    {
        try{
            if(!self::due($op,$now)){return;}
            $seed=$op->domain()->firstOrFail();
            $transaction=$op->action==='renew'&&$op->funding_basis==='paid_invoice'?PaymentClearance::transaction((int)$seed->user_id):null;
            $decision=MoneyDecisions::run(new MoneyRequest($seed),function(array $l)use($op,$now):?bool {
                $current=$l['operations']->firstWhere('id',$op->id);
                if(!$current||!self::due($current,$now,true)){return null;}
                if($current->action==='renew'){
                    if(($refusal=OperationAttempts::registrarRefusal((int)$current->id,true))!==null){
                        if($current->funding_basis==='paid_invoice'){if($current->state!=='held'){self::holdRefused($current,$l,$refusal,$now);}return null;}
                        // A free one has nothing to return. Its latest attempt must itself prove that nothing was bought.
                        RefundProof::requireUnsent($current,$l['domain']);OperationWriter::at($now)->releaseCurrent((int)$current->id,StepKey::renew());
                    }
                    if ($current->funding_basis === 'paid_invoice' && isset($current->policy['renewal']['late'])
                        && Profiles::of($current->registrar_key)?->lateLastDay !== null
                        && $l['invoices']->firstWhere('id', $current->invoice_id)?->status === 'paid') {
                        if ($current->state !== 'held') { self::holdRefused($current, $l, RenewalCode::Grace->value, $now); }
                        return null;
                    }
                    self::closeRenewal($current,$l,$now);
                    return true;
                }
                if(self::staysOpen($current,$l['account'])){return null;}
                $prior = OperationTerminalProof::requireClosable($current, $l['domain'], $l['operations'], $now);
                if($current->funding_basis==='complimentary'){ComplimentaryInvoices::require($current,$l);}else{RefundPayment::requireCurrent($current,$l);}
                OperationTerminalProof::recordUnsent($current, $prior, $now);
                Operations::apply($current, OperationEvent::Close, ['safe_code'=>'registrar_balance_insufficient','completed_at'=>$now]);
                TransferInputs::clearTerminalCode($current);
                AcquisitionRetirement::retainClosure($current,$l['transactions']->where('invoice_id',$current->invoice_id),
                    $l['invoices']->firstWhere('id',$current->invoice_id)?->status,$now);
                $l['domain']->update(['status'=>$current->action==='transfer'?'transfer_rejected':'registration_rejected']);
                if($current->funding_basis==='complimentary'){NativeDomainGuard::terminal($l,$current);}
                return true;
            },$transaction);
            if($decision->outcome===MoneyOutcome::Deferred||($decision->error instanceof PaymentClearanceFailure&&$decision->error->openInvoices!==null)){return;}
            if($decision->error){throw $decision->error;}
            if($decision->value!==true){return;}
            // A complimentary receipt has no customer payment to return.
            if($op->funding_basis!=='complimentary'){app(Refunds::class)->creditRejected((int)$op->id);}
            if($alerts){ObligationAlerts::resolveOperation((int)$op->id,['funds_wait_review'],$now->getTimestamp());}
        }catch(\Throwable){
            if($alerts){DB::transaction(function()use($op,$now):void {
                $d=$op->domain()->lockForUpdate()->firstOrFail();ObligationAlerts::record($d,'funds_wait_review',$now->getTimestamp(),(int)$op->id);
            });}
        }
    }
}
