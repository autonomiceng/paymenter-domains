<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// Exact case effects are compared across processes, and no FakeClock is bound: keep the fixture boot instant.
$nativeFixedClock=true;
require __DIR__.'/Support/dns-template.php';
require_once __DIR__.'/Support/fixture-cases.php';
use App\Models\User;
use Illuminate\Support\Facades\{Crypt,DB};
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\{NativeUserDeletion, UserDeletionSchema};
use Paymenter\Extensions\Servers\Domains\Holding\Retention\EventRetention;
// Every case starts from the same installed extension, owner, other customer, server and DNS profile. Each case adds
// its own history, money or deletion rows; the deletion cases boot the native user deletion hooks themselves.
$nativeSuccessful=false;
extract(dnsFixture());
// Pin each case to the prepared Carbon clocks explicitly, whatever a reset restores.
$pinned=[Carbon\Carbon::getTestNow(),Carbon\CarbonImmutable::getTestNow()];
$pin=static function()use($pinned):void{[$native,$immutable]=$pinned;Carbon\Carbon::setTestNow($native);Carbon\CarbonImmutable::setTestNow($immutable);};
$fixed=compact('entry','owner','other','server','profile','pin');

// Encrypted event retention keeps young and unknown entries, moves atomically and keeps replay identities.
$cases['active-audits']=static function()use($fixed):void {extract($fixed);
    $pin();
$now=1800000000;$at=Carbon\CarbonImmutable::createFromTimestampUTC($now)->addMonthsNoOverflow(13)->getTimestamp()+1;
$old=['key'=>'old','phase'=>'completed','action'=>StaffSettingsReview::ACTIONS['price_freshness'],'at'=>gmdate(DATE_ATOM,$now)];
$young=[...$old,'key'=>'young','at'=>gmdate(DATE_ATOM,$at-1)];$unknown=[...$old,'key'=>'unknown','action'=>'Unknown retained event'];
$entry=[...$old,'key'=>'schedule','action'=>StaffSettingsReview::ACTIONS['reminders'],'actor_id'=>$owner->id,
    'reason'=>'Synthetic saved reminder policy','before'=>['reminders'=>['enabled'=>false]],'after'=>['reminders'=>['enabled'=>true]]];
$key=hash('sha256','synthetic-retained-settings');
[$unknownId,$scheduleId]=DB::transaction(static function()use($server,$old,$young,$unknown,$entry,$key):array {
    Audit::append($server->id,'staff_settings',$old,$key);
    Audit::append($server->id,'staff_settings',$young);
    return [Audit::append($server->id,'staff_settings',$unknown),Audit::append($server->id,'staff_settings',$entry)];
});
$oldId=DB::table(Audit::TABLE)->where('notice_key',$key)->value('id');
EventRetention::tick($at);
same(['young','unknown'],array_column(Audit::recent($server->id,'staff_settings'),'key'),'Expired completed events leave current event history');
same('cold:staff_settings',DB::table(Audit::TABLE)->find($scheduleId)->kind,'Expired schedule edits leave active history');
same(2,DB::table(Audit::TABLE)->where('subject_type','server')->where('kind','like','cold:%')->count(),'Price and reminder changes both move cold');
$cold=DB::table(Audit::TABLE)->find($oldId);
same($old,Audit::details($cold),'Cold copy retains the exact encrypted entry');
same('staff_settings',DB::table(Audit::TABLE)->find($unknownId)->kind,'Unclassified events stay active');
// Source deletion, cold payload and replay identities commit together.
$retryKey=hash('sha256','synthetic-retry-settings');
DB::transaction(fn()=>Audit::append($server->id,'staff_settings',$old,$retryKey));
$retryId=DB::table(Audit::TABLE)->where('notice_key',$retryKey)->value('id');
\Paymenter\Extensions\Servers\Domains\Operations\FairDueScan::save('event_retention',0,['after_id'=>0,'pending'=>null]);
DB::unprepared("CREATE TRIGGER retention_event_fail BEFORE UPDATE ON domains_events WHEN OLD.id = ".(int)$retryId." BEGIN SELECT RAISE(ABORT, 'synthetic event failure'); END");
try{EventRetention::tick($at);expect(false,'Event move must fail');}catch(Illuminate\Database\QueryException $e){expect(str_contains($e->getMessage(),'synthetic event failure'),'Expected event failure');}
DB::unprepared('DROP TRIGGER retention_event_fail');
same('staff_settings',DB::table(Audit::TABLE)->find($retryId)->kind,'Failed move retains current event');
EventRetention::tick($at);EventRetention::tick($at);
same('cold:staff_settings',DB::table(Audit::TABLE)->find($retryId)->kind,'Cursor wrap retries the failed event');
same(strtotime('2025-02-28 UTC'),EventRetention::cutoff(strtotime('2026-03-31 UTC'),13),'Month-end cutoff does not overflow');
$expiry=Carbon\CarbonImmutable::createFromTimestampUTC($now)->addYearsNoOverflow(3)->getTimestamp();
EventRetention::tick($expiry);EventRetention::tick($expiry);
same('cold:staff_settings',DB::table(Audit::TABLE)->find($oldId)->kind,'Three-year boundary is retained');
EventRetention::tick($expiry+1);EventRetention::tick($expiry+1);
same('expired',DB::table(Audit::TABLE)->find($oldId)->kind,'Cold event payload expires after three years');
DB::transaction(fn()=>Audit::append($server->id,'staff_settings',$old,$key));
same(1,DB::table(Audit::TABLE)->where('notice_key',$key)->count(),'Original identity cannot replay after cold expiry');
try{DB::transaction(fn()=>Audit::append($server->id,'staff_settings',[...$old,'key'=>'changed'],$key));expect(false,'Changed event identity accepted');}
catch(DomainException $e){same('Audit event identity changed.',$e->getMessage(),'Changed event identity still refuses after cold expiry');}
// Young history costs the pass nothing: a hundred more entries add no queries.
$pass=static function()use($expiry):int{$n=0;$on=true;DB::listen(static function()use(&$n,&$on):void{$n+=(int)$on;});EventRetention::tick($expiry+1);$on=false;return $n;};
$pass();$quiet=$pass();
DB::transaction(static function()use($server,$old,$expiry):void{foreach(range(1,100) as $i){Audit::append($server->id,'catalogue_sync',[...$old,'key'=>'daily-'.$i,'action'=>'catalogue_feed','at'=>gmdate(DATE_ATOM,$expiry)]);}});
same($quiet,$pass(),'Entries too young to move are never read');
// Nor does old history of a kind the pass never moves: it would come round again every pass.
DB::transaction(static function()use($server,$old):void{foreach(range(1,100) as $i){Audit::append($server->id,'synthetic_kept',[...$old,'key'=>'kept-'.$i]);}});
same($quiet,$pass(),'Old entries of a kind that never moves are never read');
};

// Audit retention uses proven epochs, keeps ambiguous times and lists unreadable events.
$cases['audit']=static function()use($fixed):void {extract($fixed);
    $pin();
$now=1800000000;
$a=DB::transaction(fn()=>Audit::append($profile->id,'dns_profile_saved',['after_revision'=>'1','data'=>[],'at'=>gmdate(DATE_ATOM,$now)],null,'dns_profile'));
$entry=['key'=>'synthetic','phase'=>'completed','action'=>'catalogue_feed','at'=>gmdate(DATE_ATOM,$now)];
$key=hash('sha256','synthetic-catalogue-retention');
$event=DB::transaction(fn()=>Audit::append($server->id,'catalogue_sync',$entry,$key));
$ownerEvent=DB::transaction(fn()=>Audit::append(123,'owner_auto_renew',['actor_id'=>(int)$owner->id,'before_revision'=>'off',
    'after_revision'=>'on','data'=>['enabled'=>true],'at'=>gmdate(DATE_ATOM,$now)],null,'domain',(int)$owner->id));
$invalidOwner=array_map(fn($e)=>DB::transaction(fn()=>Audit::append(123,'owner_auto_renew',$e+['at'=>gmdate(DATE_ATOM,$now)],null,'domain',(int)$owner->id)),[
    ['actor_id'=>null,'before_revision'=>'off','after_revision'=>'on','data'=>['enabled'=>true]],
    ['actor_id'=>(int)$owner->id,'before_revision'=>'off','after_revision'=>'on','data'=>['enabled'=>'yes']],
    ['actor_id'=>(int)$owner->id,'before_revision'=>'on','after_revision'=>'on','data'=>['enabled'=>true]]]);
$at=Carbon\CarbonImmutable::createFromTimestampUTC($now)->addMonthsNoOverflow(13)->getTimestamp()+1;
EventRetention::tick($at);
same('cold:dns_profile_saved',DB::table(Audit::TABLE)->find($a)->kind,'Ordinary audit leaves active history after thirteen months');
same('cold:catalogue_sync',DB::table(Audit::TABLE)->find($event)->kind,'Explicitly dated completed audit event moves cold');
same('cold:owner_auto_renew',DB::table(Audit::TABLE)->find($ownerEvent)->kind,'Completed owner auto-renew leaves current history at 13 months');
$row=['subject_type'=>'server','subject_id'=>$server->id,'kind'=>'catalogue_sync','occurred_at'=>gmdate('Y-m-d H:i:s',$now),'details'=>Crypt::encryptString(json_encode($entry))];
$bad=DB::table(Audit::TABLE)->insertGetId([...$row,'details'=>'damaged encrypted event','notice_key'=>hash('sha256','synthetic-bad')]);
$badDate=DB::table(Audit::TABLE)->insertGetId([...$row,'occurred_at'=>'2020-03-02 00:00:00','notice_key'=>hash('sha256','synthetic-bad-date'),'details'=>Crypt::encryptString(json_encode([...$entry,'at'=>'2020-02-31T00:00:00+00:00']))]);
$partial=[DB::table(Audit::TABLE)->insertGetId($row),DB::table(Audit::TABLE)->insertGetId([...$row,'notice_key'=>'not-a-key']),DB::table(Audit::TABLE)->insertGetId([...$row,'subject_id'=>null,'notice_key'=>hash('sha256','synthetic-no-subject')])];
$late=Carbon\CarbonImmutable::createFromTimestampUTC($now)->addYearsNoOverflow(4)->getTimestamp();
EventRetention::tick($at);EventRetention::tick($at);EventRetention::tick($late);EventRetention::tick($late);
same(array_fill(0,3,'catalogue_sync'),DB::table(Audit::TABLE)->whereIn('id',$partial)->orderBy('id')->pluck('kind')->all(),'Missing or malformed identities never move cold or expire');
same('catalogue_sync',DB::table(Audit::TABLE)->find($badDate)->kind,'Impossible dates remain active instead of normalized');
same('catalogue_sync',DB::table(Audit::TABLE)->find($bad)->kind,'Unreadable event remains active');
same(array_fill(0,3,'owner_auto_renew'),DB::table(Audit::TABLE)->whereIn('id',$invalidOwner)->orderBy('id')->pluck('kind')->all(),'Owner events with another actor, a non-boolean choice or mismatched revisions stay active');
expect(!DB::table(Audit::TABLE)->where('id',$ownerEvent)->exists(),'Unkeyed completed owner history expires after three years');
};

// A later native deletion failure keeps the deletion fence and the retry finishes deletion.
$cases['deletion-fence']=static function()use($fixed):void {extract($fixed);
    $pin();
NativeUserDeletion::boot();
$fail=true;User::deleting(static function(User $u)use($owner,&$fail):void {if($fail&&$u->id===$owner->id){throw new RuntimeException('Synthetic late deletion failure');}});
try{$owner->fresh()->delete();expect(false,'Later native listener must fail');}catch(RuntimeException $e){same('Synthetic late deletion failure',$e->getMessage(),'Real native event failure');}
expect(User::whereKey($owner->id)->exists(),'Failed native deletion retains owner');
expect(DB::table(UserDeletionSchema::TABLE)->where('user_id',$owner->id)->exists(),'Deletion intent committed before later native failure');
$fail=false;$owner->fresh()->delete();expect(!User::whereKey($owner->id)->exists(),'Retry finishes native deletion');
};

// Customer deletion, contact removal, rollback and native invoice retention.
$cases['deletion']=static function()use($fixed):void {extract($fixed);
    $pin();
$uid=$owner->id;NativeUserDeletion::boot();
$ownerEvent=DB::transaction(fn()=>Audit::append(123,'notice_open',['template'=>'synthetic','claimed_at'=>now()->getTimestamp()],hash('sha256','123:erased-notice'),'domain',$uid));
$coldEvent=DB::transaction(fn()=>Audit::append(124,'owner_auto_renew',['actor_id'=>$other->id],null,'domain',$uid));DB::table(Audit::TABLE)->where('id',$coldEvent)->update(['kind'=>'cold:owner_auto_renew']);
$owner->properties()->create(['key'=>'phone','name'=>'Phone','value'=>'+1.2025550100']);
$other->properties()->create(['key'=>'phone','name'=>'Phone','value'=>'+1.2025550100']);
$deleting=$owner->fresh();$deleting->id=$other->id;$deleting->delete();
expect($other->properties()->where('key','phone')->exists(),'Changed in-memory key cannot erase another customer contact');
$remnant=DB::table(Audit::TABLE)->find($ownerEvent);same(['expired',null,null,null,null,null],[$remnant->kind,$remnant->subject_id,$remnant->actor_id,$remnant->owner_id,$remnant->occurred_at,$remnant->details],'Erased owner replay key retains no identity or digest');
expect(!DB::table(Audit::TABLE)->where('id',$coldEvent)->exists(),'Cold owner history erased despite different actor');
same(null,DB::transaction(fn()=>\Paymenter\Extensions\Servers\Domains\Renewal\Reminders\ReminderDelivery::reserve(123,'erased-notice','synthetic',[],$owner,now()->getTimestamp())),'Erasure never permits a second claim');
expect(DB::table(UserDeletionSchema::TABLE)->where('user_id',$uid)->exists(),'Deletion retains the fence for the erased customer');
expect(!DB::table(UserDeletionSchema::TABLE)->where('user_id',$other->id)->exists(),'Changed in-memory key cannot fence another customer');
DB::transaction(fn()=>NativeUserDeletion::requireOwner((int)$other->id));
expect(!DB::table('properties')->where('model_type',App\Models\User::class)->where('model_id',$uid)->where('key','phone')->exists(),'Customer deletion removes contact properties');
DB::beginTransaction();
$other->fresh()->delete();
DB::rollBack();
expect($other->properties()->where('key','phone')->exists(),'Rollback restores contact details');
// Core invoice deletion cascades cannot remove retained money.
$invoice=App\Models\Invoice::create(['user_id'=>$other->id,'currency_code'=>'USD','status'=>'paid','due_at'=>now()]);
try{$other->fresh()->delete();expect(false,'Financial owner deletion must refuse');}catch(DomainException $e){same(NativeUserDeletion::RETAINED,$e->getMessage(),'Financial evidence has the existing refusal');}
expect(App\Models\Invoice::whereKey($invoice->id)->exists(),'Invoice survives deletion attempt');
expect($other->properties()->where('key','phone')->exists(),'Refusal preserves contact details');
};

// Native invoice cascade is refused and money does not expire automatically.
$cases['money']=static function()use($fixed):void {extract($fixed);
    $pin();
NativeUserDeletion::boot();
$invoice=App\Models\Invoice::create(['user_id'=>$owner->id,'currency_code'=>'USD','status'=>'paid','due_at'=>now()]);
try{$owner->fresh()->delete();}catch(DomainException $e){same(NativeUserDeletion::RETAINED,$e->getMessage(),'Existing financial refusal');}
expect(App\Models\Invoice::whereKey($invoice->id)->exists(),'Customer deletion cannot cascade retained invoices');
expect(App\Models\User::whereKey($owner->id)->exists(),'Financial invoice still has its native owner');
$rows=DB::table('invoices')->get()->toJson();
EventRetention::tick(strtotime('2036-11-11 UTC'));
same($rows,DB::table('invoices')->get()->toJson(),'Even after seven years money is never automatically deleted');
};

nativeFixtureCases($cases,compact('entry','owner','other','server','profile'));
echo "Retention guards keep history, deletion fences, money and TEST send windows.\n";
$nativeSuccessful=true;
