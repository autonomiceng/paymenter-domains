<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations\Work;
use Paymenter\Extensions\Servers\Domains\Operations\FairDueScan;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Holding\Retention\EventRetention;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionLane, AcquisitionRetryProof, OperationClaims, OperationEvent};
use Paymenter\Extensions\Servers\Domains\Installation\FreshInstallation;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts;
use Paymenter\Extensions\Servers\Domains\Money\Allocations\FundsWaits;
use Paymenter\Extensions\Servers\Domains\Registrars\{Accounts\AccountBindings, Accounts\RegistrarBalances, Dispatch\Accounts, Dispatch\Profiles};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{AcquisitionLateMoney, AcquisitionRetirement};
use Paymenter\Extensions\Servers\Domains\Registration\Execution\ContactProfileHold;
use Paymenter\Extensions\Servers\Domains\Money\Returns\{DisputeRecoveries, RefundCandidates, Refunds};
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferPolling;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalReplacements;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\Reminders;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\{AutoPayAuthorization, DomainBilling, RenewalCycles, RenewalRedemption};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomSales;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeIdentityDiscrepancies;
use Paymenter\Extensions\Servers\Domains\Storefront\Search\Rdap;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;
/** Sole scheduler authority. Bounded durable account turns; each financial authority rechecks its own locks. */
final readonly class RuntimeWork
{
    public function __construct(private Clock $clock,private RuntimePorts $ports) {}
    public function service(int $service): void
    {foreach(Operation::where('service_id',$service)->whereIn('state',OperationEvent::CLAIMABLE)->get() as $op){
        // Sync CreateJob can arrive before the native Active save and before Invoice Paid.
        if($op->action==='transfer'){$this->transferPayment($op);}
        app(RuntimeDispatch::class)->enqueue((int)$op->id);
    }}
    public function invoice(int $invoice): void
    {
        foreach(Operation::where('invoice_id',$invoice)->orderBy('id')->get() as $op){$this->attempt('late_money',fn()=>app(AcquisitionRetirement::class)->inspect((int)$op->domain_id),(int)$op->id);if($op->action==='transfer'){$this->transferPayment($op);}$this->attempt('invoice_dispatch',fn()=>app(RuntimeDispatch::class)->enqueue((int)$op->id),(int)$op->id);$this->notice((int)$op->domain_id);}
    }
    public function operation(int $id): void
    {
        $op=Operation::findOrFail($id);
        try {
            $route=app(RuntimeDispatch::class)->route($op,true,$this->ports);
            if($route===null){return;}
            [$op,,$handler]=$route;
            if($handler==='correction'){$this->ports->corrections($op->domain);return;}
            $this->ports->operation($op, $handler);
        } finally { $this->notice((int) $op->domain_id); }
    }
    /** The deployment's registration switch, independent of the account's Orders pause. */
    public static function paidRegistrationEnabled(Account $account): bool
    {
        try { return EnomSales::enabled(AccountBindings::binding($account)); }
        catch (\Exception) { return false; }
    }
    private function notice(int $id): void {$this->attempt('notices',fn()=>app(Reminders::class)->remind($id),$id);}
    private function attempt(string $producer,\Closure $run,?int $row=null): void
    {(new RuntimeDiagnostics($this->clock))->attempt($producer,$run,$row);}
    private function transferPayment(Operation $op): void
    {
        $this->attempt('transfer_payment',function()use($op):void {
            if($reason=RuntimeCandidates::transferReason($op)){throw new RuntimeIneligible($reason);}
            app(TransferInputs::class)->paymentAccepted((int)$op->id);
        },(int)$op->id);
    }
    private function refunds(Account $account,bool $complimentary,bool $operationsOnly): void
    {
        foreach(RuntimeCandidates::refundPage($account,$complimentary,moneyFor:$moneyFor) as $id){$this->attempt('refund',function()use($id,$account,$operationsOnly,$moneyFor):void {
            $op=Operation::withCloseAuthority()->find($id);
            if($op&&RefundCandidates::automatic($op,$moneyFor)&&app(Refunds::class)->creditRejected($op)!==null&&$operationsOnly){
                app(AcquisitionRetirement::class)->inspect((int)$op->domain_id);
                $this->notice((int)$op->domain_id);
            }
        },$id);}
    }
    private function bill(Domain $d): void
    {
        $this->attempt('renewal_replacement',fn()=>RenewalReplacements::recoverDomain($d,$this->clock),(int)$d->id);
        $this->attempt('renewal_expiry',fn()=>app(RenewalCycles::class)->expireUnpaid((int)$d->id),(int)$d->id);
        $this->attempt('renewal_early',fn()=>app(RenewalCycles::class)->closeEarlyUnpaid((int)$d->id),(int)$d->id);
        $this->attempt('renewal_off',fn()=>app(RenewalCycles::class)->closeOffUnpaid((int)$d->id),(int)$d->id);
        $this->attempt('billing',function()use($d):void {
            if($reason=RuntimeCandidates::billingReason($d)){throw new RuntimeIneligible($reason);}
            app(DomainBilling::class)->invoice((int)$d->id);
        },(int)$d->id);
    }
    public function tick(): void { $this->turn(false); }
    /** Dispatch existing operations only. The full scheduler must be off when using this entry point. */
    public function tickOperations(): void { $this->turn(true); }
    private function accounts(string $kind,\Closure $run,int $pace=60,int $reserve=0): void
    {
        foreach(FairDueScan::accounts($kind,8,$this->clock,$pace,$reserve) as $a){
            $this->attempt($kind,fn()=>$run($a),(int)$a->server_id);
        }
    }
    private function operations(Account $a): void
    {
        $this->attempt('transfer_history',fn()=>Accounts::saveTransferHistory($a),(int)$a->server_id);
        $q=Operation::where('server_id',$a->server_id)->where('account_fingerprint',$a->account_fingerprint)
                ->where(fn($q)=>$q->whereIn('state',[...OperationEvent::CLAIMABLE, ...OperationEvent::UNCONFIRMED])
            ->orWhere(fn($held)=>$held->where('state','held')->whereIn('retry_lane',[AcquisitionLane::BalanceWait->value, AcquisitionLane::PriceWait->value, AcquisitionLane::ContactWait->value]))
            ->orWhere(fn($held)=>$held->whereIn('action',['register','transfer'])->where('state','held')->whereIn('safe_code',AcquisitionRetryProof::INTERRUPTED_HOLDS))
            ->orWhere(fn($q)=>$q->where('action','register')->where('state','held')->where('safe_code','contact_details_required'))
            ->orWhere(fn($q)=>$q->whereIn('registrar_key',array_keys(array_filter(Profiles::all(),static fn($p)=>$p->profileFirst)))->whereIn('action',['register','transfer'])->where('state','held')
                        ->whereIn('safe_code',ContactProfileHold::RECOVERY_HOLDS))
            ->orWhere(fn($q)=>$q->where('state','succeeded')->where('safe_code','registration_correction_required'))
            ->orWhere(fn($q)=>$q->where('state','held')->where('safe_code','management_unconfirmed'))
            ->orWhere(fn($q)=>$q->where('action','renew')->where('state','held')->where('safe_code','renewal_definitely_unsent')));
        // A change that was never sent goes first in every pass, newest request first and its steps in order, so it does not wait behind rows nobody can move.
        // Old blocked rows are the ring's: it still gives each row its turn.
        // Both pages can dispatch a job per row. Bound each account's contribution to the worker queue even on a fast tick.
        $fresh=FairDueScan::room()?(clone $q)->where('state','queued')->where('funding_basis','non_billable_management')
            ->where(fn($q)=>$q->whereNull('safe_code')->orWhere('safe_code','management_deferred'))->orderByDesc('created_at')->orderBy('id')->limit(25)->get():[];
        foreach($fresh as $op){if(!FairDueScan::room()){break;}$this->attempt('operation',fn()=>app(RuntimeDispatch::class)->enqueue((int)$op->id),(int)$op->id);}
        // Unreadable priority evidence cannot pin a page; the dispatch gate still checks the row.
        $priority=static function(Operation $op):array{try{return TransferPolling::priority($op);}catch(\Throwable){return [1,0,$op->id];}};
        foreach(FairDueScan::rows('operation',(int)$a->server_id,$q,25,$priority) as $op){
            if($op->action==='transfer'){$this->transferPayment($op);}
            if($op->action==='renew'){$this->attempt('renewal_auto_pay',fn()=>(new AutoPayAuthorization($this->clock))->start($op),(int)$op->id);}
            $this->attempt('operation',fn()=>app(RuntimeDispatch::class)->enqueue((int)$op->id),(int)$op->id);
        }
        if(FairDueScan::room()){FairDueScan::save('operation',0,['finished_at'=>$this->clock->now()->getTimestamp()]);}
    }
    private function domains(Account $a,array &$held): void
    {
        // The page loads every invoice's payment history before the first row can check the clock.
        $page=static function($rows)use(&$observed):void{$observed=AcquisitionLateMoney::observe($rows->pluck('id')->all());};
        foreach(FairDueScan::rows('domain',(int)$a->server_id,Domain::where('server_id',$a->server_id),25,null,$page) as $d){
            $this->attempt('acquisition_retirement',fn()=>app(AcquisitionRetirement::class)->inspect((int)$d->id,$observed),(int)$d->id);
            $this->attempt('native_identity',fn()=>NativeIdentityDiscrepancies::inspect($d,$this->clock->now()->getTimestamp()),(int)$d->id);
            // A released name has no holding left to bill or correct; the checks above still watch its order for late money.
            if($d->reservation_name===null){continue;}
            $this->bill($d);$this->attempt('corrections',fn()=>$this->ports->corrections($d),(int)$d->id);$held[]=$d;
        }
    }
    /** After the bills and corrections of every account. The registry reads share 20 seconds and one reader, and end at the first
     * failed request, so a slow registry holds up nobody. A domain not asked is asked when the sweep next comes to it.
     * @param list<Domain> $held */
    private function registryStatus(array $held): void
    {
        $rdap=app(Rdap::class);$until=$this->clock->now()->modify('+20 seconds');
        foreach($held as $d){
            if($rdap->failed!==null||$this->clock->now()>=$until){return;}
            $this->attempt('registry_status',fn()=>RenewalRedemption::registry($d,$rdap,$this->clock->now()),(int)$d->id);
        }
    }
    private function lateReceipts(Account $a,bool $renewals): void
    {
        foreach($renewals?app(Refunds::class)->creditRenewalSweep($a):app(Refunds::class)->creditRetired($a,false) as $id){
            $this->notice($id);
        }
    }
    private function turn(bool $operationsOnly): void
    {
        OperationClaims::outside();
        $local=[
            'operation'=>fn($a)=>$this->operations($a),
            'retirement_review'=>fn($a)=>app(AcquisitionRetirement::class)->reviewUnpaid($a),
            'retirement'=>fn($a)=>app(AcquisitionRetirement::class)->expireUnpaid($a,false),
            'funds_wait'=>fn($a)=>FundsWaits::sweep($a,$this->clock->now()),
            'refused'=>fn($a)=>app(Refunds::class)->closeRefused($a,false),
            'closed_credit'=>fn($a)=>$this->lateReceipts($a,false),
            'renewal_credit'=>fn($a)=>$this->lateReceipts($a,true),
            'refund'=>fn($a)=>$this->refunds($a,false,$operationsOnly),
            'complimentary'=>fn($a)=>$this->refunds($a,true,$operationsOnly),
        ];
        $optional=[
            'timeout'=>fn()=>$this->accounts('timeout',function($a){foreach(RuntimeCandidates::timeoutPage($a) as $id){$this->attempt('timeout',fn()=>app(TransferInputs::class)->expireMissingCode($id),$id);}},0),
            'reminders'=>fn()=>app(Reminders::class)->sweep(),
            'domain'=>function():void{$held=[];$this->accounts('domain',function($a)use(&$held):void{$this->domains($a,$held);});$this->registryStatus($held);},
            'dispute_retry'=>fn()=>app(DisputeRecoveries::class)->retry(),
            'dispute_recovery'=>fn()=>app(DisputeRecoveries::class)->discover(),
            'event_retention'=>fn()=>EventRetention::tick($this->clock->now()->getTimestamp()),
            'price_sync'=>fn()=>$this->accounts('price_sync',fn($a)=>(\Paymenter\Extensions\Servers\Domains\Catalogue\OfferScheduler::routed()??throw new \DomainException(FreshInstallation::MESSAGE))->sync(AccountBindings::binding($a),\Paymenter\Extensions\Servers\Domains\Data\RequestOrigin::Background)),
            'registrar_balance'=>fn()=>$this->accounts('registrar_balance',fn($a)=>app(RegistrarBalances::class)->daily($a),60,25),
        ];
        $ring=[];
        foreach($local as $kind=>$run){$ring[]=[0,fn()=>$this->accounts($kind,$run,in_array($kind,['refund','complimentary'],true)?0:60),'resume_only'=>$kind==='complimentary'];}
        foreach($optional as $kind=>$run){$ring[]=[$kind==='registrar_balance'?25:0,$operationsOnly?null:fn()=>$this->attempt($kind,$run)];}
        // Dispatch paid requests and run local work before starting any routine reads.
        FairDueScan::ring($this->clock,$ring,$operationsOnly?null:function():void {
            $all=ReadSweep::rotate($this->clock,fn($kind)=>$this->attempt($kind,fn()=>$this->ports->initialManagedRecordObservations($kind)));
            if($all){FairDueScan::save('runtime',0,['finished_at'=>$this->clock->now()->getTimestamp()]);}
        });
    }
}
