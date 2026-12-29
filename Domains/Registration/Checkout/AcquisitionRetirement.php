<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registration\Checkout;
use Paymenter\Extensions\Servers\Domains\Operations\FairDueScan;
use Paymenter\Extensions\Servers\Domains\Money\Native\{HoldingNativeLocks, InvoiceScope};
use Paymenter\Extensions\Servers\Domains\Money\Native\InvoiceProjection;
use Paymenter\Extensions\Servers\Domains\Money\Native\InvoiceFunding;
use App\Models\{Invoice, InvoiceTransaction, Service, ServiceCancellation, User};
use App\Enums\InvoiceTransactionStatus as PaymentStatus;
use Illuminate\Support\Facades\{DB,Log};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\SendState;
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{
    OperationClaims, OperationEvent, Operations, OperationWriter, Transition,
};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\HookRegistration;
use Paymenter\Extensions\Servers\Domains\Money\{InvoiceMoney, MoneyDecisions};
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\ReconciliationEvidence;
use Paymenter\Extensions\Servers\Domains\Operations\Work\{RuntimeDiagnostics, RuntimeReason};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\Support\FreshTransaction;
use Paymenter\Extensions\Servers\Domains\Money\Returns\RefundProof;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalCycles;
use Paymenter\Extensions\Servers\Domains\Renewal\{PaymentClearance, PaymentClearanceFailure};
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAuthority;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffHoldingReview;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{StaffReason, StaffReviewRefused};
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\{DomainReservations, HoldingLocks, NativeServiceRefusal};
/** Owned acquisition closure. Every decision takes the native W/A0 prefix before domain/operations. */
final readonly class AcquisitionRetirement
{
    public const PERMISSION='admin.domains.acquisitions.retire';
    public const REASON_REQUIRED='A review reason is required.';
    public const ORDER_CHANGED='Order changed. Reload this page and review it again.';
    public const INVOICE_OPEN='The service is cancelled but its invoice is still open. Review the order and invoice; the name stays reserved.';
    public const SHARED_INVOICE='This unpaid invoice also contains other items. Cancel it through the native billing workflow before retiring this order.';
    public function __construct(private Clock $clock){}
    /** Other charges left on the issued invoice, excluding domain lines already credited. */
    public static function shared(Invoice $invoice): bool
    {
        return $invoice->items->count()>1 && $invoice->items->whereNotIn('id',Operation::where('invoice_id',$invoice->id)->whereNotNull('waiver_note_id')->pluck('invoice_item_id'))->count()>1;
    }
    /** Manual refusals leave the order intact. Automatic scans must defer without opening a staff review. */
    public static function manual(int $user, \Closure $work, bool $staff = true): mixed
    {
        try {
            return $staff ? MoneyDecisions::staffStep($work, PaymentClearance::transaction($user)) : PaymentClearance::run($user, $work);
        } catch (PaymentClearanceFailure $e) {
            if ($staff && $e->unreadable) { throw new StaffReviewRefused(PaymentClearanceFailure::REPAIR, 0, $e); }
            throw new \DomainException($e->openInvoices === null ? UnpaidAcquisitionProof::UNPROVEN : UnpaidAcquisitionProof::PAYMENT_SEEN, 0, $e);
        }
    }
    public function retire(int $id,?User $actor=null,?string $ticket=null,?string $reason=null,?User $owner=null): void
    {
        OperationClaims::outside();
        $seed=Domain::findOrFail($id);
        $work=function()use($seed,$actor,$ticket,$reason,$owner):void {
            $l=HoldingLocks::take($seed,$actor?(int)$actor->id:null,foreignInvoices:true);
            $d=$l['domain'];
            $s=$l['service'];
            if($actor){$this->review($l,$actor,$ticket,$reason);}
            $op=UnpaidAcquisitionProof::require($l);$invoice=$l['invoices']->firstWhere('id',$op->invoice_id);
            if($owner){
                if(!$owner->is($l['user'])||!Operations::waitsForPayment($op)||$invoice->status!=='pending'||$s->status!=='pending'){throw new \DomainException(self::ORDER_CHANGED);}
                $invoice->setRelation('items',$l['items']->where('invoice_id',$invoice->id));
                $this->closeLocked($l,$op,(int)$owner->id,'Customer cancelled the order',PayCheck::notice('cancelled'),self::shared($invoice));
                return;
            }
            if(!$actor&&$invoice->status!=='cancelled'){
                if($s->status==='cancelled'){throw new \DomainException(self::INVOICE_OPEN);}return;
            }
            if($invoice->status==='pending'&&$l['items']->where('invoice_id',$invoice->id)->count()!==1){
                throw new \DomainException(self::SHARED_INVOICE);
            }
            $this->closeLocked($l,$op,$actor?(int)$l['staff']->id:null,$reason??'Native unpaid cancellation',PayCheck::notice('cancelled'));
        };
        if ($actor || $owner) { self::manual((int)$seed->user_id, $work, $actor !== null); }
        else { PaymentClearance::run((int)$seed->user_id, $work); }
    }
    /** Closes every unsent order on one unpaid invoice. Issued lines cannot change, so any other items move to a new invoice.
     * A refused order keeps its name and goes to staff: the proof found something only a person can judge. */
    public function closeUnpaid(int $invoiceId,array $notice,?\Closure $catalogueGuard=null): array
    {
        OperationClaims::outside();
        $reissued=null;
        $names=[];
        $failure=null;
        foreach(Operation::where('invoice_id',$invoiceId)->whereIn('action',['register','transfer'])->orderBy('id')->pluck('domain_id') as $id){
            try{
                $seed=Domain::findOrFail($id);
                try{$moved=PaymentClearance::run((int)$seed->user_id,function()use($seed,$notice,$catalogueGuard):?int {
                    $l=HoldingLocks::take($seed,null,foreignInvoices:true,released:$seed->reservation_name===null,beforeCatalogue:$catalogueGuard);
                    if(($closed=self::releasedClosure($l['domain'],$l['operations']))!==null){
                        $this->resolveReview($l['domain']);
                        return $closed->policy['unpaid_retirement']['reissued_invoice']??null;
                    }
                    if($l['domain']->reservation_name===null){throw new \DomainException('Released order proof needs review.');}
                    $op=UnpaidAcquisitionProof::require($l);
                    return $this->closeLocked($l,$op,null,$notice['text'].' '.$notice['link'],$notice);
                });
                }catch(\DomainException){
                    $closed=$this->askStaff($seed);
                    if(!$closed){continue;}
                    $moved=$closed->policy['unpaid_retirement']['reissued_invoice']??null;
                }
                $reissued=$moved??$reissued;$names[]=$seed->domain;
            }catch(PaymentClearanceFailure $e){
                // The payment belongs to the whole invoice. Do not try again for a sibling order.
                if($e->openInvoices===null){throw $e;}
                break;
            }catch(\Throwable $e){$failure??=$e;} // One unreadable order keeps its name for the next scan; the others still close.
        }
        if($failure!==null){throw $failure;}
        return ['invoice'=>$reissued,'also'=>$names];
    }
    /** Frees names held by orders nobody paid for. The proof is the last guard: it refuses money, registrar evidence and other requests. */
    public function expireUnpaid(Account $a,bool $review=true): void
    {
        $diagnostics=new RuntimeDiagnostics($this->clock);
        if($review){$this->reviewUnpaid($a);}
        $cut=\DateTimeImmutable::createFromInterface($this->clock->now())->modify('-'.UnpaidHoldSetting::minutes().' minutes')
            ->setTimezone(new \DateTimeZone(date_default_timezone_get()));
        $q=Operation::where('server_id',$a->server_id)->whereIn('action',['register','transfer'])->whereIn('state',OperationEvent::CLAIMABLE)
            ->where('created_at','<',$cut)
            ->whereIn('invoice_id',Invoice::select('id')->where('status','pending')->whereDoesntHave('transactions',fn($t)=>$t->whereIn('status',InvoiceMoney::MOVING)))
            ->whereNotIn('domain_id',DB::table('domains_obligation_alerts')->select('domain_id')->where('code','acquisition_retirement_review')->whereNull('resolved_at'))
            ->select('id','invoice_id');
        $seen=[];
        foreach(FairDueScan::rows('retirement',(int)$a->server_id,$q,200) as $row){
            $id=(int)$row->invoice_id;if(isset($seen[$id])){continue;}$seen[$id]=true;
            $diagnostics->attempt('acquisition_retirement',fn()=>$this->closeUnpaid($id,PayCheck::notice('expired')),$id);
        }
    }
    public function reviewUnpaid(Account $a): void
    {
        $q=Domain::where('server_id',$a->server_id)->whereIn('id',DB::table('domains_obligation_alerts')->select('domain_id')->where('code','acquisition_retirement_review')->whereNull('resolved_at'));
        $diagnostics=new RuntimeDiagnostics($this->clock);
        // Retained reviews load full domain snapshots every pass. Bound the page before inspecting any one of them.
        foreach(FairDueScan::rows('retirement_review',(int)$a->server_id,$q,25) as $d){$diagnostics->attempt('acquisition_retirement',fn()=>$this->askStaff($d,false),(int)$d->id);}
    }
    /** The rest of a closed invoice stays payable. Lines bound to an order stay as history; the customer's old invoice keeps them. */
    private static function reissue(Invoice $old,array $l): ?int
    {
        InvoiceScope::cover($l,(int)$old->id);
        $peers=Operation::where('invoice_id',$old->id)->orderBy('id')->get();
        foreach($peers as $peer){
            $audit=$peer->policy['unpaid_retirement']??[];
            if(array_key_exists('reissued_invoice',$audit)){return $audit['reissued_invoice'];}
        }
        $old->setRelation('items',$l['items']->where('invoice_id',$old->id));
        $notes=$old->adjustmentNotes;
        if($old->status==='cancelled'){
            $before=$old->properties()->where('key','domains_pre_cancel_note_id')->value('value');
            if($before===null){
                $old->properties()->updateOrCreate(['key'=>'domains_pre_cancel_note_id'],['value'=>(string)($notes->max('id')??0)]);
            }else{$notes=$notes->where('id','<=',(int)$before);}
            $total=PricingRule::minor($old->total);
            if($total!==0){
                $repair=$old->adjustmentNotes()->create(['type'=>$total>0?'credit':'debit','amount'=>PricingRule::decimal(-$total),'description'=>'Invoice cancellation']);
                if(!$repair->exists){throw new \DomainException('Invoice cancellation note could not be saved. Review the invoice before retrying.');}
                $old->setRelation('adjustmentNotes',$old->adjustmentNotes->concat([$repair]));
            }
        }
        // A committed immediate cancellation can precede the native worker's service status update.
        $immediate=$l['cancel']->filter(fn($row)=>$row instanceof ServiceCancellation&&$row->type==='immediate')->pluck('service_id');
        $rest=$old->items->whereNotIn('id',$peers->pluck('invoice_item_id'))->reject(fn($line)=>
            $line->reference_type===$l['service']->getMorphClass()&&($immediate->contains($line->reference_id)
                ||$l['services']->firstWhere('id',$line->reference_id)?->status==='cancelled'));
        if($rest->isEmpty()){return null;}
        $new=new Invoice([...$old->only(['user_id','currency_code','due_at']),'status'=>'pending']);
        $new->send_create_email=false;
        if(!$new->save()){throw new \DomainException('Replacement invoice could not be saved. Review the invoice before retrying.');}
        foreach($rest as $line){
            if(!$new->items()->create($line->only(['reference_id','reference_type','price','quantity','description']))->exists){
                throw new \DomainException('Replacement charge could not be saved. Review the invoice before retrying.');
            }
        }
        $before=clone $old;$before->setRelation('adjustmentNotes',$notes);
        $cashNotes=InvoiceProjection::lockedCashNotes($old,$l['transactions']->where('invoice_id',$old->id));
        $shares=InvoiceProjection::lineAmounts($before,$peers,$cashNotes)['lineShares'];
        $share=array_sum(array_intersect_key($shares,array_flip($rest->pluck('id')->all())))-$rest->sum(fn($line)=>PricingRule::minor($line->price)*(int)$line->quantity);
        if($share!==0&&!$new->adjustmentNotes()->create(['type'=>$share<0?'credit':'debit','amount'=>PricingRule::decimal($share),'description'=>'Share of previous invoice adjustments'])->exists){
            throw new \DomainException('Replacement adjustment note could not be saved. Review the invoice before retrying.');
        }
        return $new->id;
    }
    public static function notice(?array $audit): ?array
    { return $audit['notice'] ?? null; }
    public static function withNotice(array $audit, array $notice): array
    { $audit['notice'] = $notice; return $audit; }

    /** Caller owns full retirement locks and has checked any staff review. */
    public function closeLocked(array $l,Operation $op,?int $actor,string $reason,array $notice,bool $shared=false): ?int
    {
        if(DB::transactionLevel()!==1||!DB::connection()->getPdo()->inTransaction()||($l['advisory']??true)){throw new \LogicException('Order closure requires retirement locks.');}
        if(UnpaidAcquisitionProof::require($l)!==$op){throw new \DomainException('Order changed. Review the request before cancelling.');}
        $d=$l['domain'];$s=$l['service'];$invoice=$l['invoices']->firstWhere('id',$op->invoice_id);
        PaymentClearance::requireClear($l,[$op->invoice_id]);
        $audit=self::withNotice(['actor_id'=>$actor,'reason'=>$reason,'at'=>$this->clock->now()->format(DATE_ATOM),
            'before'=>['service'=>$s->status,'invoice'=>$invoice->status,'domain'=>$d->status,'operation'=>$op->state],
            'after'=>['service'=>'cancelled','invoice'=>$shared?'pending':'cancelled','domain'=>'cancelled','operation'=>'rejected']], $notice);
        if(!$shared){$audit['reissued_invoice']=self::reissue($invoice,$l);}
        $audit['prior_payments']=$l['transactions']->where('invoice_id',$invoice->id)->filter(UnpaidAcquisitionProof::deposit(...))->pluck('id')->all();
        // Freeze the closure before projecting the cancelled service; it must never regain send authority.
        if(!$shared&&$invoice->status!=='cancelled'&&!$invoice->update(['status'=>'cancelled'])){throw new \DomainException('Invoice could not be cancelled. Review the invoice before retrying.');}
        $op->policy=[...($op->policy??[]),'unpaid_retirement'=>$audit];
        if ((new OperationWriter($this->clock))->recordTerminal((int) $op->id, 'unpaid_closed',
            UnpaidAcquisitionProof::terminalEvidence($op)) !== Transition::Applied) {
            throw new \DomainException('Terminal proof already recorded.');
        }
        $op->reloadAcquisitionAttempt();
        if(!Operations::apply($op, OperationEvent::Close, ['safe_code'=>UnpaidAcquisitionProof::CODE,'completed_at'=>$this->clock->now()])){
            throw new \DomainException('Order closure could not be saved. Review the request before retrying.');
        }
        if($shared){InvoiceMoney::waive($op,$l);}
        if(!$d->update(['status'=>'cancelled'])||($s->status!=='cancelled'&&!$s->update(['status'=>'cancelled']))){
            throw new \DomainException('Order status could not be saved. Review the request before retrying.');
        }
        TransferInputs::clearTerminalCode($op);
        DomainReservations::releaseUnfunded($l);
        $this->resolveReview($d);
        return $audit['reissued_invoice']??null;
    }
    private static function releasedClosure(Domain $d,\Illuminate\Support\Collection $ops): ?Operation
    {
        $op=$ops->first();
        return $d->reservation_name===null&&$ops->count()===1&&$op&&UnpaidAcquisitionProof::terminal($op,$d)?$op:null;
    }
    private function resolveReview(Domain $d): void
    {
        ObligationAlerts::resolveDomain((int)$d->id,['acquisition_retirement_review'],$this->clock->now()->getTimestamp());
    }
    private function askStaff(Domain $d,bool $raise=true): ?Operation
    {
        try{
            return FreshTransaction::run(function()use($d,$raise):?Operation {
                $l=HoldingLocks::take($d,foreignInvoices:true,completeInvoices:true,released:$d->reservation_name===null);
                $locked=$l['domain'];
                $closed=self::releasedClosure($locked,$l['operations']);
                if($closed||$this->retirementObsolete($l)){$this->resolveReview($locked);}
                elseif($raise){ObligationAlerts::record($locked,'acquisition_retirement_review',$this->clock->now()->getTimestamp());}
                return $closed;
            });
        }catch(\Illuminate\Contracts\Encryption\DecryptException|\DomainException|\InvalidArgumentException|\TypeError|\ValueError){ /* Unproved identity, funding or send evidence keeps the review. */ }
        if(!$raise&&$d->reservation_name!==null){return null;}
        return DB::transaction(function()use($d,$raise):?Operation {
            $locked=Domain::whereKey($d->id)->lockForUpdate()->firstOrFail();
            // A concurrent closure may have released the name between discovery and the holding lock.
            try{
                if($locked->reservation_name===null&&($closed=self::releasedClosure($locked,HoldingNativeLocks::rows($locked->operations()->getQuery())))){
                    $this->resolveReview($locked);
                    return $closed;
                }
            }catch(\Illuminate\Contracts\Encryption\DecryptException|\DomainException|\InvalidArgumentException|\TypeError|\ValueError){}
            if($raise){ObligationAlerts::record($locked,'acquisition_retirement_review',$this->clock->now()->getTimestamp());}
            return null;
        });
    }
    /** Alert cleanup only. This never authorizes retirement, a send or a money return. Caller owns HoldingLocks. */
    private function retirementObsolete(array $l): bool
    {
        InvoiceScope::requireFull($l);$d=$l['domain'];$acquisitions=$l['operations']->whereIn('action',['register','transfer']);$op=$acquisitions->first();
        if($acquisitions->count()!==1||!$op||$op->funding_basis!=='paid_invoice'
            ||$op->moneyRecorded()
            ||isset($op->policy['native_acquisition_closure'])||isset($op->policy['unpaid_retirement'])){return false;}
        $billed=$l['items']->where('reference_type',$l['service']->getMorphClass())->where('reference_id',$l['service']->id)->pluck('invoice_id');
        if($l['items']->where('invoice_id',$op->invoice_id)->count()!==1
            ||$l['transactions']->whereIn('invoice_id',$billed)->contains(fn($t)=>$t->status===PaymentStatus::Processing)
            ||$l['invoices']->whereIn('id',$billed)->where('id','!=',$op->invoice_id)->contains('status','paid')
            ||$l['transactions']->whereIn('invoice_id',$billed)->where('invoice_id','!=',$op->invoice_id)->whereInStrict('status',InvoiceMoney::MOVING)->isNotEmpty()){return false;}
        $paid=InvoiceFunding::requireInitialFacts($op,$l);$binding=AccountBindings::binding($l['account']);
        $attempt = $op->acquisitionAttempt();
        foreach ([$attempt?->claimFunding(), $attempt?->sealFunding()] as $saved) {
            if ($saved !== null && !InvoiceFunding::sameFunding($saved,$paid)) { return false; }
        }
        if($op->state==='succeeded'){
            return in_array($d->status,Domain::REGISTERED,true)&&RenewalAuthority::completed($op,$d,$binding);
        }
        if($l['operations']->count()!==1||$d->status!==($op->action==='transfer'?'transfer_pending':'registration_pending')
            ||!in_array($op->state,OperationEvent::OPEN,true)
            ||$d->provider_domain_id!==null||$d->provider_expires_at!==null
            ||$op->provider_order_id!==null||$op->confirmed_expires_at!==null){return false;}
        if(!$attempt?->sealed()){RefundProof::requireUnsent($op,$d);return true;}
        // Only a normal funded send makes unpaid closure obsolete.
        $reply=$attempt->reply()['evidence']??[];$execution=$reply['execution']??null;
        if(!InvoiceFunding::sameFunding($attempt->claimFunding(),$paid)||!InvoiceFunding::sameFunding($attempt->sealFunding(),$paid)
            ||$attempt->facts->sendState===SendState::DefinitelyUnsent||!preg_match('/^[a-f0-9]{32}$/D',$attempt->claimKey()??'')
            ||array_diff(array_keys($reply),['reason','execution','evidence','charge','order_candidates'])
            ||array_diff(array_keys($attempt->decision()['evidence']??[]),['registration','corrections'])
            ||$attempt->reconciliation()!==null||isset($reply['charge'])||($reply['order_candidates']??[])!==[]
            ||array_key_exists('dispatch_attempted_at',$op->policy??[])||array_diff(array_keys($op->cost??[]),['estimated','currency','unit'])){return false;}
        if(array_key_exists('execution',$reply)&&(!in_array($execution['send_state']??null,['sent','possibly_sent'],true)
            ||!in_array($execution['disposition']??null,['accepted','accepted_with_discrepancy','pending','unknown'],true)
            ||$execution['disposition']==='pending'&&($execution['send_state']!=='sent'||($execution['reason']??null)!=='processing'))){return false;}
        ReconciliationEvidence::attempt($op,$d,$binding,$l['server']);
        return true;
    }
    private function review(array $l,User $actor,?string $ticket,?string $reason): void
    {
        $staff=$l['staff'];$d=$l['domain'];
        if(!$staff||!$staff->hasPermission('admin.domains.view')||!$staff->hasPermission('admin.domains.manage')
            ||!$staff->hasPermission(self::PERMISSION)){throw new \DomainException(StaffHoldingReview::STAFF_REQUIRED);}
        if($reason===null){throw new StaffReviewRefused(self::REASON_REQUIRED);}
        StaffReason::require($reason);
        StaffHoldingReview::open($ticket,['actor'=>(int)$actor->id,'domain'=>(int)$d->id,'action'=>'retire_unpaid','stamp'=>StaffHoldingReview::stamp($l)],
            $this->clock->now()->getTimestamp())??throw new \DomainException(self::ORDER_CHANGED);
    }
    /** Sweeps recover financial changes and missed native status observations. */
    public function inspect(int $id,?array $observations=null): void
    {
        try{
            $d=Domain::find($id);if(!$d){return;}
            if(DB::table('domains_obligation_alerts')->where('domain_id',$id)->where('code','acquisition_retirement_review')->whereNull('resolved_at')->exists()){$this->askStaff($d,false);}
            try{(new AcquisitionLateMoney($this->clock))->lateMoney($d,$observations);}catch(\Throwable $e){
                try{Log::warning('Domains acquisition late-money inspection deferred.',['domain_id'=>$id,'exception_class'=>$e::class]);}
                catch(\Throwable){ /* Independent retirement still runs if diagnostics fail. */ }
            }
            if($d->operations()->where('safe_code',UnpaidAcquisitionProof::CODE)->exists()){return;}
            $service=Service::find($d->service_id);
            if($d->reservation_name===null||!in_array($d->status,Domain::PENDING,true)||!$service
                ||(!$d->operations()->whereIn('action',['register','transfer'])->whereIn('invoice_id',Invoice::select('id')->where('status','cancelled'))->exists()
                    &&$service->status!=='cancelled'&&!($service->status==='pending'&&$service->created_at<$this->clock->now()->modify('-'.max(0,(int)config('settings.cronjob_order_cancel',7)).' days')))){return;}
            try{$this->retire($id);}catch(\DomainException){$this->askStaff($d);}
        }catch(\Throwable $e){Log::warning('Domains acquisition retirement deferred.',['domain_id'=>$id,'exception_class'=>$e::class,'reason'=>RuntimeReason::failure($e)]);}
    }

    private static function closedOrder(Invoice $invoice): bool
    {return Operation::where('invoice_id',$invoice->id)->where('safe_code',UnpaidAcquisitionProof::CODE)->exists();}
    public static function boot(): void
    {
        if(!HookRegistration::claim(Service::getEventDispatcher(),self::class)){return;}
        // A receipt on a closed order still needs staff notification.
        InvoiceTransaction::created(static function(InvoiceTransaction $payment):void {
            $invoice=Invoice::find($payment->invoice_id);
            if($invoice?->status==='cancelled'&&self::closedOrder($invoice)){NativeServiceRefusal::notifyClosedInvoice($invoice);}
        });
        Invoice::updated(static function(Invoice $invoice):void {
            if(!$invoice->wasChanged('status')||$invoice->status!=='cancelled'){return;}
            $id=(int)$invoice->id;
            DB::afterCommit(static function()use($id):void {
                try{app(self::class)->closeUnpaid($id,PayCheck::notice('cancelled'));app(RenewalCycles::class)->closeEarlyCancelled($id);}
                catch(\Throwable $e){Log::warning('Domains invoice closure deferred.',['invoice_id'=>$id,'exception_class'=>$e::class,'reason'=>RuntimeReason::failure($e)]);}
            });
        });
        Service::updated(static function(Service $s):void {
            if(!$s->wasChanged('status')){return;}$id=(int)$s->id;
            DB::afterCommit(static function()use($id):void {
                try{foreach(Domain::where('service_id',$id)->orderBy('id')->limit(25)->pluck('id')as$d){app(self::class)->inspect((int)$d);}}
                catch(\Throwable $e){Log::warning('Domains acquisition wake deferred.',['service_id'=>$id,'exception_class'=>$e::class]);}
            });
        });
    }
}
