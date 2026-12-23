<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// A domain change that fails, or that a registrar read leaves unconfirmed, puts one notice in the staff bell that links to
// the request. Later reads of the same request do not notify again, and staff who can't open requests get none.
$fixtureRegistrars=['enom'];
require __DIR__.'/Support/management.php';
require __DIR__.'/Support/staff-panel.php';
require __DIR__.'/Support/staff-alerts.php';
use App\Models\Notification as NativeNotification;
use Illuminate\Support\Facades\Cache;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
staffPanel();staffAlertFixture();
$viewer=staffUser([Staff::VIEW]);$blind=staffUser(['admin.domains.dns.view']);
$link=static fn($op)=>route('filament.admin.resources.registrar-requests.view',['record'=>$op->id]);
$notices=static fn($user,string $title,$op)=>NativeNotification::where('user_id',$user->id)->where('title',$title)->where('url',$link($op))->get()->map(static fn($row)=>[$row->body,$row->url])->all();
$noRequestNotice=static function($op,string $case)use($viewer,$link):void {
    same([],NativeNotification::where('user_id',$viewer->id)->where('url',$link($op))
        ->whereIn('title',['Registrar request needs a check','Registrar request failed'])->pluck('title')->all(),$case.' sends no request-specific staff notice');
};
// A lost write response before any completed registrar read still has automatic checks ahead.
[$d,$driver]=$holding(placeholderComFixtureName('request-alert-before-read-placeholder.com'));
$state->afterWrite=static fn()=>throw new RuntimeException('Synthetic lost write response');
$op=$submit($d,$driver,'lock',['locked'=>false]);
same('uncertain',$management->run($op->id,$driver)->state,'The lost response leaves the send uncertain');
same([],\Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementReadRecovery::latest($op->fresh()),'No completed registrar read exists yet');
$noRequestNotice($op,'Uncertain send before a registrar read');
$state->apply = false;
$state->locked = true;
$clock->instant = $clock->now()->modify('+16 minutes');
same('uncertain', $management->reconcile($op->id, $driver)->state, 'The first readback cannot confirm the lost reply');
$lostReply = $op;
$lostReplyNotices = static fn () => NativeNotification::where('user_id', $viewer->id)->where('url', $link($lostReply))->count();
same(1, $lostReplyNotices(), 'The first completed inconclusive readback notifies staff');
same('uncertain', $management->reconcile($op->id, $driver)->state, 'A subsequent readback is still inconclusive');
same(1, $lostReplyNotices(), 'The same request still has just one notice');
// A failed preparation is held without sending and retries by itself.
[$d,$driver]=$holding(placeholderComFixtureName('request-alert-retry-placeholder.com'));
$state->fault='GetDomainInfo';$op=$submit($d,$driver,'lock',['locked'=>false]);
same('held',$management->run($op->id,$driver)->state,'Failed preparation holds the management request');
expect(\Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementEvidence::recoverable($op->fresh()),'The held preparation remains automatically recoverable');
$noRequestNotice($op,'Recoverable held request');
// Acquisition state changes have their own alerts and no management policy.
[$d,$driver,$plain]=$holding(placeholderComFixtureName('request-alert-acquisition-placeholder.com'));
expect(!isset($plain->policy['management']),'The acquisition control has no management policy');
$plain->update(['state'=>'uncertain']);expect($plain->wasChanged('state'),'The control actually changes state');\Paymenter\Extensions\Servers\Domains\Staff\Alerts\RequestAlerts::changed($plain);
$noRequestNotice($plain,'Changed acquisition without management policy');
// An unconfirmed write after its read: Under review.
[$d,$driver]=$holding(placeholderComFixtureName('request-alert-unknown-placeholder.com'));
$state->fault='SetRegLock';$op=$submit($d,$driver,'lock',['locked'=>false]);
same('uncertain',$management->run($op->id,$driver)->state,'Fixture: the lock change is unconfirmed after its read');
same([['Transfer lock for '.$d->domain.' is under review.',$link($op)]],$notices($viewer,'Registrar request needs a check',$op),'Staff get one notice that links to the request');
same([],$notices($blind,'Registrar request needs a check',$op),'Staff who cannot open requests get no notice');
$state->fault='';$clock->instant=$clock->now()->modify('+16 minutes');Cache::flush();
same('uncertain',$management->reconcile($op->id,$driver)->state,'Fixture: a later read still cannot confirm it');
same(1,count($notices($viewer,'Registrar request needs a check',$op)),'A later read of the same request does not notify again');
// A registrar refusal: Failed.
[$d2,$driver]=$holding(placeholderComFixtureName('request-alert-refused-placeholder.com'));
$state->fault='refused';$refused=$submit($d2,$driver,'lock',['locked'=>false]);
same('rejected',$management->run($refused->id,$driver)->state,'Fixture: the registrar refuses the change');
same([['Transfer lock for '.$d2->domain.' failed.',$link($refused)]],$notices($viewer,'Registrar request failed',$refused),'A failed request notifies once with its link');
// The staff list can't be read while the notice is sent. The saved refusal stands and later work from the same commit still runs.
[$d3,$driver]=$holding(placeholderComFixtureName('request-alert-unsent-placeholder.com'));
$state->fault='refused';$unread=true;$later=0;$queued=false;
Illuminate\Support\Facades\DB::connection()->beforeExecuting(static function(string $query)use(&$unread):void {
    if($unread&&str_contains($query,'from "users"')&&str_contains($query,'"roles"')){throw new RuntimeException('Synthetic unreadable staff list');}
});
$lost=$submit($d3,$driver,'lock',['locked'=>false]);
\Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\TransactionCommitting::class,static function()use($lost,&$later,&$queued):void {
    if(!$queued&&$lost->fresh()->state==='rejected'){$queued=true;Illuminate\Support\Facades\DB::afterCommit(static function()use(&$later):void {$later++;});}
});
try{$result=$management->run($lost->id,$driver)->state;}catch(RuntimeException $e){$result=$e->getMessage();}
$unread=false;
same('rejected',$result,'An unsent staff notice does not turn a saved refusal into an error');
same(1,$later,'Work queued after the staff notice still runs');
same(0,NativeNotification::where('user_id',$viewer->id)->where('url',$link($lost))->count(),'Fixture: the notice really failed');
$nativeSuccessful=true;echo "Staff request alert passed.\n";
