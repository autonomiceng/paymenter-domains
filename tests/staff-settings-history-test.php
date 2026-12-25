<?php
// Indexed replay and bounded encrypted history; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';require __DIR__.'/Support/staff-tlds.php';
use App\Models\{Server,Setting};
use Illuminate\Support\Facades\{Auth,Crypt,DB,Schema};
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\TldFacts;
use Paymenter\Extensions\Servers\Domains\Installation\Installation;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions;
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
// Old archive corruption must not be decrypted by the write or recent-history display.
function seedArchives(array $row,int $from,int $through): void
{
    for($i=$from;$i<=$through;$i++){
        foreach(['staff_settings','reminders'] as $family){DB::table(Audit::TABLE)->insert([...$row,'kind'=>$family,'notice_key'=>bin2hex(random_bytes(32))]);}
    }
}
$retrieved=0;
Setting::retrieved(static function(Setting $s)use(&$retrieved):void {if($s->encrypted){$retrieved++;}});
function historyCost(callable $run,int &$reads): array
{
    nextRequest();$reads=0;DB::enableQueryLog();DB::flushQueryLog();$run();$queries=DB::getQueryLog();DB::disableQueryLog();
    return [count($queries),$reads];
}
function validatedHistory(int $serverId,?int $tldId,int $actorId): array
{
    $rows=TldFacts::history($serverId,$tldId);
    expect(is_array($rows),'History projection is readable');
    expect($rows!==[],'History projection contains seeded audit evidence');
    same('Retain synthetic audit evidence',$rows[0]['reason'],'History preserves the seeded reason');
    same('Default pricing changed',$rows[0]['change'],'History projects the seeded change');
    same('Staff #'.$actorId,$rows[0]['by'],'History projects the seeded actor');
    expect(!str_contains(json_encode($rows,JSON_THROW_ON_ERROR),'unavailable'),'History projection contains no unavailable state');
    expect(count($rows)<=2*Review::HISTORY_LIMIT,'Validated history projection has a bounded row count');
    return $rows;
}
// Staff who can see users read a name. Others keep the number.
$names=staffUser([Staff::VIEW,'admin.users.view']);$u->update(['first_name'=>'Tess','last_name'=>'Tld']);Auth::setUser($names);
same('Tess Tld',TldFacts::history($server->id,$t->id)[0]['by'],'History names the staff member');
Auth::setUser($u);
seedArchives($prototype,1,10);
$writeTen=historyCost(fn()=>$review()->local(static fn()=>null),$retrieved);
$readTen=historyCost(fn()=>validatedHistory($server->id,$t->id,$u->id),$retrieved);
$nativeLoad=static fn()=>DB::transaction(fn()=>Server::whereKey($server->id)->lockForUpdate()->firstOrFail()->settings()->lockForUpdate()->get());
$nativeTen=historyCost($nativeLoad,$retrieved);
seedArchives($prototype,11,500);
$writeMany=historyCost(fn()=>$review()->local(static fn()=>null),$retrieved);
$readMany=historyCost(fn()=>validatedHistory($server->id,$t->id,$u->id),$retrieved);
$nativeMany=historyCost($nativeLoad,$retrieved);
same($nativeTen,$nativeMany,'Native full-settings locked loads do not grow with either archive family');
same($writeTen,$writeMany,'10 versus 500 archives have constant write queries and setting decrypts');
same($readTen,$readMany,'10 versus 500 archives have constant display queries and setting decrypts');
same(0,$readMany[1],'History reads no encrypted native settings');
DB::table(Audit::TABLE)->where('id',DB::table(Audit::TABLE)->where('kind','staff_settings')->min('id'))->update(['details'=>'broken old ciphertext']);
$review()->local(static fn()=>null);
validatedHistory($server->id,null,$u->id);
$current=DB::table(Audit::TABLE)->where('subject_type','server')->where('subject_id',$server->id)->where('kind','staff_settings')->where('id',DB::table(Audit::TABLE)->where('subject_type','server')->where('subject_id',$server->id)->where('kind','staff_settings')->max('id'));$ciphertext=(clone $current)->value('details');
expect(is_string($ciphertext)&&$ciphertext!=='','Current encrypted history has raw ciphertext to restore');
try{
    same(1,$current->update(['details'=>'broken current ciphertext']),'Current history ciphertext is corrupted');
    $unreadable=TldFacts::history($server->id,$t->id);
    same(null,$unreadable,'Corrupt current history returns strict null');
    tldPanel();
    Livewire\Livewire::actingAs($u)->test(Paymenter\Extensions\Servers\Domains\Admin\Resources\TldResource\Pages\ViewTld::class,['record'=>$t->id])->assertSee(DomainDecisions::CHECK_KEY);
}finally{$current->update(['details'=>$ciphertext]);}
same($ciphertext,(clone $current)->value('details'),'Current history restores the exact raw ciphertext');
validatedHistory($server->id,$t->id,$u->id);
expect(count(Review::historyRows($server))<=2*Review::HISTORY_LIMIT,'Both history families have explicit independent entry bounds');
same($stamp,Review::stamp($t->server_id,$t->id),'Audit growth leaves the reviewed state unchanged');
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
// Select the latest batch for the right family, then enforce the entry cap across both batches.
$template=json_decode(Crypt::decryptString($batch->details),true);$template['before']=[];$template['after']=[];
$staffWindow=static fn()=>array_values(array_filter(Review::historyRows($server),static fn($row)=>!in_array($row['action'],['catalogue_feed','catalogue_facts','catalogue_republish','catalogue_sync','Sync TLD prices'],true)));
$rows=static fn($label,$count)=>array_map(static fn($i)=>[...$template,'key'=>$label.$i,'reason'=>$label.$i],range(0,$count-1));
DB::transaction(fn()=>array_map(fn($row)=>Audit::append($server->id,'staff_settings',$row),$rows('latest archive ',60)));
DB::transaction(fn()=>Audit::append($server->id,'reminders',['unrelated'=>'newer reminder archive']));
DB::transaction(fn()=>array_map(fn($row)=>Audit::append($server->id,'staff_settings',$row),$rows('current ',10)));$window=$staffWindow();
same(50,count($window),'History caps the combined batches');same('latest archive 20',$window[0]['reason'],'History uses the newest inserted archive');same('current 9',$window[49]['reason'],'Current batch follows the archive');
DB::transaction(fn()=>array_map(fn($row)=>Audit::append($server->id,'staff_settings',$row),$rows('current ',60)));$window=$staffWindow();
same(50,count($window),'Current batch alone is capped');same('current 10',$window[0]['reason'],'Oldest current entries omitted');
// A TLD history shows its own row changes, with the actual choice and terms, and ignores unrelated account edits.
$base=end($window);
DB::table(Audit::TABLE)->where('subject_type','server')->where('subject_id',$server->id)->delete();
foreach(['org','com'] as $name){
    DB::transaction(fn()=>Review::append($server,[...$base,'key'=>'display-'.$name,'action'=>'Edit TLDs for sale','tld_id'=>null,'reason'=>'','at'=>'2026-10-31T02:00:00+00:00',
        'input'=>['rule_changed'=>false,'changes'=>[],'rows'=>[$name=>['old'=>['choice'=>'sell','longest'=>1,'transfer'=>true],'new'=>['choice'=>null,'longest'=>3,'transfer'=>false]]]] ]));
}
$visible=\Paymenter\Extensions\Servers\Domains\Catalogue\Staff\TldFacts::history($server->id,$t->id);
expect($visible!==null&&str_contains($visible[0]['reason'],'.com: Use default rule; up to 3 years; transfers off'),'TLD history names the effective edit');
expect(!str_contains(json_encode($visible),'.org:'),'Other TLD edits stay out of this history');
same('2026-10-31T02:00:00+00:00',$visible[0]['time'],'History retains the full instant for browser time zones');
// Count-only bulk edits cannot prove that this TLD was unaffected.
foreach([['rule_changed'=>false],['rule_changed'=>true,'rule'=>['mode'=>'only','max_cost'=>null,'years'=>1,'transfers'=>false]]] as $i=>$fields){
    DB::transaction(fn()=>Review::append($server,[...$base,'key'=>'bulk-display-'.$i,'action'=>'Edit TLDs for sale','tld_id'=>null,'reason'=>'','at'=>'2026-11-01T02:00:0'.$i.'+00:00',
        'input'=>$fields+['counts'=>['rows'=>60,'added'=>0,'removed'=>60,'cleared'=>0]]]));
}
$visible=TldFacts::history($server->id,$t->id);
$bulk=array_slice($visible,0,2);
same(['2026-11-01T02:00:01+00:00','2026-11-01T02:00:00+00:00'],array_column($bulk,'time'),'Both account-wide edits appear in this TLD history: '.json_encode($bulk));
// The count-only edit has nothing to say but its unknown scope; the edit that also changed the default says the same.
expect($bulk[1]['reason']!==''&&str_contains($bulk[0]['reason'],$bulk[1]['reason'])&&!str_contains($bulk[0]['reason'].$bulk[1]['reason'],'.com'),'Neither edit claims to know that this TLD was affected');
echo 'History 10/500 archives write '.json_encode([$writeTen,$writeMany]).' / display '.json_encode([$readTen,$readMany])." queries/decrypts\n";
echo 'Native full-settings 10/500 archives '.json_encode([$nativeTen,$nativeMany])." queries/decrypts\n";
echo "Indexed replay, retained unique keys, rollback and bounded recent history passed.\n";$nativeSuccessful=true;
