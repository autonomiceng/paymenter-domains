<?php
// Mandatory transaction notices with optional schedules off, and retained audit rotation.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/transfer-fixture.php';require __DIR__.'/Support/staff-tlds.php';require __DIR__.'/Support/reminder-mail.php';
use Illuminate\Support\Facades\{DB,Mail};
use Paymenter\Extensions\Servers\Domains\Holding\Retention\EventRetention;
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\NoticeReviews;
use Paymenter\Extensions\Servers\Domains\Mail\DomainNotice;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts;
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\Reminders;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
$staff=staffUser([...array_keys(Staff::permissions())]);$reminders=new Reminders($clock,$bindings);$slow=new RuntimePorts;$runtime=new RuntimeWork($clock,$slow);
$slow->registerInitialManagedRecordObservations(static function($kind='holding')use($clock){$clock->instant=$clock->now()->modify($kind==='holding'?'+531 seconds':'+756 seconds');});
fixtureReminders(['enabled'=>false]);
foreach($tlds as $i=>$t){
    $clock->instant=$now;$op=$newTransfer(placeholderComFixtureName('mandatory-'.$i.'-placeholder.com'),$i,true,false);
    expect($reminders->remind($op->domain_id),'Paid notice sends with customer schedules off');
    same(false,$reminders->remind($op->domain_id),'Mandatory notices deduplicate');
    $clock->instant=$now->modify('+23 days');same(false,$reminders->remind($op->domain_id),'Optional final-week reminder remains off');
    $beforeCredit=App\Models\Credit::where('user_id',$user->id)->sum('amount');$clock->instant=$now->modify('+30 days')->modify('+'.($i*10000).' seconds');for($turn=0;$turn<6;$turn++){Illuminate\Support\Facades\Cache::flush();$runtime->tick();$clock->instant=$clock->now()->modify('+301 seconds');}
    same('transfer_code_timeout',$op->fresh()->safe_code,'Scheduled timeout closes missing-code order');$minor=\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::minor(...);same($minor((string)$beforeCredit)+$minor($op->amount),$minor((string)App\Models\Credit::where('user_id',$user->id)->sum('amount')),'Scheduled timeout returns exactly the paid amount');expect(fixtureNoticeEvents($op->domain_id,'domains_domain_order_refunded')->where('kind','notice_accepted')->count()===1&&!$reminders->remind($op->domain_id),'Scheduled return sends one recorded credit notice with schedules off');
    same('domains_domain_order_refunded',Mail::queued(DomainNotice::class)->last()->emailTemplate->key,'Actual credit notice only');
}
$clock->instant=$now;$t=$tlds[0];
// A manual disposition records staff review without any resend or release of the claim.
$op=$newTransfer(placeholderComFixtureName('manual-outcome-placeholder.com'),0,true,false);
// A slow earlier producer leaves the final registrar-read window free of new reminder delivery.
$scan = \Paymenter\Extensions\Servers\Domains\Operations\FairDueScan::class;
$scan::save('runtime', 0, ['after_id'=>0]);
$scan::save('reminder', 0, ['after_id'=>0]);
$scan::save('reminder', $op->server_id, ['after_id'=>$op->domain_id-1, 'due_at'=>0, 'pending'=>null]);
$sent = null;
$scan::ring($clock, [
    [0, static function () use ($clock) { $clock->instant = $clock->now()->modify('+526 seconds'); }],
    [0, static function () use ($reminders, &$sent) { $sent = $reminders->sweep(); }],
]);
same(0, $sent, 'The reminder does not start inside the routine read reserve');
expect($reminders->sweep() > 0, 'The same paid notice can still start in the next sweep');
$clock->instant = $now;
// Keep the separate manual disposition fixture free of a prior delivery.
$op=$newTransfer(placeholderComFixtureName('manual-review-placeholder.com'),0,true,false);
$deliveryKey=hash('sha256',$op->domain_id.':transfer:'.$op->id.':paid');
$d=$op->domain;$id=DB::transaction(fn()=>Audit::append($d->id,'notice_open',['template'=>'domains_transfer_code_paid','claimed_at'=>$now->getTimestamp(),'at'=>$now],$deliveryKey,'domain',(int)$d->user_id));
$reviews=new NoticeReviews($clock);$offer=static fn()=>$reviews->offer($staff,$d->fresh());$key=$offer();expect(is_string($key),'Current evidence offers review');
$rejectUnchanged=static function(string $ticket,bool $confirmed=true)use($reviews,$staff,$d,$id):void{
    $before=DB::table(Audit::TABLE)->find($id);
    commerceReject(fn()=>$reviews->review($staff,$d->id,$ticket,$confirmed));
    same((array)$before,(array)DB::table(Audit::TABLE)->find($id),'Refusal leaves the claim unchanged');
};
$rejectUnchanged($key,false);$rejectUnchanged('unreadable');$other=$newTransfer(placeholderComFixtureName('different-notice-placeholder.com'),1,true,false);
commerceReject(fn()=>$reviews->review($staff,$other->domain_id,$key,true));
$savedFingerprint=$d->account_fingerprint;DB::table('domains_domains')->where('id',$d->id)->update(['account_fingerprint'=>'mismatched-review-fingerprint']);
try{same(null,$offer(),'Binding drift hides review');$rejectUnchanged($key);}
finally{DB::table('domains_domains')->where('id',$d->id)->update(['account_fingerprint'=>$savedFingerprint]);}
App\Models\Server::whereKey($d->server_id)->update(['enabled'=>false]);same(null,$offer(),'Disabled server hides review');$rejectUnchanged($key);App\Models\Server::whereKey($d->server_id)->update(['enabled'=>true]);
$reviewedAt=$now->modify('first day of next month');$clock->instant=$reviewedAt;
$before=Mail::queued(DomainNotice::class)->count();$reviews->review($staff,$d->id,$offer(),true);
same('notice_reviewed',DB::table(Audit::TABLE)->find($id)->kind,'Original claim retained as reviewed');same($before,Mail::queued(DomainNotice::class)->count(),'Manual review does not resend');
expect(!Audit::closeNotice($id,'notice_accepted',$reviewedAt->getTimestamp()+1),'Late acceptance cannot overwrite review');same(null,$offer(),'Closed notice no longer offers review');$rejectUnchanged($key);
$alerts=\Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts::class;
$key=$alerts::record($d,'reminder_failed',$now->getTimestamp());$alert=DB::table('domains_obligation_alerts')->where('alert_key',$key);
$otherKey=$alerts::record($d,'unknown_expiry',$now->getTimestamp());$otherAlert=DB::table('domains_obligation_alerts')->where('alert_key',$otherKey);
$clock->instant=$reviewedAt;$ticket=$offer();$alert->update(['last_seen'=>$reviewedAt->getTimestamp()]);
$rejectUnchanged($ticket);expect($alert->sole()->resolved_at===null,'New failure invalidates the rendered review');
$used=$offer();$reviews->review($staff,$d->id,$used,true);expect($alert->sole()->resolved_at!==null,'Manual check disposition retained');(clone $alert)->update(['resolved_at'=>null]);commerceReject(fn()=>$reviews->review($staff,$d->id,$used,true));expect($alert->sole()->resolved_at===null,'A used ticket cannot clear restored identical evidence');$reviews->review($staff,$d->id,$offer(),true);
same(null,$otherAlert->sole()->resolved_at,'Unrelated alert remains open');same(null,$offer(),'No current notification evidence remains');
same(['Review notification outcome','Review notification check','Review notification check'],array_values(array_filter(array_column(Review::historyRows(App\Models\Server::findOrFail($t->server_id)),'action'),static fn($action)=>in_array($action,['Review notification outcome','Review notification check'],true))),'Both independent notification reviews retain audit rows alongside the retained enrollment history');
// A clean pass closes a failed reminder; a failed template stays open until its retry succeeds.
$alerts=\Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts::class;$open=static fn(string $code)=>DB::table('domains_obligation_alerts')->where('domain_id',$op->domain_id)->where('code',$code)->whereNull('resolved_at')->count();
$alerts::record($op->domain,'reminder_failed',$now->getTimestamp());$alerts::record($op->domain,'template_failed',$now->getTimestamp());
$alerts::finish($op->domain->fresh(),[],$now->getTimestamp());same([0,1],[$open('reminder_failed'),$open('template_failed')],'Clean pass closes the failed reminder only');
$boundary=$reviewedAt->modify('+13 months')->getTimestamp();
$deliveries=DB::table(Audit::TABLE)->where('id',$id);
// Each sweep starts just before the receipt, so it judges that row and no other.
$sweep=static function(int $at)use($id):void{fixtureScan('event_retention',0,$id-1);EventRetention::tick($at,1);};
$sweep($boundary);same('notice_reviewed',$deliveries->value('kind'),'Reviewed receipt stays active through its review horizon');
$sweep($boundary+1);same('cold:notice_reviewed',$deliveries->value('kind'),'Reviewed receipt archives after thirteen months from staff review');same($deliveryKey,$deliveries->value('notice_key'),'Archiving preserves the reviewed delivery replay key');
expect(!$reminders->remind($op->domain_id),'The native worker cannot resend the archived delivery');
same($before,Mail::queued(DomainNotice::class)->count(),'Review and archival enqueue no duplicate mail');
echo "Paired mandatory notices, optional reminder suppression,100-edit audit rotation and no-resend disposition passed.\n";$nativeSuccessful=true;
