<?php
// Mandatory transaction notices with optional schedules off, and retained audit rotation.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/reserved-fixtures.php';
require __DIR__.'/Support/transfer-fixture.php';require __DIR__.'/Support/staff-tlds.php';require __DIR__.'/Support/reminder-mail.php';
use Illuminate\Support\Facades\{DB,Mail};
use Paymenter\Extensions\Servers\Domains\Holding\Retention\HistoryRetention;
use Paymenter\Extensions\Servers\Domains\Mail\DomainNotice;
use Paymenter\Extensions\Servers\Domains\Services\{ReminderSchedules,Reminders,StaffSettingsReview as Review,StaffSettingsWrites,Runtime,RuntimeSchema,RuntimeWork,RuntimePorts};
use Paymenter\Extensions\Servers\Domains\Admin\Support\Staff;
$staff=staffUser([...array_keys(Staff::permissions())]);$reminders=new Reminders($clock,$bindings);
foreach($tlds as $t){ReminderSchedules::enroll($t->server_id);DB::table('domains_reminder_schedules')->where('server_id',$t->server_id)->update(['enabled'=>false]);}
foreach($tlds as $i=>$t){
    $clock->instant=$now;$op=$newTransfer(placeholderComFixtureName('mandatory-'.$i.'-placeholder.com'),$i,true,false);
    expect($reminders->remind($op->domain_id),'Paid notice sends with customer schedules off');
    same(false,$reminders->remind($op->domain_id),'Mandatory notices deduplicate');
    $clock->instant=$now->modify('+23 days');same(false,$reminders->remind($op->domain_id),'Optional final-week reminder remains off');
    $clock->instant=$now->modify('+30 days');$inputs->expireMissingCode($op->id);expect($reminders->remind($op->domain_id),'Recorded credit notice sends with schedules off');
    same('domains_domain_order_refunded',Mail::queued(DomainNotice::class)->last()->emailTemplate->key,'Actual credit notice only');
}
// Rotation retains every prior audit row and permits the101st edit.
$clock->instant=$now;$t=$tlds[0];$q=DB::table('domains_reminder_schedules')->where('server_id',$t->server_id);$audit=[];
for($i=1;$i<=100;$i++){$audit[]=['revision'=>$i,'actor_id'=>$staff->id,'reason'=>'prior_review'];}
DB::transaction(fn()=>array_map(fn($row)=>Paymenter\Extensions\Servers\Domains\Audit\Audit::append($t->server_id,'reminders',$row),$audit));$q->update(['revision'=>101]);ReminderSchedules::save($staff,$t->server_id,101,false,'1,7','3','review_rotation');
same(101,DB::table(Paymenter\Extensions\Servers\Domains\Audit\Audit::TABLE)->where('subject_type','server')->where('subject_id',$t->server_id)->where('kind','reminders')->whereNotNull('notice_key')->count(),'All prior rows plus the new change retained separately');
expect(!App\Models\Server::find($t->server_id)->settings()->where('key','like','domains_reminder_audit.%')->exists(),'Archives stay outside native settings loads');
// A manual disposition records staff review without any resend or release of the claim.
$op=$newTransfer(placeholderComFixtureName('manual-outcome-placeholder.com'),0,true,false);
$deliveryKey=hash('sha256',$op->domain_id.':transfer:'.$op->id.':paid');
$id=DB::table('domains_reminder_deliveries')->insertGetId(['domain_id'=>$op->domain_id,'delivery_key'=>$deliveryKey,'template'=>'domains_transfer_code_paid','state'=>'uncertain','created_at'=>$now->getTimestamp()]);
$writer=new StaffSettingsWrites($native,$sellers,$bindings);
$reviewFor=static function(string $action,int $serverId)use($staff):Review{$stamp=Review::stamp($serverId,null);return new Review($staff->id,$serverId,null,$action,Review::ticket($staff->id,$serverId,null,$action,$stamp),'Reject invalid notification review');};
$rejectUnchanged=static function(Review $review,array $data,string $table,int $id,string $message)use($writer,$now):void{
    $before=(array)DB::table($table)->find($id);
    try{$writer->run($review,$data,$now);expect(false,'Expected notification review refusal: '.$message);}
    catch(DomainException $error){same($message,$error->getMessage(),'Notification review refusal reaches its intended guard');}
    same($before,(array)DB::table($table)->find($id),'Rejected '.$review->action.' leaves its row unchanged');
};
$rejectUnchanged($reviewFor('delivery_review',$t->server_id),['delivery_id'=>$id],'domains_reminder_deliveries',$id,'Explicit notification confirmation required.');
$rejectUnchanged($reviewFor('delivery_review',$tlds[1]->server_id),['delivery_id'=>$id,'confirmed'=>true],'domains_reminder_deliveries',$id,'Current notification claim required.');
$savedFingerprint=$op->domain->account_fingerprint;DB::table('domains_domains')->where('id',$op->domain_id)->update(['account_fingerprint'=>'mismatched-review-fingerprint']);
try{$rejectUnchanged($reviewFor('delivery_review',$t->server_id),['delivery_id'=>$id,'confirmed'=>true],'domains_reminder_deliveries',$id,'Current notification claim required.');}
finally{DB::table('domains_domains')->where('id',$op->domain_id)->update(['account_fingerprint'=>$savedFingerprint]);}
$r=new Review($staff->id,$t->server_id,null,'delivery_review',Review::ticket($staff->id,$t->server_id,null,'delivery_review',Review::stamp($t->server_id,null)),'Independently checked notification outcome');
$reviewedAt=$now->modify('first day of next month');
$before=Mail::queued(DomainNotice::class)->count();$writer->run($r,['delivery_id'=>$id,'confirmed'=>true],$reviewedAt);
same('reviewed',DB::table('domains_reminder_deliveries')->find($id)->state,'Original claim retained as reviewed');same($before,Mail::queued(DomainNotice::class)->count(),'Manual review does not resend');
$rejectUnchanged($reviewFor('delivery_review',$t->server_id),['delivery_id'=>$id,'confirmed'=>true],'domains_reminder_deliveries',$id,'Current notification claim required.');
$rejectUnchanged($r,['delivery_id'=>$id,'confirmed'=>true],'domains_reminder_deliveries',$id,'Review key used.');
$key=\Paymenter\Extensions\Servers\Domains\Services\ObligationAlerts::record($op->domain,'reminder_failed',$now->getTimestamp());$alert=DB::table('domains_obligation_alerts')->where('alert_key',$key)->sole();
$alertId=(int)$alert->id;
$otherKey=\Paymenter\Extensions\Servers\Domains\Services\ObligationAlerts::record($op->domain,'unknown_expiry',$now->getTimestamp());$otherAlert=DB::table('domains_obligation_alerts')->where('alert_key',$otherKey)->sole();
$rejectUnchanged($reviewFor('alert_review',$t->server_id),['alert_id'=>$alertId],'domains_obligation_alerts',$alertId,'Explicit notification check confirmation required.');
$rejectUnchanged($reviewFor('alert_review',$t->server_id),['alert_id'=>$otherAlert->id,'confirmed'=>true],'domains_obligation_alerts',(int)$otherAlert->id,'Current notification check alert required.');
$rejectUnchanged($reviewFor('alert_review',$tlds[1]->server_id),['alert_id'=>$alertId,'confirmed'=>true],'domains_obligation_alerts',$alertId,'Current notification check alert required.');
$savedFingerprint=$op->domain->account_fingerprint;DB::table('domains_domains')->where('id',$op->domain_id)->update(['account_fingerprint'=>'mismatched-review-fingerprint']);
try{$rejectUnchanged($reviewFor('alert_review',$t->server_id),['alert_id'=>$alertId,'confirmed'=>true],'domains_obligation_alerts',$alertId,'Current notification check alert required.');}
finally{DB::table('domains_domains')->where('id',$op->domain_id)->update(['account_fingerprint'=>$savedFingerprint]);}
$r=new Review($staff->id,$t->server_id,null,'alert_review',Review::ticket($staff->id,$t->server_id,null,'alert_review',Review::stamp($t->server_id,null)),'Independently inspected notification check');
$writer->run($r,['alert_id'=>$alertId,'confirmed'=>true],$now);expect(DB::table('domains_obligation_alerts')->find($alertId)->resolved_at!==null,'Manual check disposition retained');
$rejectUnchanged($reviewFor('alert_review',$t->server_id),['alert_id'=>$alertId,'confirmed'=>true],'domains_obligation_alerts',$alertId,'Current notification check alert required.');
$rejectUnchanged($r,['alert_id'=>$alertId,'confirmed'=>true],'domains_obligation_alerts',$alertId,'Review key used.');
same(['Review notification outcome','Review notification check'],array_values(array_filter(array_column(Review::historyRows(App\Models\Server::findOrFail($t->server_id)),'action'),static fn($action)=>in_array($action,['Review notification outcome','Review notification check'],true))),'Both independent notification reviews retain audit rows alongside the retained enrollment history');
// A clean pass closes a failed reminder; a failed template stays open until its retry succeeds.
$alerts=Paymenter\Extensions\Servers\Domains\Services\ObligationAlerts::class;$open=static fn(string $code)=>DB::table('domains_obligation_alerts')->where('domain_id',$op->domain_id)->where('code',$code)->whereNull('resolved_at')->count();
$alerts::record($op->domain,'reminder_failed',$now->getTimestamp());$alerts::record($op->domain,'template_failed',$now->getTimestamp());
$alerts::finish($op->domain->fresh(),[],$now->getTimestamp());same([0,1],[$open('reminder_failed'),$open('template_failed')],'Clean pass closes the failed reminder only');
$boundary=$reviewedAt->modify('+13 months')->getTimestamp();
$deliveries=DB::table('domains_reminder_deliveries')->where('id',$id);
HistoryRetention::sweep('reminders',$boundary);
expect($deliveries->exists(),'Reviewed receipt stays active through its review horizon');
HistoryRetention::sweep('reminders',$boundary+1); // The cursor reaches the end of the previous pass.
HistoryRetention::sweep('reminders',$boundary+1);
expect(!$deliveries->exists(),'Reviewed receipt archives after thirteen months from staff review');
expect(HistoryRetention::replayed('reminder',$deliveryKey),'Archiving preserves the delivery replay key');
expect(!$reminders->remind($op->domain_id),'The native worker cannot resend the archived delivery');
same($before,Mail::queued(DomainNotice::class)->count(),'Review and archival enqueue no duplicate mail');
echo "Paired mandatory notices, optional reminder suppression,100-edit audit rotation and no-resend disposition passed.\n";$nativeSuccessful=true;
