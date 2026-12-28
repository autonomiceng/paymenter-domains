<?php
// Review keys and retained encrypted history; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';require __DIR__.'/Support/staff-tlds.php';
use App\Models\Server;
use Illuminate\Support\Facades\{Auth,DB,Schema};
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\TldFacts;
use Paymenter\Extensions\Servers\Domains\Installation\Installation;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Domains;
use Paymenter\Extensions\Servers\Domains\Audit\{Audit,EventSchema};
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;
extract(commerceFixture());Carbon\Carbon::setTestNow($now);$t=$tlds[0];
$u=staffUser([Staff::VIEW,Staff::POLICY,Review::permission('default_rule'),Review::permission('publish')]);Auth::setUser($u);
$review=static fn(?string $ticket=null)=>new Review($u->id,$t->server_id,$t->id,'default_rule',$ticket??Review::ticket($u->id,$t->server_id,$t->id,'default_rule',Review::stamp($t->server_id,$t->id)),'Retain synthetic audit evidence');
$unverified=$review();
$inFlight=static function(Review $r):void {DB::transaction(function()use($r):void {$r->lockActor();$r->lockAccounts();$r->check(true);});};
tldRefusal(fn()=>$inFlight($unverified),'Verified in-flight review required.');
$firstTicket=Review::ticket($u->id,$t->server_id,$t->id,'default_rule',Review::stamp($t->server_id,$t->id));
$first=$review($firstTicket);$first->local(static fn()=>null);$stamp=Review::stamp($t->server_id,$t->id);
$server=Server::findOrFail($t->server_id);$batch=DB::table(Audit::TABLE)->where('subject_type','server')->where('subject_id',$server->id)->where('kind','staff_settings')->orderByDesc('id')->first();
$prototype=array_diff_key((array)$batch,['id'=>true]);
$inFlight($first);
$fresh=$review($firstTicket);
tldRefusal(fn()=>$inFlight($fresh),'Verified in-flight review required.');
// Staff who can see users read a name. Others keep the number.
$names=staffUser([Staff::VIEW,'admin.users.view']);$u->update(['first_name'=>'Tess','last_name'=>'Tld']);Auth::setUser($names);
same('Tess Tld',TldFacts::history($server->id,$t->id)[0]['by'],'sale.history: History names the staff member');
Auth::setUser($u);
same('Staff #'.$u->id,TldFacts::history($server->id,$t->id)[0]['by'],'Without user access the same entry shows only the staff number');
tldRefusal(fn()=>$first->local(static fn()=>null),'Review key used.');
$archiveRows=DB::table(Audit::TABLE)->orderBy('id')->get()->toJson();
(new Domains([]))->uninstalled();
$installation = app(Installation::class);
$installation->install();
EventSchema::verify();
tldRefusal(fn()=>$first->local(static fn()=>null),'Review key used.');
same($archiveRows,DB::table(Audit::TABLE)->orderBy('id')->get()->toJson(),'Uninstall and reinstall retain encrypted archive bytes');
$table=Audit::TABLE;
    Schema::rename($table,'retained_audit_fixture');
    try {
        $refused = false;
        try { $installation->install(); } catch (RuntimeException) { $refused = true; }
        expect($refused && !Schema::hasTable($table), 'Missing audit storage refuses reinstall without being recreated');
    } finally {
        Schema::rename('retained_audit_fixture', $table);
    }
EventSchema::verify();
$used=DB::table(Audit::TABLE)->first();
try{DB::table(Audit::TABLE)->insert(array_diff_key((array)$used,['id'=>true]));expect(false,'Duplicate key accepted');}
catch(Illuminate\Database\QueryException){}
$failed=$review();
try{$failed->local(static fn()=>throw new DomainException('Synthetic write failure'));}
catch(DomainException $e){same('Synthetic write failure',$e->getMessage(),'Write failure retained');}
tldRefusal(fn()=>$inFlight($failed),'Verified in-flight review required.');
$failed->local(static fn()=>null); // Failed local transaction rolls key consumption back too.
// A connection test is audited when it starts, when it has a result and when it ends. Staff read one row for each test.
$tester=staffUser([Staff::VIEW,Staff::POLICY,Review::permission('probe')]);Auth::setUser($tester);
$testRows=static function(?string $result,?string $end)use($tester,$server):array {
    $before=count(TldFacts::accountHistory($server->id));
    $r=new Review($tester->id,$server->id,null,'probe',Review::ticket($tester->id,$server->id,null,'probe',Review::stamp($server->id,null)),'');
    $r->local(static fn()=>null,'connection_requested');
    if($result!==null){DB::transaction(static function()use($r,$result):void {$r->lockActor();$r->lockAccounts();$r->check(true);$r->record($result);});}
    if($end!==null){$r->finish($end);}
    $rows=TldFacts::accountHistory($server->id);
    return [count($rows)-$before,$rows[0]['reason']!==''];
};
same([[1,true],[1,true],[1,true],[1,false]],[$testRows('connection_verified','connection_finished'),$testRows('connection_unverified','connection_refused'),$testRows(null,'connection_refused'),$testRows(null,null)],
    'One row for each test: passed, failed, no answer, and one that never ended');
echo "Review keys, staff names, reinstall retention and rollback passed.\n";$nativeSuccessful=true;
