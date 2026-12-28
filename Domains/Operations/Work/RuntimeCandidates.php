<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations\Work;
use Illuminate\Database\Eloquent\Builder;
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Operations\FairDueScan;
use Paymenter\Extensions\Servers\Domains\Money\Returns\RefundCandidates;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionRetryProof, OperationEvent};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\Operations;
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferPolling;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalRetries;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{ChangeRequest, ManagementEvidence};
use Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarCheck;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\ContactProfileHold;
/** Advisory selection only. Never apply these filters to reconciliation, retirement or refunds. */
final class RuntimeCandidates
{
    // A page reads invoice histories together. Tick time cannot bound the ledger rows held in memory.
    /** $moneyFor: set to the page's shared money read (InvoiceMoney::reader) before its first row. */
    public static function refundPage(Account $a,bool $complimentary,int $limit=25,?\Closure &$moneyFor=null): \Generator
    {
        $q=Operation::where('server_id',$a->server_id);
        $q=$complimentary?RefundCandidates::complimentary($q)->select('id','invoice_id','return_to'):RefundCandidates::paid($q->withAcquisitionStep());
        $page=static function($rows)use(&$moneyFor):void{$moneyFor=InvoiceMoney::reader($rows->filter->returnDecided()->pluck('invoice_id'));};
        foreach(FairDueScan::rows($complimentary?'complimentary':'refund',(int)$a->server_id,$q,$limit,null,$page) as $op){
            if($complimentary||!RefundCandidates::waitsForStaff($op)){yield (int)$op->id;}
        }
    }
    public static function timeoutPage(Account $a,int $limit=200): \Generator
    {
        $q=self::transfer(Operation::where('server_id',$a->server_id)->where('account_fingerprint',$a->account_fingerprint))->whereIn('state',['waiting','held']);
        foreach(FairDueScan::rows('timeout',(int)$a->server_id,$q,$limit) as $op){yield (int)$op->id;}
    }
    public static function invoiceAuthority(Builder $q): Builder
    {
        return $q->whereIn('funding_basis',['paid_invoice','complimentary'])->whereExists(fn($i)=>$i->selectRaw('1')->from('invoice_items as runtime_item')
            ->join('invoices as runtime_invoice','runtime_invoice.id','=','runtime_item.invoice_id')
            ->whereColumn('runtime_item.id','domains_operations.invoice_item_id')->whereColumn('runtime_invoice.id','domains_operations.invoice_id'));
    }
    public static function transfer(Builder $q): Builder
    {
        return self::invoiceAuthority($q)->where('action','transfer')->whereIn('state',OperationEvent::UNSENT);
    }
    public static function billing(Builder $q): Builder
    {
        return $q->where(fn($q)=>$q->where('provenance','adopted')
            ->orWhereExists(function($o):void {
                $o->selectRaw('1')->from('domains_operations as runtime_op')->join('invoice_items as runtime_item','runtime_item.id','=','runtime_op.invoice_item_id')
                    ->join('invoices as runtime_invoice','runtime_invoice.id','=','runtime_item.invoice_id')
                    ->whereColumn('runtime_op.domain_id','domains_domains.id')->whereColumn('runtime_op.invoice_id','runtime_invoice.id')
                    ->whereColumn('runtime_op.authority_generation','domains_domains.authority_generation')->whereIn('runtime_op.funding_basis',['paid_invoice','complimentary']);
            }));
    }
    /** Select from current inputs and continuation; saved purchase read time paces wakes, not delivery. */
    public static function handler(Operation $op,\DateTimeImmutable $now,bool $processing,bool $dispatch=false): ?string
    {
        if(!self::inputsReady($op)){return null;}
        // A claimed worker is not new work: its lease, reads and recovery choose the handler, as for a sent request.
        $worker=Operations::worker($op)!==null;
        $queued=Operations::unclaimed($op);
        if(ChangeRequest::is($op)){
            // An ended claim that sent nothing goes back to the worker, which releases it. A sent one is only read.
            if($queued||ManagementEvidence::recoverable($op)||Operations::claimEnded($op,$now)&&!$op->managementAttempt()?->sealed()){return 'management';}
            $handler='management_read';
        }elseif($op->action==='renew'){
            if($queued){return RenewalRetries::readDue($op,$now)?'renewal':null;}
            if($dispatch&&RenewalRetries::candidate($op)){return 'renewal';}
            $handler='renewal_completion';
        }elseif(in_array($op->action,['register','transfer'],true)){
            if($op->state==='succeeded'&&$op->safe_code==='registration_correction_required'){return 'correction';}
            if($queued||Operations::expiredClaim($op,$now)
                ||$processing&&(AcquisitionRetryProof::localRecovery($op,$now)||ContactProfileHold::forReadmission($op,$now))
                ||$dispatch&&BalanceRetries::pending($op)){return 'acquisition';}
            if(TransferPolling::applies($op)){return TransferPolling::due($op,$now->getTimestamp())?'reconciliation':null;}
            $handler='reconciliation';
        }else{return null;}
        if(!$worker&&!in_array($op->state,OperationEvent::UNCONFIRMED,true)){return null;}
        if($handler==='management_read'){
            // An email nothing can confirm is due as soon as it may close.
            if(ManagementEvidence::emailOver($op,$now)){return $handler;}
            $attempt=$op->managementAttempt();$next=$attempt?->nextRead();
            return $next!==null&&($next<=$now->getTimestamp()||!$dispatch&&!$attempt->readsExhausted())?$handler:null;
        }
        return (!$dispatch||RegistrarCheck::due($op,$now))?$handler:null;
    }
    public static function inputsReady(Operation $op): bool
    {
        return !(Operations::waitsForPayment($op)&&InvoiceMoney::status($op->invoice_id)!=='paid')
            && !($op->action==='transfer'&&in_array($op->state,OperationEvent::CLAIMABLE,true)&&!TransferInputs::validCode($op->payload['epp']??null));
    }
    public static function transferReason(Operation $op): ?RuntimeReason
    {
        if($op->funding_basis==='offline_demo'){return RuntimeReason::OfflineProvenance;}
        if(!self::invoiceAuthority(Operation::whereKey($op->id))->exists()){return RuntimeReason::NoInvoiceAuthority;}
        return in_array($op->state,OperationEvent::UNSENT,true)?null:RuntimeReason::LifecycleNotReady;
    }
    public static function billingReason(Domain $d): ?RuntimeReason
    {
        if(!self::billing(Domain::whereKey($d->id))->exists()){
            return $d->operations()->where('funding_basis','offline_demo')->exists()?RuntimeReason::OfflineProvenance:RuntimeReason::NoInvoiceAuthority;
        }
        if(!$d->provider_expires_at||!isset($d->renewal_policy['billing_anchor'])){return RuntimeReason::MissingAnchor;}
        return null;
    }
}
