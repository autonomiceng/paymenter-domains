<?php
// Adapted from Enom 444f31c Services/{Reminders,TransferNotifications}.php; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Services;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Holding\Retention\HistoryRetention;
use Paymenter\Extensions\Servers\Domains\{Money\MoneyDisplay, Money\Returns\DisputeRecoveries, Money\Returns\ReceiptReturns};
/** Dormant explicit worker. No provider calls, financial mutation, registration or default activation. */
final readonly class Reminders
{
    public function __construct(private Clock $clock,private AccountBindings $bindings) {}
    public function sweep(int $accounts=8,int $limit=25):int
    {
        OperationClaims::outside();$sent=0;
        if($accounts<1||$accounts>32){throw new \InvalidArgumentException('Invalid account batch.');}
        for($turn=0;$turn<$accounts;$turn++){
            // Claim one account only; an interrupted account cannot advance every other cursor.
            foreach(ReminderSchedules::next($this->clock->now()->getTimestamp(),$limit) as $id){
                try{$sent+=$this->remind((int)$id)?1:0;}catch(\Throwable $e){
                    try{logger()->warning('Domains reminder check failed.', ['domain_id'=>(int)$id,'exception_class'=>$e::class]);}
                    catch(\Throwable){} // Logging cannot interrupt the account sweep or its failure evidence.
                    $this->failure((int)$id,'reminder_failed');
                }
            }
        }
        return $sent;
    }
    public function remind(int $id):bool
    {
        OperationClaims::outside();$now=$this->clock->now();$seed=Domain::findOrFail($id);
        if(!$seed->billing_managed||$seed->adoptionPending()){return false;}
        $claim=FreshTransaction::run(function()use($seed,$now):?array {
            $l=HoldingLocks::take($seed,released:$seed->reservation_name===null);$d=$l['domain'];
            $schedule=DB::table('domains_reminder_schedules')->where('server_id',$d->server_id)->lockForUpdate()->first();
            $deliver=$schedule&&$schedule->account_fingerprint===$d->account_fingerprint&&$l['server']->enabled;
            $schedule??=(object)['enabled'=>false,'before_days'=>'[]','after_days'=>'[]'];
            $alerts=ObligationAlerts::retained($l,$now->getTimestamp());
            if(isset($schedule->account_fingerprint)&&$schedule->account_fingerprint!==$d->account_fingerprint){$alerts[]=ObligationAlerts::record($d,'schedule_binding',$now->getTimestamp());}
            $candidates=[RenewalReminders::plan($l,$schedule,$now,$alerts,$this->bindings),TransferNotifications::plan($l,$now,$alerts),self::recovery($l,$now,$alerts),self::refund($l,$now,$alerts)];$notice=null;
            foreach($candidates as $candidate){if($candidate&&($schedule->enabled||in_array($candidate['template'],['domains_transfer_code_paid','domains_domain_order_refunded','domains_credit_removed'],true))&&!HistoryRetention::replayed('reminder',hash('sha256',$d->id.':'.$candidate['identity']))&&!DB::table('domains_reminder_deliveries')->where('delivery_key',hash('sha256',$d->id.':'.$candidate['identity']))->exists()){$notice=$candidate;break;}}
            foreach(DB::table('domains_reminder_deliveries')->where('domain_id',$id=$d->id)->whereIn('state',['handoff','uncertain'])->get() as $delivery){
                $alerts[]=ObligationAlerts::record($d,'delivery_uncertain',$now->getTimestamp());
            }
            ObligationAlerts::finish($d,$alerts,$now->getTimestamp());
            if(!$notice||!$deliver){return null;}
            try{$claim=ReminderDelivery::reserve((int)$d->id,$notice['identity'],$notice['template'],$notice['data'],$l['user'],$now->getTimestamp());
                return $claim?[...$claim,'failure_key'=>ObligationAlerts::key($d,'template_failed',null,$notice['identity'])]:null;}
            catch(\Throwable){ObligationAlerts::record($d,'template_failed',$now->getTimestamp(),null,$notice['identity']);return null;}
        });
        $sent=ReminderDelivery::handoff($claim,$now->getTimestamp());
        if($sent){DB::table('domains_obligation_alerts')->where('alert_key',$claim['failure_key'])->whereNull('resolved_at')->update(['resolved_at'=>$now->getTimestamp()]);}
        if($claim&&!$sent){$this->failure($id,'delivery_uncertain');}return $sent;
    }
    private function failure(int $id,string $code):void
    {
        try{DB::transaction(function()use($id,$code):void {
            $d=Domain::whereKey($id)->lockForUpdate()->first();if($d){ObligationAlerts::record($d,$code,$this->clock->now()->getTimestamp());}
        });}catch(\Throwable $e){
            try{logger()->warning('Domains reminder failure could not be recorded.', ['domain_id'=>$id,'exception_class'=>$e::class]);}
            catch(\Throwable){} // Database or logging failure is not a customer-send permission.
        }
    }
    private static function recovery(array $l,\DateTimeImmutable $now,array &$alerts):?array
    {
        // Every pending notice is checked for lateness; the first one found is the one to send.
        $notice=null;$checked=[];
        foreach($l['operations'] as $op){
            $holds=\Paymenter\Extensions\Servers\Domains\Models\Operation::where('invoice_id',$op->invoice_id)->orderBy('id')->get()
                ->flatMap(fn($peer)=>$peer->funding['dispute_holds']??[])->all();
            $ids=array_unique(array_column($holds,'dispute_id'));
            foreach($ids as $id){
                $anchor=DB::table('domains_obligation_alerts')->where('alert_key',DisputeRecoveries::key('account_money_hold',$id))->first();
                if(!$anchor||(int)$anchor->domain_id!==(int)$l['domain']->id||isset($checked[$id])){continue;}
                $checked[$id]=true;
                // The notice is due from the first removal on any peer. A later increment never restarts its overdue clock.
                $minor=0;$at=null;$unreadable=false;
                foreach($holds as $hold){
                    if($hold['dispute_id']!==$id||$hold['removed_minor']<=0){continue;}
                    $minor+=$hold['removed_minor'];$time=is_string($hold['at']??null)?strtotime($hold['at']):false;
                    if($time===false||$time>$now->getTimestamp()){$unreadable=true;}else{$at=$at===null?$time:min($at,$time);}
                }
                if($minor===0){continue;}
                $identity='recovery:'.$id;$key=hash('sha256',$l['domain']->id.':'.$identity);
                if(HistoryRetention::replayed('reminder',$key)||DB::table('domains_reminder_deliveries')->where('delivery_key',$key)->exists()){continue;}
                if($unreadable||$at===null||$at<$now->getTimestamp()-3600){$alerts[]=ObligationAlerts::record($l['domain'],'credit_notice_overdue',$now->getTimestamp(),(int)$op->id);}
                $invoice=$l['invoices']->firstWhere('id',$op->invoice_id);
                $notice??=['identity'=>$identity,'template'=>'domains_credit_removed','data'=>['amount'=>MoneyDisplay::notice(PricingRule::decimal($minor)),
                    'invoice_number'=>$invoice?->number??$op->invoice_id,'domain_url'=>url('/domains/'.$l['domain']->id),'support_url'=>\Paymenter\Extensions\Servers\Domains\Presentation\Missing::supportUrl()??'']];
            }
        }
        return $notice;
    }
    private static function refund(array $l,\DateTimeImmutable $now,array &$alerts):?array
    {
        $d=$l['domain'];
        foreach($l['operations'] as $op){
            if(ReceiptReturns::malformed($op)){continue;} // An unreadable return sends no credit notice until staff review it.
            // A closed order can credit more than once, and each credit gets its own notice.
            try{ReceiptReturns::effective($op);}catch(\DomainException){continue;}
            $plans=[];$credits=[];$removed=[];
            if(isset($op->funding['refund'])){$plans['refund:'.$op->id]=$op->funding['refund'];}
            foreach(array_values($op->funding['late_credits']??[]) as $i=>$late){$plans['refund:'.$op->id.':'.$i]=$late;}
            if($plans){$removed=DisputeRecoveries::removedReceipts($op);}
            foreach($plans as $identity=>$plan){
                // A lost dispute removed credit from this receipt, here or on a peer, so a notice saying the credit can be used would be wrong.
                if(!DisputeRecoveries::planRemoved($plan,$removed)){$credits[$identity]=$plan;}
                // A released allocation commits after its plan's bridge and needs a separate delivery identity.
                foreach($plan['allocations']??[] as $a){
                    $r=$op->funding['receipt_return_results'][$a['key']]??[];
                    if(($r['state']??null)!=='released'||$r['credit_minor']<=0||DisputeRecoveries::planRemoved(['allocations'=>[$a]],$removed)){continue;}
                    $credits[$identity.':released:'.hash('sha256',$a['key'])]=['to'=>'account_credit','amount'=>PricingRule::decimal($r['credit_minor']),
                        'currency'=>$plan['currency'],'credit_id'=>$r['credit_id']??null,'at'=>$r['at']??null];
                }
            }
            foreach($credits as $identity=>$r){
            if(is_array($r)&&($r['to']??null)==='original_payment'&&($bridge=ReceiptReturns::bridge($r))>0){$r=[...$r,'to'=>'account_credit','amount'=>PricingRule::decimal($bridge)];}
            if($op->state!=='rejected'||!is_array($r)||($r['to']??null)!=='account_credit'||($r['currency']??null)!=='USD'
                ||$op->account_fingerprint!==$d->account_fingerprint||$op->authority_generation!==$d->authority_generation){continue;}
            $credit=$l['credit'];
            if(!$credit||$credit->id!==($r['credit_id']??null)||$credit->user_id!==$d->user_id||$credit->currency_code!=='USD'){continue;}
            if(HistoryRetention::replayed('reminder',hash('sha256',$d->id.':'.$identity))||DB::table('domains_reminder_deliveries')->where('delivery_key',hash('sha256',$d->id.':'.$identity))->exists()){continue;}
            try{$at=new \DateTimeImmutable($r['at']??'invalid');}catch(\Throwable){$at=null;}
            if(!$at||$at>$now){$alerts[]=ObligationAlerts::record($d,'credit_notice_overdue',$now->getTimestamp(),(int)$op->id);continue;}
            return ['identity'=>$identity,'template'=>'domains_domain_order_refunded','data'=>['domain'=>$d->domain,
                'action'=>match($op->action){'register'=>'registration','transfer'=>'transfer','renew'=>'renewal','privacy_purchase'=>'privacy purchase','privacy_renew'=>'privacy renewal',default=>'domain request'},
                'amount'=>MoneyDisplay::notice($r['amount']),'domain_url'=>url('/domains/'.$d->id)]];
            }
        }
        return null;
    }
}
