<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// Account history names the switch that changed, lists reminder email changes, and folds system runs into one row.
require __DIR__.'/native-app.php';require __DIR__.'/Support/staff-tlds.php';
use Illuminate\Support\Facades\Auth;
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\TldFacts;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalBillingSettings;
extract(commerceFixture(true));tldPanel();Carbon\Carbon::setTestNow($now);$server=(int)$tlds[0]->server_id;
$u=staffUser([Staff::VIEW,Staff::POLICY,Review::permission('renewal_billing'),'admin.users.view']);Auth::setUser($u);
$writes=new StaffSettingsWrites($bindings);
$billing=RenewalBillingSettings::read($server);
$review=static fn()=>new Review($u->id,$server,null,'renewal_billing',Review::ticket($u->id,$server,null,'renewal_billing',Review::stamp($server,null)),'Turned on');
$writes->run($review(),['scheduled'=>$billing['scheduled'],'manual'=>!$billing['manual'],'issue_days'=>$billing['issue_days'],'due_days'=>$billing['due_days'],'confirmed'=>true]);
same('Customer can renew early turned '.(!$billing['manual']?'on':'off'),TldFacts::accountHistory($server)[0]['change'],'The Customer can renew early switch is named, not Edit renewal schedule');
app()->instance(StaffSettingsWrites::class,$writes);
$audit=static fn()=>collect(Review::historyRows(App\Models\Server::findOrFail($server)))->last();
Carbon\Carbon::setTestNow($now->modify('+1 minute'));
fixtureSaveReminders($u, $server, false, '1,7,30,60', '3', 'Turned off');
$first=TldFacts::accountHistory($server)[0];
$entry=$audit();
same([true,false,$u->id],[$entry['before']['reminders']['enabled'],$entry['after']['reminders']['enabled'],$entry['actor_id']],'History records who stopped reminder emails');
// A days-only change keeps the switch and lists the old and new days.
Carbon\Carbon::setTestNow($now->modify('+2 minutes'));
fixtureSaveReminders($u, $server, false, '1,7,30', '3,10', 'Shorter schedule');
$schedule=TldFacts::accountHistory($server)[0];
$entry=$audit();
same([[1,7,30,60],[3],[1,7,30],[3,10]],[$entry['before']['reminders']['before'],$entry['before']['reminders']['after'],
    $entry['after']['reminders']['before'],$entry['after']['reminders']['after']],'History retains both reminder schedules');
expect(str_ends_with($schedule['reason'],'Shorter schedule'),'It keeps the reason');
// Back-to-back system runs read as one row.
$rows=[['time'=>'2026-11-10T04:10:03+00:00','change'=>'Prices published','reason'=>'.org: Prices recalculated using the current pricing and sales settings.','by'=>'System','tld'=>'org'],
    ['time'=>'2026-11-10T04:10:02+00:00','change'=>'Prices published','reason'=>'.net: Prices recalculated using the current pricing and sales settings.','by'=>'System','tld'=>'net'],
    ['time'=>'2026-11-10T04:10:01+00:00','change'=>'Prices published','reason'=>'.com: Prices recalculated using the current pricing and sales settings.','by'=>'System','tld'=>'com'],
    ['time'=>'2026-11-10T04:09:00+00:00','change'=>'Price freshness changed','reason'=>'Staff change','by'=>'Staff #1']];
same([['time'=>'2026-11-10T04:10:03+00:00','change'=>'Prices published for 3 TLDs','reason'=>'.com, .net and .org: Prices recalculated using the current pricing and sales settings.','by'=>'System'],$rows[3]],TldFacts::group($rows),'Three system rows fold into one with a count, and the staff row stays near the top');
// Runs a day apart stay separate rows, even with no other row between them.
$daily=[['time'=>'2026-11-10T04:10:00+00:00','change'=>'Prices published','reason'=>'.com: Prices recalculated using the current pricing and sales settings.','by'=>'System','tld'=>'com'],
    ['time'=>'2026-11-09T04:10:00+00:00','change'=>'Prices published','reason'=>'.com: Prices recalculated using the current pricing and sales settings.','by'=>'System','tld'=>'com']];
same([[...array_diff_key($daily[0],['tld'=>1])],[...array_diff_key($daily[1],['tld'=>1])]],TldFacts::group($daily),'Daily system runs stay separate rows');
// Runs stop at staff rows, other system kinds, or rows without a TLD.
$staff=[...$rows[3],'time'=>'2026-11-10T04:10:02+00:00'];
foreach([[$rows[0],$staff,$rows[2]],[$rows[0],[...$rows[1],'change'=>'Prices synced'],$rows[2]],[$rows[0],array_diff_key($rows[1],['tld'=>1]),$rows[2]]] as $separate){
    $expected=array_map(fn($r)=>array_diff_key($r,['tld'=>1]),$separate);
    same($expected,TldFacts::group($separate),'An intervening row ends the system run');
}
// Mixed audit sources sort by instant; a raw invalid time stays readable at the end.
$account=App\Models\Server::findOrFail($server);
foreach(['2026-11-10 01:30:00-05:00'=>'Synthetic newest','2026-11-10T06:00:00Z'=>'Synthetic oldest','zz-invalid-time'=>'Synthetic invalid'] as $at=>$action){
    $entry=['key'=>'synthetic-'.$action,'at'=>$at,'action'=>$action,'phase'=>'completed','actor_id'=>$u->id,'reason'=>'Readable retained detail','input'=>[],'before'=>[],'after'=>[]];
    Illuminate\Support\Facades\DB::table('domains_events')->insert(['subject_type'=>'server','subject_id'=>$server,'kind'=>'staff_settings','actor_id'=>$u->id,'details'=>Illuminate\Support\Facades\Crypt::encryptString(json_encode($entry))]);
}
$history=TldFacts::accountHistory($server);
$selected=array_values(array_filter($history,fn($r)=>str_starts_with($r['change'],'Synthetic ')||$r['change']===$first['change']));
$panel=\Filament\Facades\Filament::getCurrentPanel();
Illuminate\Support\Facades\Route::name('filament.admin.')->prefix($panel->getPath())->group(fn()=>\Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarHistory::registerRoutes($panel));
app('router')->getRoutes()->refreshNameLookups();
$reminder=Illuminate\Support\Facades\DB::table('domains_events')->where('subject_type','server')->where('subject_id',$server)->where('kind','staff_settings');
$last=(clone $reminder)->orderByDesc('id')->first();
foreach(['broken ciphertext',Illuminate\Support\Facades\Crypt::encryptString('null')] as $unreadable){
    (clone $reminder)->where('id',$last->id)->update(['details'=>$unreadable]);
    same(null,TldFacts::accountHistory($server),'An unreadable event makes the history unreadable');
    \Livewire\Livewire::actingAs($u)->test(\Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarHistory::class,['account'=>$server])
        ->assertSee(\Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions::UNREADABLE)->assertDontSee('No changes yet');
}
(clone $reminder)->where('id',$last->id)->update(['details'=>$last->details]);
same(['Synthetic newest','Synthetic oldest',$first['change'],'Synthetic invalid'],array_column($selected,'change'),'Parsed event times sort newest first with invalid times last');
same(['zz-invalid-time','Readable retained detail'],[$selected[3]['time'],$selected[3]['reason']],'Invalid audit time retains its details');
$nativeSuccessful=true;echo "Staff account history names passed\n";
