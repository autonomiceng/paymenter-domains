<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
$fixtureReadyRegistration = true;
require __DIR__.'/Support/operation-fixture.php';
require __DIR__.'/Support/money-receipt.php';
require __DIR__.'/Support/reminder-mail.php';
use App\Models\{Credit,Gateway,Invoice,InvoiceTransaction,Role,Service};
use Illuminate\Support\Facades\{Auth,Crypt,DB,Mail};
use Paymenter\Extensions\Servers\Domains\Admin\Support\OperationActions;
use Paymenter\Extensions\Servers\Domains\Holding\Retention\HistoryRetention;
use Paymenter\Extensions\Servers\Domains\Mail\DomainNotice;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationTerminalProof;
use Paymenter\Extensions\Servers\Domains\Services\{AccountMoneyHolds,HoldingLocks,InvoiceMoney,MoneyDecisions,NativePresenter,OwnedDomains,PricingRule,Refunds,ReminderSchedules,Reminders,StaffOperationReview,StaffReviewRefused};
use Paymenter\Extensions\Servers\Domains\Money\Returns\{DisputeRecoveries,ReceiptReturns,ReceiptReversals,RefundPayment};

class ReleaseGateway extends MoneyReceiptGateway
{
    public static array $observations=[]; public static array $receipts=[];
    public static array $attempts=[]; public static bool $beforeSend=false;
    public function receiptLedger(Invoice $invoice): array
    {
        $rows=self::$observations[$invoice->id]??[];
        foreach(self::$returns as $key=>$r){
            $receipt=self::$receipts[$key]??null;
            if(!$receipt||$receipt['invoice_id']!==$invoice->id){continue;}
            $rows[]=[...$receipt,...$r,'allocation_key'=>$key,'return_key'=>$r['key']];
        }
        return $rows;
    }
    public function allocateReceiptReturn(Invoice $invoice,string $receipt,string $key,int $minor,?array $prepared=null): array
    {
        self::$attempts[]=[$key,$minor];
        self::$receipts[$key]=['invoice_id'=>$invoice->id,'user_id'=>$invoice->user_id,'currency'=>'USD','payment_intent_id'=>$receipt];
        if(self::$beforeSend){self::$beforeSend=false;throw new RuntimeException('Synthetic crash before gateway acceptance');}
        $result=parent::allocateReceiptReturn($invoice,$receipt,$key,$minor,$prepared);
        DB::afterCommit(static function()use($key):void{if(self::$returns[$key]['state']==='reserved'){self::$returns[$key]['refund_id']=null;}});
        return $result;
    }
    public function receiptReversalProjection(Invoice $invoice,string $receipt):array {return $this->receiptReversals($invoice,$receipt);}
    public function receiptReversals(Invoice $invoice,string $receipt): array
    {
        return array_map(fn($r)=>[...$r,'kind'=>'dispute','id'=>'synthetic_dispute','status'=>$r['state'],
            'credited_minor'=>0,'needs_review'=>false],array_values(array_filter(self::$observations[$invoice->id]??[],fn($r)=>$r['payment_intent_id']===$receipt)));
    }
}
class_alias(ReleaseGateway::class,'Paymenter\\Extensions\\Gateways\\Release\\Release');
$gateway=Gateway::create(['extension'=>'Release','name'=>'Offline release','type'=>'gateway','enabled'=>true]);
$staff=commerceUser();$staff->update(['role_id'=>Role::create(['name'=>'Release refunds','permissions'=>['admin.domains.view','admin.domains.manage','admin.invoices.update',StaffOperationReview::permission('release')]])->id]);
$refunds=new Refunds($clock);MoneyReceiptGateway::$lost=false;MoneyReceiptGateway::$outcome='refunded';
$balance=static fn()=>PricingRule::minor((string)(Credit::where('user_id',$user->id)->value('amount')??'0.00'));
$failures=[];
$check=static function(bool $ok,string $message)use(&$failures):void{if(!$ok){$failures[]=$message;echo 'RELEASE_FAIL '.$message."\n";}};
$equal=static fn($expected,$actual,string $message)=>$check($expected===$actual,$message);
$case=static function(string $name,Closure $run)use(&$failures):void{try{$run();}catch(Throwable $e){$failures[]=$name.': '.$e::class.' '.$e->getMessage();echo 'RELEASE_FAIL '.end($failures)."\n";}};
$make=static function(string $suffix,string $action='register')use($new,$gateway):Operation{
    $op=$new('release-'.$suffix.'-placeholder.com',true,true,$action);$op->update(['state'=>'held','safe_code'=>'staff_review']);
    DB::table('invoice_transactions')->where('invoice_id',$op->invoice_id)->update(['gateway_id'=>$gateway->id,'transaction_id'=>'synthetic_receipt_'.$op->id]);
    return $op;
};
$observe=static function(Operation $op,string $state,int $minor,?string $receipt=null):void{
    ReleaseGateway::$observations[$op->invoice_id]=[['invoice_id'=>$op->invoice_id,'user_id'=>$op->domain->user_id,'currency'=>'USD',
        'payment_intent_id'=>$receipt??'synthetic_receipt_'.$op->id,'allocation_key'=>'stripe:dispute:synthetic_'.$op->id,'state'=>$state,'amount_minor'=>$minor]];
};
$reserve=static function(Operation $op)use($refunds,$staff):array{
    MoneyReceiptGateway::$onStatus=static fn()=>throw new RuntimeException('Synthetic crash after plan');
    try{$refunds->refundHeld($staff,$op->id,'customer_cancelled');}catch(RuntimeException $e){if($e->getMessage()!=='Synthetic crash after plan'){throw $e;}}
    return $op->fresh()->funding['refund']['allocations'][0];
};

$makeTen=static function(string $suffix)use($make,$tlds,$prices):Operation{
    $tld=$tlds[0]->fresh();$saved=$tld->catalogue_intent;
    $intent=\Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::decode($saved);
    try{
        $rule=PricingRule::validate(['mode'=>'fixed','markup'=>'0','round_up'=>'none','fixed'=>['register'=>'10.00','renew'=>'10.00','transfer'=>'10.00']]);
        $tld->update(['catalogue_intent'=>\Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::json([...$intent,'pricing_rule'=>$rule])]);
        activeFixtureRepublish($prices,$tld->fresh());return $make($suffix);
    }finally{$tld->update(['catalogue_intent'=>$saved]);activeFixtureRepublish($prices,$tld->fresh());}
};
foreach(['credited','refunded'] as $outcome){$case('refund destination '.$outcome,function()use($outcome,$makeTen,$reserve,$refunds,$equal):void{
    $op=$makeTen('destination-'.$outcome);$a=$reserve($op);
    if($outcome==='credited'){MoneyReceiptGateway::credit(Invoice::findOrFail($op->invoice_id),$a['key']);}
    $refunds->creditRejected($op->id);$saved=$op->fresh();
    $equal(0,ReceiptReturns::outstanding($saved),'Destination is checked after the allocation completes');
    $equal($outcome==='credited'?'Credit added':'Refunded',ReceiptReturns::summary($saved)[0]??null,'The recorded outcome follows the completed allocation: '.$outcome);
});}
$case('same key resend',function()use($make,$refunds,$staff,$equal,$balance):void{
    $op=$make('resend');$before=$balance();ReleaseGateway::$beforeSend=true;
    try{$refunds->refundHeld($staff,$op->id,'customer_cancelled');}catch(RuntimeException){}
    $equal(false,isset($op->fresh()->funding['refund']),'A crash before the gateway reserves rolls the whole close back');
    $refunds->creditRejected($op->id);$a=$op->fresh()->funding['refund']['allocations'][0];
    $equal([[$a['key'],$a['amount_minor']],[$a['key'],$a['amount_minor']]],array_slice(ReleaseGateway::$attempts,-2),'Resend uses the same key and amount');
    $equal('refunded',$op->fresh()->funding['receipt_return_results'][$a['key']]['state'],'Resent allocation completes');
    $equal($before,$balance(),'Resend creates no local credit');
});
$case('saved reservation with no gateway row',function()use($make,$reserve,$refunds,$equal):void{
    $op=$make('retained-missing');$a=$reserve($op);unset(MoneyReceiptGateway::$returns[$a['key']]);$refunds->creditRejected($op->id);
    $equal('review',$op->fresh()->funding['receipt_return_results'][$a['key']]['state']??null,'A saved reservation the gateway no longer reports goes to review');
});
$case('each receipt result commits on its own',function()use($make,$refunds,$staff,$equal):void{
    $op=$make('per-result');$minor=PricingRule::minor($op->amount);$invoice=Invoice::findOrFail($op->invoice_id);
    DB::table('invoice_transactions')->where('invoice_id',$op->invoice_id)->update(['amount'=>PricingRule::decimal(intdiv($minor,2))]);
    InvoiceTransaction::create(['invoice_id'=>$invoice->id,'amount'=>PricingRule::decimal($minor-intdiv($minor,2)),'fee'=>'0.00','status'=>'succeeded',
        'gateway_id'=>InvoiceTransaction::where('invoice_id',$invoice->id)->first()->gateway_id,'transaction_id'=>'synthetic_second_'.$op->id]);
    MoneyReceiptGateway::$onStatus=static function():void{MoneyReceiptGateway::$onStatus=static fn()=>throw new RuntimeException('Synthetic next receipt failure');};
    try{$refunds->refundHeld($staff,$op->id,'customer_cancelled');}catch(RuntimeException){}
    $a=$op->fresh()->funding['refund']['allocations'];
    $equal(['refunded','reserved'],[$op->fresh()->funding['receipt_return_results'][$a[0]['key']]['state']??null,$op->fresh()->funding['receipt_return_results'][$a[1]['key']]['state']??null],'One receipt poll failure keeps the other result and its own reservation');
    $refunds->creditRejected($op->id);$equal(0,ReceiptReturns::outstanding($op->fresh()),'Retry finishes remaining receipt');
});
// Resume polls are money decisions on the order's invoice: contention retries once, then queues the order with no repair.
$busy=['armed'=>null,'fails'=>0,'tries'=>0];
Operation::updating(static function($row)use(&$busy):void{
    if($busy['armed']!==$row->id||!in_array('refunded',array_column($row->funding['receipt_return_results']??[],'state'),true)){return;}
    if(++$busy['tries']<=$busy['fails']){$cause=new PDOException('Synthetic deadlock');$cause->errorInfo=['40001',1213,'Synthetic'];throw new \Illuminate\Database\QueryException('sqlite','synthetic poll save',[],$cause);}$busy['armed']=null;
});
$invoiceReads=['on'=>false,'ids'=>[]];
\Illuminate\Support\Facades\Event::listen('eloquent.retrieved: '.Invoice::class,static function($invoice)use(&$invoiceReads):void{if($invoiceReads['on']){$invoiceReads['ids'][(int)$invoice->id]=true;}});
foreach([1,2] as $fails){$case('resume contention '.$fails,function()use($fails,$make,$reserve,$refunds,$equal,&$busy,&$invoiceReads):void{
    \Paymenter\Extensions\Servers\Domains\Services\MoneyWorkSchema::install();
    $op=$make('resume-busy-'.$fails);$a=$reserve($op);$sends=MoneyReceiptGateway::$sends;
    $work=static fn()=>DB::table('domains_money_work')->where('subject_id',$op->id)->get(['kind','revision'])->map(fn($r)=>(array)$r)->all();
    // The crash after the plan already opened a repair; a deferral leaves it exactly as it was, and the finished return resolves it.
    $repair=static fn()=>DB::table('domains_obligation_alerts')->where('operation_id',$op->id)->where('code','refund_repair')->get()->map(fn($r)=>(array)$r)->all();
    $repaired=static fn()=>DB::table('domains_obligation_alerts')->where('operation_id',$op->id)->where('code','refund_repair')->whereNull('resolved_at')->exists();$crashed=$repair();
    $busy=['armed'=>$op->id,'fails'=>$fails,'tries'=>0];$invoiceReads=['on'=>$fails===1,'ids'=>[]];
    try{$refunds->creditRejected($op->id);}finally{$busy['armed']=null;$invoiceReads['on']=false;}
    $equal(2,$busy['tries'],'The poll save is retried once after contention: '.$fails);
    if($fails===1){
        $equal(['refunded',$sends,[],false],[$op->fresh()->funding['receipt_return_results'][$a['key']]['state']??null,MoneyReceiptGateway::$sends,$work(),$repaired()],'One contention: the retry saves the answer and queues nothing');
        $equal([(int)$op->invoice_id],array_keys($invoiceReads['ids']),'Resume reads only the order invoice, not the owner\'s other invoices');
        return;
    }
    $equal(['reserved',$sends,[['kind'=>'refund_rejected','revision'=>1]],$crashed],[$op->fresh()->funding['receipt_return_results'][$a['key']]['state']??null,MoneyReceiptGateway::$sends,$work(),$repair()],
        'Two contentions: nothing new is saved, the order is queued under its kind and needs no repair');
    $refunds->creditRejected($op->id);
    $equal(['refunded',$sends,false],[$op->fresh()->funding['receipt_return_results'][$a['key']]['state']??null,MoneyReceiptGateway::$sends,$repaired()],'The queued resume saves the answer on its next run');
    DB::table('domains_money_work')->where('subject_id',$op->id)->delete();
});}
// A staff credit that defers in resume uses up its review, stays queued as automatic work and tells staff to try again.
$case('staff credit resume contention',function()use($make,$reserve,$refunds,$equal,$clock,&$busy):void{
    \Paymenter\Extensions\Servers\Domains\Services\MoneyWorkSchema::install();
    $op=$make('resume-busy-staff');$a=$reserve($op);$sends=MoneyReceiptGateway::$sends;
    $retry=commerceUser();$retry->update(['role_id'=>Role::create(['name'=>'Release staff retry','permissions'=>['admin.domains.view','admin.domains.manage','admin.invoices.update',StaffOperationReview::permission('credit')]])->id]);
    $review=new StaffOperationReview((int)$retry->id,$op->domain_id,$op->id,'credit',StaffOperationReview::ticket((int)$retry->id,$op->domain_id,$op->id,'credit',
        StaffOperationReview::stamp($op->fresh(),$op->domain->fresh()),$clock),'Reviewed current evidence',$clock);
    $busy=['armed'=>$op->id,'fails'=>2,'tries'=>0];$refused=null;
    try{$refunds->creditRejected($op->id,$review);}catch(StaffReviewRefused $e){$refused=$e->getMessage();}finally{$busy['armed']=null;}
    $work=DB::table('domains_money_work')->where('subject_id',$op->id)->pluck('kind')->all();
    $equal([MoneyDecisions::BUSY,'reserved',$sends,['refund_rejected']],[$refused,$op->fresh()->funding['receipt_return_results'][$a['key']]['state']??null,MoneyReceiptGateway::$sends,$work],
        'Two contentions on a staff credit: staff are told to try again, nothing new is saved and the order stays queued');
    $refunds->creditRejected($op->id);
    $equal(['refunded',$sends],[$op->fresh()->funding['receipt_return_results'][$a['key']]['state']??null,MoneyReceiptGateway::$sends],'The queued resume saves the answer on its next run');
    DB::table('domains_money_work')->where('subject_id',$op->id)->delete();
});
// AE owns the exact reservation and its unsent void; Domains only polls and settles it.
$pending=static function(Operation $op)use($reserve):array{MoneyReceiptGateway::$outcome='reserved';try{return $reserve($op);}finally{MoneyReceiptGateway::$outcome='refunded';}};
$void=static function(array $a):void{MoneyReceiptGateway::$returns[$a['key']]=[...MoneyReceiptGateway::$returns[$a['key']],'state'=>'void','refund_id'=>null,'sent_at'=>null];};
$poll=static fn(Operation $op)=>ReceiptReturns::resume((int)$op->id,$clock->now(),'refund_rejected');
$releaseHold=static fn(Operation $op)=>AccountMoneyHolds::release($staff,(int)DB::table('domains_obligation_alerts')->where('alert_key',DisputeRecoveries::key('account_money_hold','synthetic_'.$op->id))->value('id'));
$viewer=commerceUser();$viewer->update(['role_id'=>Role::create(['name'=>'Release viewer','permissions'=>['admin.domains.view']])->id]);
$offers=static function(Operation $op)use($viewer):bool{Auth::setUser($viewer);try{return OperationActions::relevant('credit',$op);}finally{Auth::forgetUser();}};
$locked=static fn(Operation $op,Closure $read)=>DB::transaction(fn()=>$read(HoldingLocks::take($op->domain,released:$op->domain->reservation_name===null)));
$notice=static fn(Operation $op)=>$locked($op,static function($l)use($clock){$alerts=[];return (new ReflectionMethod(Reminders::class,'refund'))->invokeArgs(null,[$l,$clock->now(),&$alerts]);});
$present=static fn(Operation $op)=>(new ReflectionMethod(NativePresenter::class,'outcomeMoney'))->invoke((new ReflectionClass(NativePresenter::class))->newInstanceWithoutConstructor(),[$op],Invoice::findOrFail($op->invoice_id));
$case('release atomicity and readers',function()use($make,$pending,$void,$poll,$balance,$equal,$check,$notice,$offers,$present):void{
    $op=$make('atomic');$a=$pending($op);$void($a);$before=$balance();$fail=true;
    Operation::updating(static function($row)use($op,&$fail):void{if($fail&&$row->id===$op->id&&in_array('released',array_column($row->funding['receipt_return_results']??[],'state'),true)){throw new DomainException('Synthetic released result failure');}});
    $refused=false;try{$poll($op);}catch(DomainException){$refused=true;}finally{$fail=false;}
    $check($refused,'Failed result save refuses release');$equal([$before,'reserved'],[$balance(),$op->fresh()->funding['receipt_return_results'][$a['key']]['state']],'Failed released result rolls credit back and retains reservation');
    $poll($op);$poll($op);$saved=$op->fresh();$funding=$saved->funding;
    $equal($before+$a['amount_minor'],$balance(),'Atomic release retry pays once');
    $equal('$'.PricingRule::decimal($a['amount_minor']),$notice($saved)['data']['amount']??null,'Full release notice gives its actual credit');
    foreach(['zero'=>0,'invalid'=>$a['amount_minor']+1] as $mode=>$minor){
        $f=$funding;$f['receipt_return_results'][$a['key']]['credit_minor']=$minor;if(!$minor){$f['receipt_return_results'][$a['key']]['credit_id']=null;}
        $write=static fn($f)=>DB::table('domains_operations')->where('id',$op->id)->update(['funding'=>Crypt::encryptString(json_encode($f,JSON_THROW_ON_ERROR))]);
        $write($f);try{$saved=$op->fresh();$equal(null,$notice($saved),'No notice for '.$mode.' released evidence');
            if($minor){$equal(false,OwnedDomains::order($saved->domain,$saved,Invoice::findOrFail($op->invoice_id))['returned']??null,'Invalid released order stays under review');
                $equal(['pending',null],$present($saved),'Invalid released presenter stays pending');
                $equal(ReceiptReturns::REVIEW,ReceiptReturns::summary($saved),'Invalid released summary stays under review');
                $equal(false,ReceiptReturns::settled($saved),'Invalid released evidence is not settled');
                $equal(false,$offers($saved),'Invalid released evidence offers no retry');}
        }finally{$write($funding);}
    }
});
$mails=static fn(Operation $op)=>Mail::queued(DomainNotice::class)->filter(fn($mail)=>($mail->data['domain']??null)===$op->domain->domain)->map(fn($mail)=>$mail->data['amount'])->values()->all();
foreach(['delivered','retained','removed','sequential','released-removed'] as $mode){$case('notices '.$mode,function()use($mode,$makeTen,$pending,$void,$poll,$observe,$releaseHold,$refunds,$equal,$balance,$clock,$bindings,$mails,$offers):void{
    $op=$makeTen('notice-'.$mode);$before=$balance();$sequential=in_array($mode,['sequential','released-removed'],true);$row=InvoiceTransaction::where('invoice_id',$op->invoice_id)->sole();$row->update(['amount'=>$sequential?'2.00':'9.00']);
    $second=InvoiceTransaction::create(['invoice_id'=>$op->invoice_id,'amount'=>$sequential?'8.00':'1.00','fee'=>'0.00','status'=>'succeeded','gateway_id'=>$row->gateway_id,'transaction_id'=>'synthetic_second_'.$op->id]);
    if(!$sequential){$observe($op,'won',100,$second->transaction_id);}
    $first=$pending($op);$allocations=$op->fresh()->funding['refund']['allocations'];ReminderSchedules::enroll($op->server_id);$reminders=new Reminders($clock,$bindings);
    $equal($before+($sequential?0:100),$balance(),'Only the bridge is credited before release');
    if($mode!=='removed'){$equal(!$sequential,$reminders->remind($op->domain_id),'Only a committed bridge sends an initial notice');$equal($sequential?[]:['$1.00'],$mails($op),'Bridge notice gives only its dollar');}
    if($mode==='retained'){HistoryRetention::sweep('reminders',$clock->now()->modify('+14 months')->getTimestamp());
        $equal([0,true],[DB::table('domains_reminder_deliveries')->where('domain_id',$op->domain_id)->count(),HistoryRetention::replayed('reminder',hash('sha256',$op->domain_id.':refund:'.$op->id))],'Retained bridge identity survives removal of active delivery');}
    if($mode==='removed'){$observe($op,'lost',100,$second->transaction_id);$void($first);$poll($op);$equal($before,$balance(),'Bridge removal precedes the released credit');$releaseHold($op);$equal(true,$reminders->remind($op->domain_id),'Recovery notice precedes surviving refund notice');}
    foreach($allocations as $i=>$a){$void($a);$poll($op);
        $equal($a['amount_minor'],$op->fresh()->funding['receipt_return_results'][$a['key']]['credit_minor']??null,'Each release commits its own credit');
        if($sequential&&$i===0){$equal(true,$offers($op->fresh()),'Readable unfinished return offers retry');}
        if($mode==='released-removed'&&$i===0){$observe($op,'lost',200,$a['receipt']);DB::transaction(fn()=>InvoiceMoney::load(HoldingLocks::take($op->domain,released:$op->domain->reservation_name===null),$op->invoice_id));$releaseHold($op);
            $equal(true,$reminders->remind($op->domain_id),'Removed release has a recovery notice');$equal(false,$reminders->remind($op->domain_id),'Removed release has no credit notice');continue;}
        $equal(true,$reminders->remind($op->domain_id),'Each released allocation gets a separate notice');
        $equal(false,$reminders->remind($op->domain_id),'Each released credit is notified once');}
    $refunds->creditRejected($op->id);$refunds->creditRejected($op->id);
    $equal(false,(new Reminders($clock,$bindings))->remind($op->domain_id),'Retries and restart never repeat release notices');
    $equal($sequential?($mode==='released-removed'?['$8.00']:['$2.00','$8.00']):($mode==='removed'?['$9.00']:['$1.00','$9.00']),$mails($op),'Notices give individual surviving credited amounts');
    $equal($before+match($mode){'removed'=>900,'released-removed'=>800,default=>1000},$balance(),'Release retries preserve the exact credited total');
});}
$prefix=['on'=>false,'takes'=>0,'begins'=>0];
DB::listen(static function($q)use(&$prefix):void{if($prefix['on']&&preg_match('/from "users" where "users"\."id" in \(.*\) order by "id" asc/',$q->sql)){$prefix['takes']++;}});
\Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\TransactionBeginning::class,static function()use(&$prefix):void{if($prefix['on']){$prefix['begins']++;}});
$case('released receipt coverage',function()use($make,$pending,$void,$poll,$observe,$releaseHold,$equal,$check,$balance,$present,$locked,&$prefix):void{
    $op=$make('coverage');$a=$pending($op);$before=$balance();$sends=MoneyReceiptGateway::$sends;$minor=$a['amount_minor']-100;
    $observe($op,'lost',100);$void($a);$poll($op);$releaseHold($op);
    $prefix['on']=true;try{$poll($op);}finally{$prefix['on']=false;}$saved=$op->fresh();$r=$saved->funding['receipt_return_results'][$a['key']];
    $equal($prefix['begins'],$prefix['takes'],'Each release transaction takes the holding locks once');
    $equal(['released',$minor,$before+$minor,$sends],[$r['state'],$r['credit_minor'],$balance(),MoneyReceiptGateway::$sends],'Release pays only the remaining share without a new card return');
    $equal([0,[]],[ReceiptReturns::outstanding($saved),ReceiptReturns::reversals($saved,InvoiceTransaction::where('invoice_id',$op->invoice_id)->get())],'Release is terminal without a native reversal');
    $equal('Credit added',ReceiptReturns::summary($saved)[0]??null,'Summary identifies released account credit');
    $equal([$a['transaction_id']=>$minor],RefundPayment::lateCredited($saved),'Coverage excludes lost amount');
    $equal($minor,ReceiptReversals::forInvoice(Invoice::findOrFail($op->invoice_id))[0]['domains_credited_minor'],'Staff reversal attributes actual credit to its receipt');
    $equal(null,OperationActions::refundPending($saved,'guard_refused'),'Finished release offers no retry');
    $equal(['pending','$'.PricingRule::decimal($minor)],$present($saved),'Presenter uses actual partial coverage');
    $refused=false;try{$saved->update(['funding'=>[...$saved->funding,'receipt_return_results'=>[$a['key']=>[...$r,'credit_minor'=>0]]]]);}catch(DomainException){$refused=true;}
    $check($refused,'Released credit cannot be edited');$poll($op);$poll($op);$equal($before+$minor,$balance(),'Release replay adds no credit');
    $equal(0,$locked($op,fn($l)=>InvoiceMoney::held(InvoiceMoney::load($l,$op->invoice_id))),'Projection counts released credit once');
});
foreach(['register'=>$make('zero-register'),'transfer'=>$make('zero-transfer','transfer')] as $action=>$op){$case('zero held '.$action,function()use($op,$action,$observe,$refunds,$equal,$balance,$claims):void{
    OperationTerminalProof::encode($claims, $op->id);
    $observe($op,'lost',PricingRule::minor($op->amount));$before=$balance();$refunds->creditRejected($op->id);
    $equal($action==='transfer'?'transfer_rejected':'registration_rejected',$op->domain->fresh()->status,'Zero-held rejection closes its domain');
    $equal('cancelled',Service::findOrFail($op->service_id)->status,'Zero-held rejection cancels its native service');
    $equal(false,isset($op->fresh()->funding['refund']),'Zero-held rejection writes no refund plan');$equal($before,$balance(),'Zero-held closure writes no credit');
});}
expect($failures===[],'Release regressions: '.json_encode($failures,JSON_THROW_ON_ERROR));
echo "Refund destination, resend, receipt isolation, resume contention and zero-held closure passed\n";$nativeSuccessful=true;
