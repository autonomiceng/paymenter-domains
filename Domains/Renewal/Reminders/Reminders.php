<?php
// Adapted from Enom 444f31c Services/{Reminders,TransferNotifications}.php; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal\Reminders;
use App\Models\Invoice;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Management\Contacts\SavedContacts;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ContactCheck;
use Paymenter\Extensions\Servers\Domains\Presentation\{Missing, StaffTime};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Profiles;
use Paymenter\Extensions\Servers\Domains\Renewal\BillingCalendar;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalOwnership;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use Paymenter\Extensions\Servers\Domains\{Money\MoneyDisplay, Money\Returns\DisputeRecoveries, Money\Returns\ReceiptReturns};
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferNotifications;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\Support\FreshTransaction;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
/** RuntimeWork runs this worker. No provider calls or financial mutation. */
final readonly class Reminders
{
    public function __construct(private Clock $clock,private AccountBindings $bindings) {}
    public function sweep(int $accounts=8,int $limit=ReminderSchedules::PAGE):int
    {
        OperationClaims::outside();$sent=0;
        if($accounts<1||$accounts>32){throw new \InvalidArgumentException('Invalid account batch.');}
        foreach(ReminderSchedules::next($this->clock,$limit,$accounts) as $id){
            $sent+=$this->check($id)?1:0;
        }
        return $sent;
    }
    /** Delivery problems must not interrupt a registrar refresh or the account sweep. */
    public function check(int $id, bool $contactOnly=false): bool
    {
        try { return $this->remind($id,$contactOnly); }
        catch (\Throwable $e) {
            try { logger()->warning('Domains reminder check failed.', ['domain_id'=>$id,'exception_class'=>$e::class]); }
            catch (\Throwable) {} // Logging cannot interrupt failure recording.
            $this->failure($id,'reminder_failed');
            return false;
        }
    }
    public function remind(int $id, bool $contactOnly=false):bool
    {
        OperationClaims::outside();$now=$this->clock->now();$seed=Domain::findOrFail($id);
        if(!$seed->billing_managed||$seed->adoptionPending()){return false;}
        $claim=FreshTransaction::run(function()use($seed,$now,$contactOnly):?array {
            $l=HoldingLocks::take($seed,released:$seed->reservation_name===null);$d=$l['domain'];
            $notice=$contactOnly ? null : $this->scheduled($l,$now);
            $notice??=$this->contact($l,$now);
            if(!$notice||!$l['server']->enabled){return null;}
            try{$claim=ReminderDelivery::reserve((int)$d->id,$notice['identity'],$notice['template'],$notice['data'],$l['user'],$now->getTimestamp());
                return $claim?[...$claim,'failure_key'=>ObligationAlerts::key($d,'template_failed',null,$notice['identity'])]:null;}
            catch(\Throwable){ObligationAlerts::record($d,'template_failed',$now->getTimestamp(),null,$notice['identity']);return null;}
        });
        $sent=ReminderDelivery::handoff($claim,$this->clock->now()->getTimestamp());
        if($sent){ObligationAlerts::resolveKey($claim['failure_key'],$now->getTimestamp());}
        if($claim&&!$sent){$this->failure($id,'delivery_uncertain');}return $sent;
    }
    private function scheduled(array $l, \DateTimeImmutable $now): ?array
    {
        $d=$l['domain'];
        $schedule=ReminderSchedules::read();
        $alerts=ObligationAlerts::retained($l,$now->getTimestamp());
        // Days that can't be read send no scheduled notice. The renewal checks still run, so an alert whose cause is still there stays open.
        if($schedule===null){$alerts[]=ObligationAlerts::record($d,'reminder_failed',$now->getTimestamp());$schedule=['enabled'=>false,'before'=>[],'after'=>[]];}
        $candidates=[RenewalReminders::plan($l,$schedule,$now,$alerts,$this->bindings),TransferNotifications::plan($l,$now,$alerts),self::recovery($l,$now,$alerts),self::refund($l,$now,$alerts)];$notice=null;
        foreach($candidates as $candidate){if($candidate&&($schedule['enabled']||in_array($candidate['template'],['domains_transfer_code_paid','domains_domain_order_refunded','domains_credit_removed','domains_dispute_credit_applied'],true))&&!Audit::used(hash('sha256',$d->id.':'.$candidate['identity']))){$notice=$candidate;break;}}
        if(Audit::openNotices((int)$d->id,(int)$d->user_id)->exists()){
            $alerts[]=ObligationAlerts::record($d,'delivery_uncertain',$now->getTimestamp());
        }
        ObligationAlerts::finish($d,$alerts,$now->getTimestamp());
        return $notice;
    }

    /** The customer gets a reminder. Only the registrar sends the actual verification link. */
    private function contact(array $l, \DateTimeImmutable $now): ?array
    {
        $d = $l['domain'];
        $check = SavedContacts::customerVerification($d);
        if (!isset($check['request'], $check['checked_at']) || !$l['server']->enabled || RenewalOwnership::blocked($d)) { return null; }
        $age = $now->getTimestamp() - $check['checked_at'];
        if ($age < 0 || $age >= 86400) { return null; }
        $state = ContactCheck::of($check);
        $deadline = null;
        if ($state === ContactCheck::Scheduled) {
            $day = StaffTime::calendarDay($check['due']);
            if (!$day || ($days = BillingCalendar::daysLeft($check['due'], $now)) <= 0) { return null; }
            $stage = $days <= 3 ? 'last' : 'first';
            $deadline = $day->format('M j, Y');
        } elseif ($state === ContactCheck::Suspended) {
            $stage = 'suspended';
        } else { return null; }
        $identity = 'contact:'.$d->authority_generation.':'.$check['request'].':'.$stage;
        if (Audit::used(hash('sha256',$d->id.':'.$identity))) { return null; }
        $this->bindings->requireReadableLocked($l['server'],$l['account']);
        $subject = Profiles::of($d->registrar_key)?->verificationSubject;
        return ['identity'=>$identity, 'template'=>$deadline ? 'domains_contact_verify' : 'domains_contact_suspended',
            'data'=>['domain'=>$d->domain, 'domain_url'=>url('/domains/'.$d->id), 'support_url'=>Missing::supportUrl(),
                'deadline'=>$deadline, 'address'=>$check['email'], 'verification_subject'=>$subject ? sprintf($subject,$d->domain) : null]];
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
    /** The invoice money record of each operation, read once per invoice; null when it cannot be read, so no notice goes out. */
    private static function money(\Paymenter\Extensions\Servers\Domains\Models\Operation $op,array &$read): ?array
    {
        if($op->invoice_id===null){return null;}
        if(!array_key_exists($op->invoice_id,$read)){try{$read[$op->invoice_id]=InvoiceMoney::project((int)$op->invoice_id);}catch(\Throwable){$read[$op->invoice_id]=null;}}
        return $read[$op->invoice_id];
    }
    /** When the Domains credit movement whose key starts with $prefix was recorded, from its native row. */
    private static function moved(\Paymenter\Extensions\Servers\Domains\Models\Operation $op,string $prefix): ?\DateTimeInterface
    { return \App\Models\InvoiceTransaction::where('invoice_id',$op->invoice_id)->where('transaction_id','like',$prefix.'%')->orderBy('id')->first()?->created_at; }
    private static function recovery(array $l,\DateTimeImmutable $now,array &$alerts):?array
    {
        // Every pending notice is checked for lateness; the first one found is the one to send.
        $notice=null;$checked=[];$read=[];
        foreach($l['operations'] as $op){
            $holds=self::money($op,$read)['assessments']??[];
            foreach(array_unique(array_column($holds,'dispute')) as $id){
                $anchor=DB::table('domains_obligation_alerts')->where('alert_key',DisputeRecoveries::key('dispute_recovery',$id))->first();
                if(!$anchor||(int)$anchor->domain_id!==(int)$l['domain']->id||isset($checked[$id])){continue;}
                $checked[$id]=true;
                // The notice is due from the first removal on any peer. A later increment never restarts its overdue clock.
                $minor=0;$at=null;$unreadable=false;$billId=null;
                foreach($holds as $hold){
                    if($hold['dispute']!==$id||$hold['removed']<=0){continue;}
                    $minor+=$hold['removed'];$time=$hold['at'];$billId=$hold['bill_invoice_id']??$billId;
                    if($time===null||$time>$now->getTimestamp()){$unreadable=true;}else{$at=$at===null?$time:min($at,$time);}
                }
                if($minor===0){continue;}
                $identity='recovery:'.$id;$key=hash('sha256',$l['domain']->id.':'.$identity);
                if(Audit::used($key)){continue;}
                if($unreadable||$at===null||$at<$now->getTimestamp()-3600){$alerts[]=ObligationAlerts::record($l['domain'],'credit_notice_overdue',$now->getTimestamp(),(int)$op->id);}
                $invoice=$l['invoices']->firstWhere('id',$op->invoice_id);
                $notice??=['identity'=>$identity,'template'=>$billId===null?'domains_credit_removed':'domains_dispute_credit_applied','data'=>['amount'=>MoneyDisplay::notice(PricingRule::decimal($minor)),
                    'invoice_number'=>$invoice?->number??$op->invoice_id,'invoice_name'=>self::named((string)($invoice?->number??$op->invoice_id)),...self::bill($billId),'domain_url'=>url('/domains/'.$l['domain']->id),'support_url'=>$support=Missing::supportUrl()??'','support_label'=>$support!==''&&$support===Missing::ticketUrl()?'Open a ticket':'Contact support']];
            }
        }
        return $notice;
    }
    /** "invoice INV-26" or "invoice #26", for a sentence. */
    public static function named(string $number): string { return 'invoice '.(ctype_digit($number)?'#':'').$number; }
    /** The dispute invoice the credit went to: its name, its page and what is still open on it. @return array<string,string|bool|null> */
    private static function bill(?int $id): array
    {
        $bill=$id===null?null:Invoice::find($id);
        if(!$bill){return ['bill_number'=>null];}
        $open=$bill->status===Invoice::STATUS_PENDING&&(float)$bill->remaining>0;
        return ['bill_number'=>self::named((string)($bill->number?:$bill->id)),'bill_url'=>route('invoices.show',$bill),'bill_paid'=>$bill->status===Invoice::STATUS_PAID,
            'bill_due'=>$open?MoneyDisplay::notice((string)$bill->remaining):null,'bill_by'=>$open&&$bill->due_at?StaffTime::day($bill->due_at):null];
    }
    /** A closed order can credit more than once. Each credit is told once, by its own delivery identity. @return array<string,array{int,int,string}> */
    public static function credits(\Paymenter\Extensions\Servers\Domains\Models\Operation $op,array $money):array
    {
        $credits=[];$removed=DisputeRecoveries::removedReceipts($money);
        foreach(ReceiptReturns::returns($op,$money) as $plan){
            // Each later credit keeps its own delivery identity: its number, or 'closed' for the closed receipt return.
            $identity='refund:'.$op->id.($plan['increment']==='refund'?'':':'.(str_starts_with($plan['increment'],'late:')?substr($plan['increment'],5):$plan['increment']));
            // A lost dispute removed credit from this receipt, here or on a peer, so a notice saying the credit can be used would be wrong.
            if($plan['bridge_minor']>0&&!DisputeRecoveries::planRemoved($plan,$removed)){$credits[$identity]=[$plan['bridge_minor'],$plan['credit_id'],'domains-credit:'.$op->id.':'.$plan['increment'].':'];}
            // A released allocation commits after its plan's local credit and needs a separate delivery identity.
            foreach($plan['allocations'] as $a){
                $r=$money['released'][$op->id][$a['key']]??null;
                if(!$r||$r['minor']<=0||DisputeRecoveries::planRemoved(['payments'=>[],'allocations'=>[$a]],$removed)){continue;}
                $credits[$identity.':released:'.hash('sha256',$a['key'])]=[$r['minor'],$r['credit_id'],'domains-credit:'.$op->id.':void:'.hash('sha256',$a['key']).':'];
            }
        }
        return $credits;
    }
    private static function refund(array $l,\DateTimeImmutable $now,array &$alerts):?array
    {
        $d=$l['domain'];$read=[];
        foreach($l['operations'] as $op){
            // An unreadable money record sends no credit notice until staff review it.
            if($op->return_to===null||!($money=self::money($op,$read))){continue;}
            foreach(self::credits($op,$money) as $identity=>[$minor,$creditId,$prefix]){
            if($op->state!=='rejected'||$op->account_fingerprint!==$d->account_fingerprint||$op->authority_generation!==$d->authority_generation){continue;}
            $credit=$l['credit'];
            if(!$credit||$credit->id!==$creditId||(int)$credit->user_id!==(int)$l['service']->user_id||$credit->currency_code!=='USD'){continue;}
            if(Audit::used(hash('sha256',$d->id.':'.$identity))){continue;}
            $at=self::moved($op,$prefix);
            if(!$at||$at>$now){$alerts[]=ObligationAlerts::record($d,'credit_notice_overdue',$now->getTimestamp(),(int)$op->id);continue;}
            return ['identity'=>$identity,'template'=>'domains_domain_order_refunded','data'=>['domain'=>$d->domain,
                'action'=>match($op->action){'register'=>'registration','transfer'=>'transfer','renew'=>'renewal',default=>'domain request'},
                'amount'=>MoneyDisplay::notice(PricingRule::decimal($minor)),'domain_url'=>url('/domains/'.$d->id)]];
            }
        }
        return null;
    }
}
