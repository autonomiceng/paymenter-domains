<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Retention;
use App\Enums\InvoiceTransactionStatus;
use App\Models\{Invoice,InvoiceTransaction,User};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\{Audit\Audit, Models\Domain, Models\Operation, Money\MoneyDisplay, Presentation\StaffTime};
use Paymenter\Extensions\Servers\Domains\Renewal\{Execution\RenewalAttempt, PaymentClearance, PaymentClearanceFailure};
use Paymenter\Extensions\Servers\Domains\Money\Returns\{AccountMoneyHolds, ReceiptReturns, RefundPayment, RefundProof, Refunds};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Money\{InvoiceMoney, MoneyDecisions};
use Paymenter\Extensions\Servers\Domains\Money\Allocations\FundsWaits;
use Paymenter\Extensions\Servers\Domains\Money\Native\{MoneyOutcome, MoneyRequest, MoneyResult, MoneyScope};
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationClaims, OperationEvent, Operations};
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalCycles;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\{ReminderDelivery, Reminders};
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalOwnership;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\{DomainReservations, HoldingAnchor};
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffHoldingReview;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{StaffReason, StaffReviewRefused};
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeDomainGuard;
/** Staff confirm a suspected departure once. One full money decision closes unpaid renewals, returns paid unsent renewals
 * where their payments came from, cancels the service and freezes the departure record; any blocking line rolls all of it back. No
 * provider call runs inside; the customer email is reserved inside and handed off once after commit. */
final class HoldingDeparture
{
    public const PERMISSION='admin.domains.holdings.depart';
    public const ACTION='depart';
    public const REASONS=['other_registrar'=>'Moved to another registrar.','other_account'=>'Moved to another account at the same registrar.','deleted'=>'Deleted at the registry.'];
    /** A definite absence read older than this needs Check again first. */
    public const FRESH=86400;
    /** Blocking lines in check order (mock 06c). */
    public const UNREADABLE=1, OWNER_HOLD=2, DISPUTE=3, OVERDRAWN=4, RETURN_SENDING=5, PAYMENT_PROCESSING=6, AT_REGISTRAR=7, RENEWAL_REVIEW=8, STALE=9;
    public const REASON_MISSING='Choose a reason.';
    public function __construct(private readonly Clock $clock){}

    /** Read-only preview for the staff page: advisory rows and the shared money projection. Never load, recovery or a writer.
     * @return array{block:?array,close:list<int>,credit:list<int>,kept:list<int>,card_minor:array<int,int>,credit_minor:array<int,int>} */
    public static function preview(Domain $d,int $now): array
    {
        try{
            $l=HoldingLocks::page($d);
            $ids=self::invoiceIds($l);
            $money=InvoiceMoney::projectBatch(Invoice::whereIn('id',$ids)->orderBy('id')->get(),
                InvoiceTransaction::with('gateway')->whereIn('invoice_id',$ids)->orderBy('id')->get(),InvoiceMoney::peers($ids));
            $a=self::assess($l,fn(int $id)=>$money[$id]??null,$now);
            // What each paid invoice would return, as confirmation counts it.
            $card=$credit=[];
            foreach($a['credit'] as $op){$id=(int)$op->invoice_id;[$card[$id],$credit[$id]]=self::shares($money[$id]);}
        }catch(\Throwable){return ['block'=>['line'=>self::UNREADABLE,'invoice'=>null,'operation'=>null,'hold_domain'=>null],'close'=>[],'credit'=>[],'kept'=>[],'card_minor'=>[],'credit_minor'=>[]];}
        $ids=fn(array $ops)=>array_map(fn($op)=>(int)$op->id,$ops);
        return ['block'=>$a['block'],'close'=>$ids($a['close']),'credit'=>$ids($a['credit']),'kept'=>$ids($a['kept']),'card_minor'=>$card,'credit_minor'=>$credit];
    }
    /** The card and account credit shares of everything held, once the invoice closes. @return array{int,int} */
    private static function shares(array $money): array
    {
        $all=['returnable'=>InvoiceMoney::held($money)]+$money;
        $shares=array_map(fn($id)=>InvoiceMoney::heldFor($all,$id),array_keys($money['receipts']));
        return [array_sum(array_column($shares,'card')),array_sum(array_column($shares,'credit'))];
    }

    /** Applied with the frozen record; Failed carries DepartureBlocked or a review refusal; Deferred is MoneyDecisions::BUSY. */
    public function confirm(User $actor,int $domainId,string $ticket,string $reason,string $note): MoneyResult
    {
        OperationClaims::outside();$seed=Domain::findOrFail($domainId);$claim=null;
        $blocked=fn(int $line)=>new DepartureBlocked(['line'=>$line,'invoice'=>null,'operation'=>null,'hold_domain'=>null]);
        $prepared=ReceiptReturns::owners(InvoiceTransaction::with('gateway')->where('status',InvoiceTransactionStatus::Succeeded)
            ->whereIn('invoice_id',$seed->operations()->where('action','renew')->whereNotNull('invoice_id')->select('invoice_id'))->get());
        $result=MoneyDecisions::run(new MoneyRequest($seed,staffId:(int)$actor->id,scope:MoneyScope::Full),function(array $l)use($actor,$ticket,$reason,$note,$prepared,&$claim):array{
            $claim=null; // A retried attempt reserves again; the rolled-back reservation is gone.
            $d=$l['domain'];$staff=$l['staff'];
            if(!$staff||!$staff->hasPermission('admin.domains.view')||!$staff->hasPermission('admin.domains.manage')||!$staff->hasPermission(self::PERMISSION)){
                throw new StaffReviewRefused(StaffHoldingReview::STAFF_REQUIRED);}
            if(!isset(self::REASONS[$reason])){throw new StaffReviewRefused(self::REASON_MISSING);}
            StaffReason::require($note);
            [$t,$history]=StaffHoldingReview::verify($l,(int)$actor->id,self::ACTION,$ticket,$this->clock);
            if(!DepartureChecks::suspected($d)){throw new \DomainException(StaffHoldingReview::CHANGED);}
            $now=$this->clock->now();$records=[];
            // Every affected invoice's peers in invoice id order before the first receipt-ledger read; later loads reuse them.
            foreach(self::invoiceIds($l) as $id){Operation::where('invoice_id',$id)->orderBy('id')->lockForUpdate()->get();}
            // Locked authority. An unreadable record is line 1; any block below rolls back what a load wrote.
            $money=function(int $id)use($l,&$records):?array{
                if(array_key_exists($id,$records)){return $records[$id];}
                try{return $records[$id]=InvoiceMoney::load($l,$id);}catch(\DomainException $e){if($e->getMessage()===InvoiceMoney::OWNER_CHANGED){throw $e;}return $records[$id]=null;}
            };
            $a=self::assess($l,$money,$now->getTimestamp());
            if($a['block']!==null){throw new DepartureBlocked($a['block']);}
            PaymentClearance::requireClear($l,array_map(fn($op)=>$op->invoice_id,[...$a['close'],...$a['credit']]));
            $dns=DepartureChecks::dnsCase($d);$absence=self::absenceAt($d);$outcomes=[];
            foreach($a['close'] as $op){
                RenewalCycles::retireDeparted($op,$l,self::REASONS[$reason],$this->clock);
                $outcomes[]=['operation_id'=>(int)$op->id,'invoice_id'=>(int)$op->invoice_id,'outcome'=>'cancelled_unpaid'];
            }
            // Paid but never sent: close it unsent with its retained receipts, then return every free share to its card or as
            // account credit. The shares read before these writes must equal what was reserved and credited exactly.
            $due=[];$creditBefore=self::creditMinor($l);$credited=0;
            foreach(array_unique(array_map(fn($op)=>(int)$op->invoice_id,$a['credit'])) as $id){$due[$id]=self::shares($money($id)??throw new DepartureBlocked(['line'=>self::UNREADABLE,'invoice'=>$id,'operation'=>null,'hold_domain'=>null]));}
            foreach($a['credit'] as $op){
                $id=(int)$op->invoice_id;
                $receipts=$l['transactions']->where('invoice_id',$id)->where('status',InvoiceTransactionStatus::Succeeded)->pluck('id')->map(fn($id)=>(int)$id)->values()->all();
                if($op->state!=='rejected'){FundsWaits::closeRenewal($op,$l,$now,$receipts);}
                [$card,$credit]=app(Refunds::class)->departLocked($l,$op,$prepared);$credited+=$credit;
                $due[$id]=[$due[$id][0]-$card,$due[$id][1]-$credit];
                $outcomes[]=['operation_id'=>(int)$op->id,'invoice_id'=>$id,'outcome'=>'credited','card_minor'=>$card,'credit_minor'=>$credit];
            }
            if(array_filter(array_merge(...$due))||self::creditMinor($l)-$creditBefore!==$credited){
                throw new DepartureBlocked(['line'=>self::RENEWAL_REVIEW,'invoice'=>$a['credit']?(int)$a['credit'][0]->invoice_id:null,'operation'=>null,'hold_domain'=>null]);
            }
            $told=[]; // The credits this decision made, which its email names.
            foreach($a['kept'] as $op){$outcomes[]=['operation_id'=>(int)$op->id,'invoice_id'=>(int)$op->invoice_id,'outcome'=>'kept'];}
            // Nothing stays free on any closed invoice, from fresh locked rows. A card return just reserved is still being sent.
            foreach(array_unique(array_map(fn($op)=>(int)$op->invoice_id,[...$a['close'],...$a['credit']])) as $id){
                $r=InvoiceMoney::lockedRecord($l,$id,Operation::where('invoice_id',$id)->orderBy('id')->lockForUpdate()->get());
                if($r['T']!==0||$r['pool']!==0||$r['pending']||$r['invalidDebt']||$r['ownerHold']){throw new DepartureBlocked(['line'=>self::RENEWAL_REVIEW,'invoice'=>$id,'operation'=>null,'hold_domain'=>null]);}
                foreach($a['credit'] as $op){$told+=array_diff_key(Reminders::credits($op,$r),Reminders::credits($op,$money($id)));}
            }
            $record=['identity'=>DepartureProof::identity($d),'reason'=>$reason,'note'=>$note,'actor_id'=>(int)$staff->id,'confirmed_at'=>$now->format(DATE_ATOM),
                'absence'=>['identity'=>ObservationRecords::identity($d),'at'=>$absence],'registry'=>$d->observation['departure_check']['registry']??null,
                'dns_case'=>$dns,'invoices'=>$outcomes,'credit_minor'=>$credited];
            $history[]=['key'=>$t['key'],'actor_id'=>(int)$staff->id,'action'=>self::ACTION,'reason'=>$note,'at'=>$now->format(DATE_ATOM),
                'before'=>['status'=>$d->status],'after'=>['status'=>'departed']];
            $d->update(['status'=>'departed','renewal_policy'=>[...($d->renewal_policy??[]),'departure'=>$record,'staff_holdings'=>$history]]);
            NativeDomainGuard::departed($l);
            DomainReservations::releaseDeparted($l);
            // The customer email is reserved here and handed off only after commit, so a rollback sends nothing.
            $email=self::notice($l,$record,array_keys($told),$now,$claim);
            if($email!==null){$history[array_key_last($history)]['email']=$email;}
            if($email!==null){$d->update(['renewal_policy'=>[...$d->renewal_policy,'staff_holdings'=>$history]]);}
            // Only this holding's departure review and its stopped-sync alert: a departed domain never syncs again, so Resume
            // sync has nothing to resume. Money, dispute, delivery and loss alerts stay open.
            ObligationAlerts::resolveDomain((int)$d->id,[RenewalOwnership::REVIEW,'observation_review'],$now->getTimestamp());
            return $record;
        },PaymentClearance::transaction((int)$seed->user_id));
        if($result->error instanceof PaymentClearanceFailure){
            return new MoneyResult(MoneyOutcome::Failed,error:$blocked($result->error->openInvoices===null?self::UNREADABLE:self::PAYMENT_PROCESSING));
        }
        if($result->outcome===MoneyOutcome::Applied){
            $at=$this->clock->now()->getTimestamp();
            if($claim&&!self::followUp($domainId,'email',fn()=>ReminderDelivery::handoff($claim,$at))){self::alert($domainId,'delivery_uncertain',$at);}
        }
        return $result;
    }

    private static function followUp(int $domainId,string $stage,\Closure $run): bool
    {
        try{return $run()!==false;}
        catch(\Throwable $e){
            try{logger()->warning('Domains departure follow-up deferred.',['domain_id'=>$domainId,'stage'=>$stage,'exception_class'=>$e::class]);}catch(\Throwable){}
            return false;
        }
    }

    /** Reserves the one departure email (mocks 08, 08b, 08c) under the decision's locks. Returns the Email sent fact for
     * the history entry: delivery key, subject and recipient. Building the email data or a template or channel failure
     * leaves the staff alert and never blocks the confirmation; database errors pass through to the decision.
     * The credits its email names count as told, so only a later credit sends a refund email. */
    private static function notice(array $l,array $record,array $told,\DateTimeImmutable $now,?array &$claim): ?array
    {
        $d=$l['domain'];$user=$l['user'];$identity='departure:'.$record['identity']['service_id'].':'.$record['identity']['authority_generation'];
        try{
            $renewals=[];
            foreach($record['invoices'] as $o){
                if(!in_array($o['outcome'],['cancelled_unpaid','credited'],true)){continue;}
                $invoice=$l['invoices']->firstWhere('id',$o['invoice_id']);$credited=$o['outcome']==='credited';$card=$credited?$o['card_minor']:0;
                $amount=$credited?PricingRule::decimal($card+$o['credit_minor']):$l['operations']->firstWhere('id',$o['operation_id'])->amount;
                $number=(string)($invoice?->number??$o['invoice_id']);
                $renewals[]=['invoice'=>$number,'name'=>ucfirst(Reminders::named($number)),'credited'=>$credited,
                    'amount'=>MoneyDisplay::notice($amount,allowZero:true),
                    'card'=>$card>0?MoneyDisplay::charge($card):null,'credit'=>$credited&&$o['credit_minor']>0?MoneyDisplay::charge($o['credit_minor']):null];
            }
            $zone=StaffTime::zone();
            $data=['domain'=>$d->domain,'deleted'=>$record['reason']==='deleted','same_registrar'=>$record['reason']==='other_account',
                'date'=>StaffTime::day($now->setTimezone($zone)),'renewals'=>$renewals,
                // A deleted domain has no new provider to set up DNS at.
                'dns'=>$record['reason']==='deleted'?null:$record['dns_case'],
                'domain_url'=>url('/domains/'.$d->id),
                'support_url'=>\Paymenter\Extensions\Servers\Domains\Presentation\Missing::supportUrl()??'','company'=>\Paymenter\Extensions\Servers\Domains\Dns\CompanyLabels::company()];
            $claim=ReminderDelivery::reserve((int)$d->id,$identity,'domains_domain_departed',$data,$user,$now->getTimestamp());
            if(!$claim){return null;}
            foreach($claim['mail']?$told:[] as $credit){Audit::append((int)$d->id,'notice_suppressed',['template'=>'domains_domain_order_refunded','at'=>$now->format(DATE_ATOM)],hash('sha256',$d->id.':'.$credit),'domain',(int)$user->id);}
            return ['delivery_key'=>hash('sha256',$d->id.':'.$identity),'subject'=>$claim['mail']?->envelope()->subject,'to'=>$claim['mail']?(string)$user->email:null];
        }
        catch(\Illuminate\Database\QueryException|\PDOException $e){throw $e;}
        catch(\Throwable){$claim=null;ObligationAlerts::record($d,'template_failed',$now->getTimestamp(),null,$identity);return null;}
    }
    private static function alert(int $id,string $code,int $now): void
    {
        try{DB::transaction(function()use($id,$code,$now):void{$d=Domain::whereKey($id)->lockForUpdate()->first();if($d){ObligationAlerts::record($d,$code,$now);}});}
        catch(\Throwable $e){try{logger()->warning('Domains departure email failure could not be recorded.',['domain_id'=>$id,'exception_class'=>$e::class]);}catch(\Throwable){}}
    }
    /** First blocking line in check order, plus the renewals confirmation closes and the completed ones it keeps.
     * @param \Closure(int):?array $money a locked load or a projection; null means unreadable
     * @return array{block:?array,close:list<Operation>,credit:list<Operation>,kept:list<Operation>} */
    private static function assess(array $l,\Closure $money,int $now): array
    {
        $disputes=AccountMoneyHolds::disputes($l['user']);$holds=AccountMoneyHolds::open($l['user'],$disputes);
        $d=$l['domain'];$ownerHeld=$holds!==[];$blocks=[];$close=[];$credit=[];$kept=[];
        $block=static function(int $line,?int $invoice=null,?int $op=null)use(&$blocks,$l,$ownerHeld):void{
            $blocks[]=['line'=>$line,'invoice'=>$invoice,'operation'=>$op,'hold_domain'=>in_array($line,[self::OWNER_HOLD,self::OVERDRAWN],true)?($ownerHeld?(int)$l['domain']->id:null):null];
        };
        if($ownerHeld){$block(self::OWNER_HOLD,$holds[0]['bill_invoice_id']??$holds[0]['invoice_id']);}
        foreach(self::renewals($l) as $op){
            $invoice=$op->invoice_id===null?null:(int)$op->invoice_id;
            $r=$invoice===null?null:$money($invoice);
            if($invoice!==null&&$r===null){$block(self::UNREADABLE,$invoice);continue;}
            if($r!==null){
                if($r['invalidDebt']){$block(self::UNREADABLE,$invoice);}
                if($r['ownerHold']){$block(self::OWNER_HOLD,$invoice);}
                if(array_filter($r['receipts'],fn($x)=>$x['review'])){$block(self::DISPUTE,$invoice);}
                // Once every loss here is closed, separate bills have asked for that money and it is no longer owed here. A
                // shortfall outside the card payments (F) has no bill.
                $losses=array_filter($disputes,fn($x)=>$x['invoice_id']===$invoice&&$x['state']!=='won'&&$x['bill_invoice_id']!==$invoice);
                $closed=array_diff(array_column($losses,'state'),['closed'])?0:array_sum(array_column($losses,'amount_minor'));
                if($r['overdrawn']&&($r['F']>0||$r['deficit']>$closed)){$block(self::OVERDRAWN,$invoice);}
                if($r['hold']||array_sum(array_column($r['receipts'],'reserved'))>0){$block(self::RETURN_SENDING,$invoice);}
                if($r['pending']){$block(self::PAYMENT_PROCESSING,$invoice);}
            }
            $generation=$op->authority_generation===$d->authority_generation&&(int)$op->service_id===(int)$d->service_id;
            if($op->state==='succeeded'){$kept[]=$op;continue;}
            if(!in_array($op->state,[...OperationEvent::UNSENT,'rejected'],true)||Operations::worker($op)!==null){$block(self::AT_REGISTRAR,$invoice,(int)$op->id);continue;}
            if(in_array($op->state,OperationEvent::UNSENT,true)&&$generation&&RenewalCycles::canRetireUnpaid($op,$l)){$close[]=$op;continue;}
            if(in_array($op->state,OperationEvent::UNSENT,true)&&$generation&&$r!==null&&self::paidUnsent($op,$l)){$credit[]=$op;continue;}
            // Closed earlier with nothing left on its invoice, or only a deficit judged above: history, not part of this closure.
            if($op->state==='rejected'&&$r!==null&&(InvoiceMoney::settled($r)||$r['overdrawn']&&$r['T']===0)){continue;}
            // Closed unsent earlier with money still free on its invoice: the same credit closure, without closing it again.
            if($op->state==='rejected'&&$generation&&$r!==null&&self::closedUnsent($op,$l)){$credit[]=$op;continue;}
            if($op->state==='rejected'&&$invoice===null){continue;}
            $block(self::RENEWAL_REVIEW,$invoice,(int)$op->id);
        }
        // Acquisitions keep their completed history and an adoption's proved history; one that never finished is not a departure.
        foreach($l['operations']->whereIn('action',['register','transfer']) as $op){
            if($op->state!=='succeeded'&&!HoldingAnchor::adopted($op,$l)){$block(self::RENEWAL_REVIEW,$op->invoice_id===null?null:(int)$op->invoice_id,(int)$op->id);}
        }
        $at=self::absenceAt($d);
        if($at===null||$now-$at>self::FRESH){$block(self::STALE);}
        usort($blocks,fn($a,$b)=>$a['line']<=>$b['line']);
        return ['block'=>$blocks[0]??null,'close'=>$close,'credit'=>$credit,'kept'=>$kept];
    }
    /** Paid or part paid, never attempted at the registrar and still on the current expiry: the same proof the renewal
     * funds closure checks before it closes the request unsent. Reads only. */
    private static function paidUnsent(Operation $op,array $l): bool
    {
        $d=$l['domain'];$invoice=$l['invoices']->firstWhere('id',$op->invoice_id);
        if($op->action!=='renew'||$op->funding_basis!=='paid_invoice'||!$invoice||!in_array($invoice->status,['paid','pending'],true)
            ||!RenewalCycles::registrarVirgin($op)||!RenewalCycles::moneyMoved($l,(int)$invoice->id)
            ||$op->base_expires_at?->format('Y-m-d')!==$d->provider_expires_at?->format('Y-m-d')){return false;}
        try{RefundProof::requireUnsent($op,$d);RefundPayment::requireLine($op,$l);return true;}catch(\DomainException){return false;}
    }
    /** A renewal the funds closure already closed unsent with its retained receipts, as the departure credit requires. */
    private static function closedUnsent(Operation $op,array $l): bool
    {
        if(!isset(RenewalAttempt::of($op)->terminal()['evidence']['transactions'])||!FundsWaits::closedRenewal($op,$l['domain'])){return false;}
        try{RefundProof::requireUnsent($op,$l['domain']);RefundPayment::requireLine($op,$l);return true;}catch(\DomainException){return false;}
    }
    private static function creditMinor(array $l): int
    { return PricingRule::minor((string)(\App\Models\Credit::where('user_id',$l['user']->id)->where('currency_code','USD')->value('amount')??'0.00')); }
    /** @return list<int> renewal invoice ids, ascending */
    private static function invoiceIds(array $l): array
    { return self::renewals($l)->pluck('invoice_id')->filter()->map(fn($id)=>(int)$id)->unique()->sort()->values()->all(); }
    private static function renewals(array $l): \Illuminate\Support\Collection
    { return $l['operations']->where('action','renew')->sortBy('id')->values(); }
    /** Time of the identity-bound definite absence read, or null when unproved. */
    public static function absenceAt(Domain $d): ?int
    {
        $time=static function(mixed $v): ?int { try { return is_string($v)?(new \DateTimeImmutable($v))->getTimestamp():(is_int($v)?$v:null); } catch (\Throwable) { return null; } };
        $proof=$d->observation['renewal_ownership']??null;
        if(is_array($proof)&&($proof['identity']??null)===ObservationRecords::identity($d)&&($proof['owned']??null)===false){return $time($proof['at']??null);}
        $failure=$d->observation['record_failure']??null;
        return is_array($failure)&&($failure['identity']??null)===ObservationRecords::identity($d)&&($failure['code']??null)==='domain_not_in_account'?$time($failure['at']??null):null;
    }
}
