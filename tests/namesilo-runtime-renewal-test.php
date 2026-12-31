<?php
// Synthetic installed renewal engine to physical send boundary.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;
require __DIR__.'/native-app.php';
require_once __DIR__.'/Support/renewal-attempts.php';
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer;
use Illuminate\Support\Facades\{Cache,Queue};
use Paymenter\Extensions\Servers\Domains\Data\{Environment,CostUnit};
use Paymenter\Extensions\Servers\Domains\Catalogue\{Context,Cost,FeedObserved,Query};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\HolderPricing;
use Paymenter\Extensions\Servers\Domains\Installation\Installation;
use Paymenter\Extensions\Servers\Domains\Money\Returns\RefundProof;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, CallReservations, WriteFeatures};
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeDomainGuard;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalRetries;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAuthority;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\{DomainBilling, RenewalAcceptance};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RenewalWriter;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\{RenewalAdmission, RenewalCompletion, RenewalExecution};
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
expect(method_exists(RenewalWriter::class,'useReservation'),'Renewal writer needs an exact pre-seal reservation seam');
(new Installation)->install();$installedFixture=true;$fixtureEnvironment=Environment::Live;config(['app.url'=>'https://billing.example.com']);
require __DIR__.'/Support/namesilo-no-id-registered.php';
require __DIR__.'/Support/namesilo-write-wire.php';
// Renewal invoices need this account's saved Renewals choice, as on a real Live site.
$rb=new AccountBindings($registry);$authority=new RenewalAuthority($rb,$clock,offers: $GLOBALS['caps']??null);
$guard=new NativeDomainGuard(new HolderPricing(),$clock);$guard->boot();Queue::fake();
$billing=new DomainBilling($bindings,$guard,$clock,catalogue: $GLOBALS['caps']??null);$holding=$result->domain->fresh();
$accepted=new RenewalAcceptance($binding,true,true,25);$features=new WriteFeatures(renewal:true);
$engine=new RenewalExecution($rb,$authority,new RenewalAdmission($authority,$rb,$accepted,$clock),$accepted,$features,$clock);
$transport=nsWriteTransport($binding,$clock);
$writer=new RenewalWriter($binding,$features,$accepted,fn()=>$engine,$transport->exchange());$writer->useReservation($transport->reservation);
commerceReject(fn()=>$writer->useReservation($transport->reservation));
fixtureRules($holding->service->product->server, ['early_renewal'=>true]);
$observeTerms=static function()use($clock,$binding,$ports):void {
    activeCommerceFacts($clock->now(),$clock->now()->modify('+30 days'),$ports);
    $q=new Query($binding,['com'],'renew');
    $ports->apply(new FeedObserved($binding,'com',[new Cost('renew',1,true,'8.9500',CostUnit::TermTotal,'synthetic',$clock->now(),$clock->now()->modify('+30 days')),
        new Cost('renew',2,true,'17.9000',CostUnit::TermTotal,'namesilo_account_term',$clock->now(),$clock->now()->modify('+30 days'))]),$ports->readOffers($q,Context::Staff)[0]->revision);
    same('8.9500',$ports->loadBatch([$q],Context::Holder)[0][0]->costPrice($clock->now())->wholesale,'Physical renewal starts from current normalized annual cost');
};
$mode='success';$GLOBALS['nsReply']=static function($cmd,$p)use(&$mode,&$years):string {
    same('renewDomain',$cmd,'Renewal owns one named mutation');same(['domain'=>'native-history-placeholder.com','years'=>(string)$years,'auto_renew'=>'0'],$p,'Exact balance-funded term');
    if($mode==='lost'){throw new \RuntimeException('Synthetic reply loss');}
    return json_encode(['request'=>['operation'=>$cmd],'reply'=>['code'=>300,'detail'=>'synthetic','domain'=>$p['domain'],'order_amount'=>'17.90']]);
};
for($cycle=0;$cycle<2;$cycle++){
    $years=$cycle===0?2:1;$year=2027+2*$cycle;$clock->instant=new \DateTimeImmutable($year.'-09-27T12:00:00Z');$observeTerms();
    $bill=$billing->invoice($holding->id,$user,$years);$op=Operation::where('invoice_id',$bill->id)->sole();\App\Helpers\ExtensionHelper::addPayment($bill,null,$op->amount);
    $clock->instant=new \DateTimeImmutable($year.'-10-16T12:00:00Z');$observeTerms();$GLOBALS['nsOperation']=$op->id;Cache::flush();
    foreach(['server_id','account_fingerprint'] as $field){
        $foreign=clone $op;$foreign->$field=$field==='server_id'?$op->server_id+1:str_repeat('a',64);$entered=false;
        commerceReject(fn()=>$writer->withinReservation($foreign,static function()use(&$entered){$entered=true;}));same(false,$entered,'Foreign renewal '.$field.' cannot enter reservation');
    }
    if($cycle===0){$row=config($GLOBALS['nsAccountKey']);$today=$clock->instant;
        // A renewal over the daily spend limit is tried again at its saved times, and staff are alerted once a full day of tries has failed.
        config([$GLOBALS['nsAccountKey']=>['daily_spend_limit_usd'=>'17.89']+$row]);$clock->instant=$first=new \DateTimeImmutable($year.'-09-28T12:00:00Z');$stops=[];
        $review=static fn(Operation $op):string=>ObligationAlerts::review($op,$op->domain->operations()->get(),$op->domain,$clock->now()->getTimestamp());
        for($try=1;$try<=9;$try++){
            $observeTerms();Cache::flush();$before=nsUsage($binding);$limited=$engine->run($op->id,$writer)->fresh();
            $stops[]=[$limited->state,$limited->safe_code,renewalAttempt($limited),nsUsage($binding)['spend_micros']-$before['spend_micros'],RenewalRetries::readDue($limited,$clock->now()),$review($limited)];
            if($try<9){$clock->instant=new \DateTimeImmutable($limited->policy['renewal_execution']['eligible_at']??'@'.$clock->now()->modify('+15 minutes')->getTimestamp());}
        }
        $stop=['queued','renewal_rate_limited',null,0,false];same([...array_fill(0,8,[...$stop,ObligationAlerts::CLEAR]),[...$stop,ObligationAlerts::ACTIVE]],$stops,'Every try over the spend limit stays queued and paced, and the ninth alerts staff');
        same(92700,$clock->now()->getTimestamp()-$first->getTimestamp(),'Staff are alerted 25 hours and 45 minutes after the first stop');expect(!in_array('renewDomain',$GLOBALS['nsPhysical'],true),'No refused physical purchase');config([$GLOBALS['nsAccountKey']=>$row]);
        // The same daily counter can stop either the first read or the final reservation.
        $calls = new CallReservations(new NameSiloLiveReservationPolicy);
        foreach (['preflight' => '-2 days', 'reservation' => '-1 day'] as $phase => $offset) {
            $clock->instant = $today->modify($offset);
            $observeTerms();
            Cache::flush();
            $calls->reserve($binding, CallConsumer::Staff);
            config([$GLOBALS['nsAccountKey'] => ['daily_call_cap' => nsUsage($binding)['used']] + $row]);
            if ($phase === 'preflight') { $wire->during = static fn () => $calls->reserve($binding, CallConsumer::Renewal); }
            $limited = $engine->run($op->id, $writer);
            config([$GLOBALS['nsAccountKey'] => $row]);
            same(['queued', 'renewal_rate_limited', null, false], [$limited->state, $limited->safe_code,
                renewalAttempt($limited), RenewalRetries::readDue($limited, $clock->now())],
                'The daily call cap keeps the unsent renewal on its timetable at '.$phase);
        }
        $clock->instant=$today;$observeTerms();Cache::flush();same(true,RenewalRetries::readDue($limited,$today),'It is tried again after the limit resets');
        // The site list no longer names the account.
        $before=nsUsage($binding);config([$GLOBALS['nsAccountKey']=>null]);$result=$engine->run($op->id,$writer);config([$GLOBALS['nsAccountKey']=>$row]);
        expect(renewalAttempt($result)===null,'Off refuses before the renewal seal');same($before['spend_micros'],nsUsage($binding)['spend_micros'],'No refused purchase spend');
        expect(!in_array('renewDomain',$GLOBALS['nsPhysical'],true),'No refused physical purchase');Cache::flush();
    }
    $mode=$cycle===0?'success':'unsent';
    config(['domains.provider_send_guard'=>static function()use(&$mode):void {
        if($mode==='unsent'&&renewalAttempt(Operation::findOrFail($GLOBALS['nsOperation']))!==null){throw new \RuntimeException('Synthetic local refusal');}
    }]);
    $money=$nativeMoney();$before=nsUsage($binding);$result=$engine->run($op->id,$writer);
    same($money,$nativeMoney(),'Renewal execution preserves native finance and jobs');same($before['spend_micros']+($mode==='success'?$years*8950000:0),nsUsage($binding)['spend_micros'],'A sent renewal keeps its reservation and a local refusal returns it');
    same($cycle===0?'pending':'held',$result->state,'Renewal accepted or strictly unsent');if($cycle===0){same(ObligationAlerts::CLEAR,$review($result->fresh()),'Sending the renewal clears its alert');}
    $sent=$GLOBALS['nsPhysical'];$engine->run($op->id,$writer);same($sent,$GLOBALS['nsPhysical'],'Original sealed renewal never replays');
    if($cycle===0){same(1,count(array_keys($sent,'renewDomain',true)),'The renewal the limit stopped is sent once');
        $wire->historyYears='2';$wire->historyTotal='17.90';$wire->historyId='902';$wire->expiry='2029-10-18';$wire->historyAction='renewal';$wire->historyDate=$clock->now()->setTimezone(new \DateTimeZone('America/Los_Angeles'))->modify('+1 second')->format('Y-m-d H:i:s');
        \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\HistoryAcceptances::save(new \Paymenter\Extensions\Servers\Domains\Registrars\Contract\HistoryAcceptance($binding,'America/Los_Angeles',0,86400,'namesilo_renewal_v1'));
        $clock->instant=$clock->now()->modify('+301 seconds');$saved=$op->fresh()->only(['policy','safe_code']);$limited=[];
        foreach([new \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomSendRefused('over_limit'),new \Paymenter\Extensions\Servers\Domains\Registrars\Contract\CallRefused(1000)] as $refusal){
            $op->fresh()->update($saved);$wire->during=$refuse=static function()use($wire,$refusal,&$refuse):never {$wire->during=$refuse;throw $refusal;};$capped=(new RenewalCompletion($rb,$clock))->run($op->id);$check=$capped->policy['status_check'];
            $limited[]=[$capped->state,$capped->safe_code,$capped->policy['renewal_polls']??0,$check['outcome'],$check['reason'],$check['next_at']];
        }
        same(['pending',$saved['safe_code'],0,'deferred','send_limit'],array_slice($limited[0],0,5),'A used-up daily limit defers the renewal check and spends no read');
        same($limited[0],$limited[1],'A NameSilo renewal check reports its used-up daily limit as Enom does');
        $op->fresh()->update($saved);$wire->during=null;
        same('succeeded',(new RenewalCompletion($rb,$clock))->run($op->id)->state,'Fresh owned expiry and unique history complete renewal');
    }else{
        same('renewal_definitely_unsent',$result->safe_code,'Local unconsumed grant yields strict unsent result');RefundProof::requireUnsent($result,$holding->fresh());
    }
}
config(['domains.provider_send_guard'=>null]);$mode='lost';$clock->instant=$clock->now()->modify('+901 seconds');Cache::flush();
app()->instance(AccountBindings::class,$rb);
$retry=RenewalRetries::recover($result->id,$clock);same([$result->id,'queued'],[$retry->id,$retry->state],'Existing unsent policy queues a separately sealed attempt on the same request');
$GLOBALS['nsOperation']=$retry->id;$money=$nativeMoney();$before=nsUsage($binding);$lost=$engine->run($retry->id,$writer);same('uncertain',$lost->state,'Consumed lost reply remains uncertain: '.$lost->state.':'.$lost->safe_code);
same($before['spend_micros']+8950000,nsUsage($binding)['spend_micros'],'The retry reserves the fresh funded amount once when it sends');
commerceReject(fn()=>RefundProof::requireUnsent($retry->fresh(),$holding->fresh()));
$sent=$GLOBALS['nsPhysical'];$engine->run($retry->id,$writer);same($sent,$GLOBALS['nsPhysical'],'Lost response has no replay');same($money,$nativeMoney(),'Lost response does not refund or alter invoices');
echo "Dormant admitted renewal reservation, strict unsent replacement and lost-response retention passed.\n";$nativeSuccessful=true;
