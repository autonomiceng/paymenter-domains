<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// A domain change that fails, or that its first registrar reads leave unconfirmed, puts one notice in the staff bell that links to
// the request. Later reads of the same request do not notify again, and staff who can't open requests get none.
$fixtureRegistrars=['enom'];
require __DIR__.'/Support/management.php';
require __DIR__.'/Support/staff-panel.php';
require __DIR__.'/Support/staff-alerts.php';
use App\Models\Notification as NativeNotification;
use Illuminate\Support\Facades\Cache;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarCheck;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{StaffOperationReview, StaffOperations};
staffPanel();staffAlertFixture();
$viewer=staffUser([Staff::VIEW]);$blind=staffUser(['admin.domains.dns.view']);
$link=static fn($op)=>route('filament.admin.resources.registrar-requests.view',['record'=>$op->id]);
$notices=static fn($user,$op)=>NativeNotification::where('user_id',$user->id)->where('url',$link($op))->get()->map(static fn($row)=>[$row->body,$row->url])->all();
$noRequestNotice=static function($op,string $case)use($viewer,$link):void {
    same([],NativeNotification::where('user_id',$viewer->id)->where('url',$link($op))
        ->pluck('title')->all(),$case.' sends no request-specific staff notice');
};
$alert=static fn($op)=>ObligationAlerts::review($op->fresh(),$op->domain->operations()->get(),$op->domain->fresh(),$clock->now()->getTimestamp());
$later=static function(string $wait)use($clock):void{$clock->instant=$clock->now()->modify($wait);Carbon\Carbon::setTestNow($clock->now());Carbon\CarbonImmutable::setTestNow($clock->now());Cache::flush();};
// An unconfirmed write is quiet while its first reads are still planned, then it is Under review.
[$d,$driver]=$holding(placeholderComFixtureName('request-alert-unknown-placeholder.com'));
$state->fault='SetRegLock';$op=$submit($d,$driver,'lock',['locked'=>false]);
same('uncertain',$management->run($op->id,$driver)->state,'Fixture: the lock change is unconfirmed after its read');$state->fault='';
foreach([1,2,3] as $read){$later('+16 minutes');$management->reconcile($op->id,$driver);}
same([[],ObligationAlerts::CLEAR],[$notices($viewer,$op),$alert($op)],'Nobody is asked while a planned read is ahead');
$later('+45 minutes');same(ObligationAlerts::ACTIVE,$alert($op),'A planned read that did not run needs staff');
same('uncertain',$management->reconcile($op->id,$driver)->state,'Fixture: the last early read still cannot confirm it');
same([[$d->domain,$link($op)]],$notices($viewer,$op),'Staff get one notice that links to the request');
same(ObligationAlerts::ACTIVE,$alert($op),'The domain has an open alert from the same moment');
same([],$notices($blind,$op),'Staff who cannot open requests get no notice');
$later('+2 hours');
same('uncertain',$management->reconcile($op->id,$driver)->state,'Fixture: a later read still cannot confirm it');
same(1,count($notices($viewer,$op)),'A later read of the same request does not notify again');
// The answer ends the check: its notice is read, in every inbox, and nothing else is.
$unread=static fn($op)=>NativeNotification::where('user_id',$viewer->id)->where('url',$link($op))->whereNull('read_at')->count();
same(1,$unread($op),'The check stays unread while it waits');
$state->locked=false;$later('+2 hours');
same(['succeeded',0],[$management->reconcile($op->id,$driver)->state,$unread($op)],'A confirmed change marks its check as read');
// A read that throws still counts towards the five reads before staff take over.
[$d,$driver]=$holding(placeholderComFixtureName('request-alert-failed-read-placeholder.com'));
$state->apply=false;$op=$submit($d,$driver,'lock',['locked'=>false]);
$management->run($op->id,$driver);
foreach([1,2,3] as $read){$later('+16 minutes');$management->reconcile($op->id,$driver);}
$bells=static fn()=>NativeNotification::where('user_id',$viewer->id)->where('url',$link($op))->count();
same(0,$bells(),'The first four reads stay quiet');
$later('+21 minutes');$state->during=static fn()=>throw new RuntimeException('No reply to the status read');
$failed=$management->reconcile($op->id,$driver);
same([5,null,ObligationAlerts::ACTIVE],[$failed->managementAttempt()->observations,$failed->managementAttempt()->facts->readToken,$alert($op)],'The fifth reservation closed without a result');
same(1,$bells(),'A failed fifth read rings the staff bell');
$later('+2 hours');$management->reconcile($op->id,$driver);
same(1,$bells(),'The next read cannot ring it twice');
// Another worker can save the answer after this one decided to ask. It clears what it finds, which is nothing yet.
$settle=static fn($op)=>Illuminate\Support\Facades\DB::table('domains_operations')->where('id',$op->id)->update(['state'=>'succeeded','safe_code'=>null]);
$during=null;NativeNotification::created(static function()use(&$during,$settle):void{if($during){[$op,$during]=[$during,null];$settle($op);}});
foreach(['before the notice is written'=>0,'while the notice is written'=>1] as $order=>$written){
    [$raced,$racing]=$holding(placeholderComFixtureName('request-alert-race-'.$written.'-placeholder.com'));
    $state->fault='SetRegLock';$race=$submit($raced,$racing,'lock',['locked'=>false]);$management->run($race->id,$racing);$state->fault='';
    foreach([1,2,3] as $read){$later('+16 minutes');$management->reconcile($race->id,$racing);}
    $later('+45 minutes');$count=static fn()=>NativeNotification::where('user_id',$viewer->id)->where('url',$link($race))->count();
    same(['uncertain',0],[$race->fresh()->state,$count()],'Fixture: nobody was asked yet, the answer comes '.$order);
    $during=$written===1?$race:null;
    Illuminate\Support\Facades\DB::transaction(static function()use($written,$settle,$race):void{
        if($written===0){Illuminate\Support\Facades\DB::afterCommit(static fn()=>$settle($race));}
        Paymenter\Extensions\Servers\Domains\Staff\Alerts\RequestAlerts::readback($race->fresh());
    });
    same(['succeeded',$written,0],[$race->fresh()->state,$count(),$unread($race)],'No check stays unread when the answer comes '.$order);
}
// Staff who close it as failed know no more than before, so the check stays unread for the others.
$closer=staffUser([Staff::VIEW,'admin.domains.manage',StaffOperationReview::permission('mark_failed')]);
$ticket=StaffOperationReview::ticket($closer->id,$op->domain_id,$op->id,'mark_failed',StaffOperationReview::stamp($op->fresh(),$op->domain->fresh()),$clock);
(new StaffOperations($clock))->run($closer,$op->domain_id,$op->id,'mark_failed',$ticket,'No answer from the registrar');
same(['rejected',1],[$op->fresh()->state,$unread($op)],'A change closed without an answer keeps its check unread');
// A planned read cannot make up for a lost registration reply.
[$lost]=$prepare(placeholderComFixtureName('request-alert-lost-placeholder.com'),'null');
same(ObligationAlerts::ACTIVE,$alert($lost),'A lost reply needs staff at once');
RegistrarCheck::resumed($lost,$clock->now()->getTimestamp());
same(ObligationAlerts::ACTIVE,$alert($lost),'Staff still have a step with a check planned');
$nativeSuccessful=true;echo "Staff request alert passed.\n";
