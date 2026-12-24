<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. A lost transfer reply through the worker's own check, with synthetic transports only.
declare(strict_types=1);
$fixtureTransferRegistrars=['enom'];
require __DIR__.'/Support/transfer-completion-enom-fixture.php';
require_once __DIR__.'/Support/stored-waits.php';
require_once __DIR__.'/Support/attempt-phase.php';
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\HistoryAcceptances;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\HistoryAcceptance;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\{OperationReconciliation, RegistrarAnswers};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\AcquisitionAttempt;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{StaffOperationReview, StaffOperations, StaffReviewHistory};
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferRejections;
// Enom's clock has no zone. It runs seven hours behind ours here.
$enomTime=static fn(int $afterSend):string=>$now->modify('-7 hours')->modify($afterSend.' seconds')->format('n/j/Y g:i:s A');
$row=static fn(int $afterSend,string $id='7001',string $login='Account-Enom',?string $date=null):string=>'<TransferOrder><transferorderid>'.$id.'</transferorderid><loginid>'.$login.'</loginid><orderdate>'
    .($date??$enomTime($afterSend)).'</orderdate><orderstatus>Processing</orderstatus><statusid>4</statusid></TransferOrder>';
$show=static function(array $rows,?int $count=null)use($observe,$enomTime,$clock,$now):void {
    $observe->list=static fn():string=>implode('',$rows).'<ordercount>'.($count??count($rows)).'</ordercount><RequestDateTime>'.$enomTime($clock->now()->getTimestamp()-$now->getTimestamp()).'</RequestDateTime>';
};
$observe->charge='7.00';
$number=static fn($op)=>$op->fresh()->acquisitionAttempt()->reply()['evidence']['evidence']['transferReference']??null;
// An order whose reply will be lost, ready to send. $atSeal runs once it is sealed and before it leaves.
$ready=static function(string $name)use($enomTime,$newTransfer,$makeTransfer,&$binding,$clock,$now,$state,$observe){
    DB::table('domains_read_budgets')->delete();$clock->instant=$now;$state->mode='lost';
    $op=$newTransfer(placeholderComFixtureName($name));$makeTransfer();
    HistoryAcceptances::save(new HistoryAcceptance($binding,'America/Los_Angeles',0,86400,'enom_transfer_v1'));
    $observe->name=$op->domain->domain;$observe->fault='pending';$observe->unowned=true;$observe->calls=[];$observe->orderHead='<OrderTypeID>1</OrderTypeID><OrderDate>'.$enomTime(1).'</OrderDate>';return $op;
};
$send=static function($op,\Closure $atSeal)use(&$engine,$state){
    $phase=AttemptPhase::arm((int)$op->id,AcquisitionAttempt::key('transfer'),'seal',$atSeal);$r=$engine->execute($op->id);$state->mode='';$phase->fired('Sealed and not yet sent');return $r;
};
$lose=static function(string $name,?\Closure $atSeal=null)use($ready,$send,$clock,$now,$number){
    $r=$send($ready($name),$atSeal??static fn()=>null);same(['uncertain',null],[$r->state,$number($r)],'The reply and its number are lost');
    $clock->instant=$now->modify('+6 minutes');return $r;
};
$next=static function($op)use($clock):void { $clock->instant=new DateTimeImmutable('@'.$op->fresh()->policy['reconciliation']['next_at']); };
$op=$lose('lost-reply-placeholder.com');$sends=$state->calls;$saved=static fn(string $kind)=>array_values(array_filter(retainedLedger((int)$op->id)['evidence'],static fn(array $row)=>$row['kind']===$kind));$original=$saved('reply');
$show([]);$r=$reconcile->run($op->id);
same([['TP_GetOrdersByDomain'],'uncertain','transfer_status_unavailable',true,null],[$observe->calls,$r->state,$r->policy['reconciliation']['reason'],$r->policy['reconciliation']['staff_alert'],$number($r)],'No order yet changes nothing and asks nothing else');
$next($op);$observe->calls=[];$show([$row(-86400,'6001'),$row(1)]);$r=$reconcile->run($op->id);
same(['7001','transfer_pending',false],[$number($r),$r->policy['reconciliation']['reason'],$r->policy['reconciliation']['staff_alert']],'The one order made at our send is ours; an older one for the name is not');
same(['TP_GetOrdersByDomain','TP_GetOrder'],array_values(array_filter($observe->calls,static fn($call)=>str_starts_with($call,'TP_'))),'The found order is confirmed by one read of its own');
same([1,$original,1],[count($original),$saved('reply'),count($saved('found_reply'))],'The unknown reply stays as recorded beside the found one');
$next($op);$observe->calls=[];$observe->fault='';$observe->unowned=false;$r=$reconcile->run($op->id);
expect(!in_array('TP_GetOrdersByDomain',$observe->calls,true),'A known number is never looked up again');
same(['succeeded','active','2028-01-01'],[$r->state,$r->domain->status,$r->domain->provider_expires_at?->format('Y-m-d')],'The found transfer completes like any other');
same($sends,$state->calls,'Nothing is sent again');
// One check can find and complete an order that already finished.
$op=$lose('lost-finished-placeholder.com');$show([$row(1)]);$observe->fault='';$observe->unowned=false;
same('succeeded',$reconcile->run($op->id)->state,'A finished order found late completes in the same check');
// A found order that failed takes the same staff answer as one whose number we had.
$op=$lose('lost-rejected-placeholder.com');$show([$row(1)]);$observe->fault='reject';$r=$reconcile->run($op->id);
same(['7001','rejected',true],[$number($r),$r->policy['reconciliation']['transfer_status'],TransferRejections::eligible($r)],'A found failed order can take the staff answer');
$stranger=clone $r;$stranger->registrar_key='other';
same(false,TransferRejections::eligible($stranger),'An unknown registrar takes no staff answer');
$held=$op;
$cases=['two orders'=>[$row(1),$row(12,'7002')],'too early'=>[$row(-6)],'too late'=>[$row(31)],'another login'=>[$row(1,login:'someone-else')],'no login'=>[$row(1,login:'')],
    'unreadable date'=>[$row(1,date:'2026-10-18 05:00:01')],'impossible date'=>[$row(1,date:'13/45/2026 5:00:01 AM')],'unreadable older date'=>[$row(1),$row(0,'6001',date:'')],'bad number'=>[$row(1,'0')]];
foreach([...$cases,'wrong count'=>[$row(1)],'order of another date'=>[$row(2)],'unreadable list'=>[],'held by another request'=>[$row(1)],'changed while asking'=>[$row(1)],'read too late'=>[$row(1)],'staff acted first'=>[$row(1)]] as $case=>$rows){
    $op=$lose('lost-'.str_replace(' ','-',$case).'-placeholder.com');$show($rows,$case==='wrong count'?2:null);
    if($case==='unreadable list'){$observe->list=static fn():string=>'<ordercount/>';}
    if($case==='held by another request'){$heldName=$held->domain->domain;DB::table('domains_domains')->where('id',$held->domain_id)->update(['domain'=>$op->domain->domain]);}
    if($case==='changed while asking'){$observe->during=static function()use($op):void{$op->fresh()->updateQuietly(['safe_code'=>'transfer_needs_action']);};}
    if($case==='staff acted first'){$observe->during=static function()use($op,$clock,$reconcile):void{$clock->instant=$op->fresh()->acquisitionAttemptFacts()->readUntil;$reconcile->resume($op->id,'provider_facts_updated');};}
    if($case==='read too late'){$observe->during=static function()use($op,$clock):void{$clock->instant=$op->fresh()->acquisitionAttemptFacts()->readUntil;};}
    $sends=$state->calls;$r=$reconcile->run($op->id);
    same([null,'uncertain',null,$sends],[$number($r),$r->state,$r->acquisitionTerminalProof()?:null,$state->calls],'Nothing is saved, sent or closed: '.$case);
    if(!in_array($case,['changed while asking','read too late','staff acted first'],true)){same(['transfer_status_unavailable',true],[$r->policy['reconciliation']['reason'],$r->policy['reconciliation']['staff_alert']],'Staff keep the usual alert: '.$case);}
    if($case==='held by another request'){DB::table('domains_domains')->where('id',$held->domain_id)->update(['domain'=>$heldName]);}
}
foreach(['1','30','-5'] as $edge){$op=$lose('lost-edge'.$edge.'-placeholder.com');$show([$row((int)$edge)]);$observe->orderHead='<OrderTypeID>1</OrderTypeID><OrderDate>'.$enomTime((int)$edge).'</OrderDate>';same('7001',$number($reconcile->run($op->id)),'Inside the send window: '.$edge);}
$op=$lose('lost-type-placeholder.com');$show([$row(1)]);$observe->orderHead='<OrderTypeID>3</OrderTypeID><OrderDate>'.$enomTime(1).'</OrderDate>';
same(null,$number($reconcile->run($op->id)),'Another order type is not ours');
// An order made by hand 12 seconds before our send. Enom stamps its list at once, but the answer takes 8 seconds.
$op=$lose('lost-slow-placeholder.com');$show([$row(-12)]);$list=$observe->list;
$observe->list=static function()use($list,$clock):string{$body=$list();$clock->instant=$clock->instant->modify('+8 seconds');return $body;};$observe->orderHead='<OrderTypeID>1</OrderTypeID><OrderDate>'.$enomTime(-12).'</OrderDate>';
same(null,$number($reconcile->run($op->id)),'A slow lookup cannot move an earlier order into the send window');
// The window follows the send. Here it left 20 seconds after the seal.
$op=$lose('lost-late-send-placeholder.com',static function()use($clock,$now):void{$clock->instant=$now->modify('+20 seconds');});
$show([$row(10)]);$observe->orderHead='<OrderTypeID>1</OrderTypeID><OrderDate>'.$enomTime(10).'</OrderDate>';
same(null,$number($reconcile->run($op->id)),'An order between the seal and the send is not ours');
same($now->getTimestamp()+20,StaffReviewHistory::sentAt($op->fresh())?->getTimestamp(),'History says when it left, as Enom does');
// The worker stalls after the seal, and the check comes before the send.
$op=$ready('lost-never-left-placeholder.com');$show([$row(1)]);$r=null;
$send($op,static function()use(&$r,$op,$reconcile,$clock,$now):void{$clock->instant=$now->modify('+6 minutes');$r=$reconcile->run($op->id);});
same(['transfer_status_unavailable',null,false],[$r->policy['reconciliation']['reason']??null,$number($r),in_array('TP_GetOrdersByDomain',$observe->calls,true)],'A sealed transfer that never left is not looked up');
// What the finding check saw counts like any other check's status.
$fields=static fn($r)=>array_keys(array_diff_key(RegistrarAnswers::results($r,$r->acquisitionAttemptFacts(),false)['transfer_rejected']??[],['match'=>true]));$asked=[];
foreach(['known','lost'] as $kind){
    $name='pending-then-cancelled-'.$kind.'-placeholder.com';$op=$kind==='known'?$prepare(placeholderComFixtureName($name)):$lose($name);$show([$row(1)]);
    $observe->fault='pending';$observe->unowned=true;$r=$reconcile->run($op->id);same('transfer_pending',$r->policy['reconciliation']['reason'],'Pending first: '.$kind);
    $next($op);$observe->fault='reject';$r=$reconcile->run($op->id);same('rejected',$r->policy['reconciliation']['transfer_status'],'Cancelled next: '.$kind);$asked[$kind]=$fields($r);
}
expect(in_array('case_reference',$asked['known'],true),'A known pending transfer asks staff for the case');same($asked['known'],$asked['lost'],'A found one asks for the same');
$op=$lose('completed-then-rejected-placeholder.com');$show([$row(1)]);$observe->fault='';$r=$reconcile->run($op->id);
same(['7001','uncertain',true],[$number($r),$r->state,$r->acquisitionAttemptFacts()->purchaseEvidence->transferSeenCompleted],'Completed counts at once while ownership is unproved');
same([],$fields($r),'A completed order takes no rejection');
// Staff's own check finds it, and History shows that check.
require_once __DIR__.'/Support/staff-panel.php';
$op=$lose('lost-staff-check-placeholder.com');$show([]);$first=$reconcile->run($op->id)->policy['status_check'];$next($op);$show([$row(1)]);
$staff=staffUser(['admin.domains.view','admin.domains.operations.recheck']);app()->instance(OperationReconciliation::class,$reconcile);$op=$op->fresh();
(new StaffOperations($clock))->run($staff,$op->domain_id,$op->id,'recheck',StaffOperationReview::ticket($staff->id,$op->domain_id,$op->id,'recheck',StaffOperationReview::stamp($op,$op->domain),$clock),'Check the lost transfer');
$entry=$op->fresh()->policy['staff_actions'];$entry=end($entry);
same(['7001','read_finished','checked',$clock->now()->getTimestamp()],[$number($op),$entry['phase'],$entry['check']['outcome']??null,$entry['check']['at']??null],'History keeps the result of the check that found it');
expect($first['at']!==$entry['check']['at'],'The earlier check is not the one shown');
$nativeSuccessful=true;
