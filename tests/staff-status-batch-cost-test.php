<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Offline query counts, not a latency benchmark.
// Staff status for a page of 200 domains (the Services list batch, the Domains list and its Needs attention filter) reads a fixed
// number of queries, however long each request's attempt history and however many stopped syncs retry daily.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/staff-panel.php';
require_once __DIR__.'/Support/stored-waits.php';
use App\Models\Invoice;
use Illuminate\Support\Facades\{Auth, DB, Schema};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ListDomains;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ListOperations;
use Paymenter\Extensions\Servers\Domains\Admin\Support\NavigationCount;
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{HoldingReadRetry, ObservationRecords};
use Paymenter\Extensions\Servers\Domains\Holding\Retention\{DepartureChecks, HoldingDeparture};
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Presentation\RecordFamilies;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionAttempt, OperationAttempts, OperationEvent, Operations, OperationWriter, StepKey, Transition};
use Paymenter\Extensions\Servers\Domains\Contracts\Reads;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{OperationQueries, RequestFacts};
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\{DomainDecisions, DomainQueries, StaffDomainInputs, StaffDomainSync};

$instant=new DateTimeImmutable(NATIVE_FIXTURE_INSTANT);
staffPanel(); [$namesilo, $seed]=staffData();
// The viewer may confirm a departure, so a list that read its money for each row would show here.
$viewer=staffUser([Staff::VIEW,'admin.domains.manage',HoldingDeparture::PERMISSION]); Auth::setUser($viewer);
Schema::disableForeignKeyConstraints();
// Reads run and retry daily only while Orders are on.
Account::whereIn('server_id',[$seed->server_id,$namesilo->server_id])->update(['processing_enabled'=>true]);
$n=0;
$request=static function(Domain $d, string $action, string $state, ?string $code=null, array $extra=[]) use ($seed, &$n): Operation {
    $n++;
    $op=$seed->operations()->sole()->replicate()->fill(['domain_id'=>$d->id,'service_id'=>$d->service_id,'authority_generation'=>$d->authority_generation,
        'server_id'=>$d->server_id,'registrar_key'=>$d->registrar_key,'account_fingerprint'=>$d->account_fingerprint,
        'operation_key'=>'batch-request-'.$n,'action'=>$action,'state'=>$state,'safe_code'=>$code,'policy'=>[],'payload'=>[],'cost'=>[],...MoneyFacts::blank(),...$extra]);
    $op->save(); return $op;
};
// The list sorts by name: the requests and stopped syncs come first, on its first page of 100.
$domains=0;
$domain=static function(string $group, string $status, ?string $action=null, ?string $state=null, ?string $code=null, ?Domain $from=null) use ($seed, $request, &$domains): Domain {
    $domains++; $label='batch-'.$group.'-'.str_pad((string)$domains,3,'0',STR_PAD_LEFT);
    $d=($from??$seed)->replicate()->fill(['domain'=>$label.'.example.com','sld'=>$label,'service_id'=>3000+$domains,'status'=>$status]); $d->save();
    DB::table('services')->insert(['id'=>$d->service_id,'user_id'=>$d->user_id,'order_id'=>1,'product_id'=>1,'plan_id'=>1,'status'=>'active','quantity'=>1,'price'=>'5.00','currency_code'=>'USD']);
    if ($action) { $request($d,$action,$state,$code); }
    return $d->fresh();
};
// A paid order the worker tried and released again and again before sending, as a rate-limited order does on the demo.
$at=$instant->modify('-20 days');
$retried=static function(Operation $op, int $times) use (&$at): void {
    for ($i=0;$i<$times;$i++) {
        $start=$at; $at=$at->modify('+10 minutes');
        DB::transaction(static function() use ($op,$start): void {
            $token=OperationWriter::at($start)->claim((int)$op->id,AcquisitionAttempt::key($op->action),$start->modify('+300 seconds'),['digest'=>hash('sha256',$op->operation_key),'funding'=>[]]);
            same(Transition::Applied,OperationWriter::at($start->modify('+60 seconds'))->releasePreSeal($token),'Fixture: the attempt is released unsent');
        });
    }
};
$paid=static function(Operation $op): void {
    $invoice=Invoice::withoutEvents(fn()=>Invoice::create(['user_id'=>$op->domain->user_id,'currency_code'=>'USD','status'=>'paid','due_at'=>now()]));
    $op->forceFill(['invoice_id'=>$invoice->id])->saveQuietly();
};
// A stopped sync: a failed read or timeout past the quick retries reads again daily by itself; read_unavailable needs staff.
$due=Carbon\CarbonImmutable::now()->getTimestamp()+86400;
$stopped=static function(Domain $d, string $code, array $extra=[]) use ($due): void {
    DB::table('domains_observation_work')->insert(['server_id'=>$d->server_id,'account_fingerprint'=>$d->account_fingerprint,'domain_id'=>$d->id,
        'generation'=>$d->authority_generation,'due_at'=>$due,'safe_code'=>$code,'tries'=>HoldingReadRetry::LIMIT,...$extra]);
};

// Requests with history: paid registrations queued again after released tries, held ones staff must check, renewals.
$histories=[];
foreach (range(1,6) as $i) { $d=$domain('a','registration_pending','register','queued'); $op=$d->latestAcquisition; $paid($op); $histories[]=$op; }
foreach (range(1,3) as $i) {
    $d=$domain('a','registration_pending','register','held','staff_review_required'); $op=$d->latestAcquisition; $paid($op); $histories[]=$op;
    ObligationAlerts::record($d,'operation_review',$instant->getTimestamp(),(int)$op->id);
}
foreach ($histories as $op) { $retried($op,2); }
// NameSilo orders held at the contact step, whose saved step the release checks read again and again.
$contacts=[];
foreach (range(1,2) as $i) {
    $d=$domain('a','registration_pending','register','held','processing',$namesilo); $op=$d->latestAcquisition; $paid($op); $retried($op,1);
    // The contact step names its order's claim as the worker does.
    $parent=Operation::withAcquisitionStep()->findOrFail($op->id)->acquisitionAttempt()->claimKey();
    DB::transaction(static fn()=>OperationWriter::at($at)->claim((int)$op->id,StepKey::profile(),$at->modify('+300 seconds'),['payload_digest'=>hash('sha256','contacts-'.$op->id),'parent_claim'=>$parent]));
    $contacts[]=$op;
}
// Renewals billed and not yet paid: each on its own pending invoice line, after an earlier renewal that completed.
foreach (range(1,6) as $i) {
    $d=$domain('a','active','transfer','succeeded'); $request($d,'renew','succeeded');
    $invoice=Invoice::withoutEvents(fn()=>Invoice::create(['user_id'=>$d->user_id,'currency_code'=>'USD','status'=>'pending','due_at'=>now()]));
    $line=$invoice->items()->create(['quantity'=>1,'price'=>'15.00','description'=>'Renewal']);
    $op=$request($d,'renew','queued',extra:['invoice_id'=>$invoice->id,'invoice_item_id'=>$line->id,'funding_basis'=>'paid_invoice','base_expires_at'=>$d->provider_expires_at->format('Y-m-d')]);
    Operations::apply($op,OperationEvent::Wait);
    StoredWait::unpaid($op,'pending')->check('Fixture: the renewal waits for its unpaid invoice');
}
// Stopped syncs: a failed read and a timeout retry daily, three need staff, and five more start retrying later. Each retry but the timeout still
// has the alert an earlier inspection raised.
$retrying=[$domain('b','active','transfer','succeeded'),$domain('b','active','transfer','succeeded')];
$stopped($retrying[0],'read_failed'); $stopped($retrying[1],'read_deadline');
ObligationAlerts::record($retrying[0],'observation_review',$instant->getTimestamp());
$needStaff=array_map(fn()=>$domain('b','active','transfer','succeeded'),range(1,3));
foreach ($needStaff as $d) { $stopped($d,'read_unavailable'); }
$later=array_map(fn()=>$domain('b','active','transfer','succeeded'),range(1,5));
// No expiry date: one has an unconfirmed request, for which the list reads its account's paid orders once. The others get an open request later.
$undated=array_map(fn()=>$domain('b','active','transfer','succeeded'),range(1,5));
$request($undated[0],'nameservers','uncertain');
DB::table('domains_domains')->whereIn('id',array_map(fn(Domain $d)=>$d->id,$undated))->update(['provider_expires_at'=>null]);
// Later the registrar stops listing these, and the stopped sync's alert leads.
$gone=array_map(fn()=>$domain('b','active','transfer','succeeded'),range(1,2));
// The rest of the page: ordinary active domains.
while ($domains<200) { $domain('z','active','transfer','succeeded'); }
$page=static fn()=>Domain::where('domain','like','batch-%')->with(['latestAcquisition'=>fn($q)=>$q->withAcquisitionStep()])->orderBy('id')->get();
same(200,$page()->count(),'Fixture: one batch of 200 domains');

// Queries, what the read gave, and how many read a contact step.
$count=static function(Closure $run): array {
    DB::flushQueryLog(); DB::enableQueryLog();
    try { $out=$run(); $log=DB::getQueryLog(); return [count($log),$out,count(array_filter($log,fn(array $q)=>in_array('contact_profile',$q['bindings'],true)&&!str_contains($q['query'],'has_acquisition_step')))]; }
    finally { DB::disableQueryLog(); DB::flushQueryLog(); }
};
// As DomainQueries reads it: the page's inputs once, then each domain's status.
$batch=static function() use ($page): array {
    $domains=$page(); $inputs=StaffDomainInputs::for($domains); $out=[];
    foreach ($domains as $d) { $out[$d->id]=DomainDecisions::status($d,$inputs[$d->id]); }
    return $out;
};
$list=static function() use ($viewer): array {
    NavigationCount::forget('requests'); // Every list pays for the tab's count, which a page otherwise keeps for a minute.
    $page=Livewire::actingAs($viewer)->test(ListDomains::class)->update(updates:['tableSearch'=>'batch-','tableRecordsPerPage'=>100])->assertSuccessful();
    $columns=$page->instance()->getTable()->getColumns(); $out=[];
    foreach ($page->instance()->getTableRecords() as $d) { $out[$d->id]=[$columns['status']->record($d)->getState(),$columns['note']->record($d)->getState()]; }
    return $out;
};
$attention=static fn()=>DomainQueries::alerting(Domain::query()->where('domain','like','batch-%'))->orderBy('id')->pluck('id')->all();
// A host's services list: the same page by service, with the short note.
$services=$page()->pluck('service_id')->all();
$notes=static fn()=>Reads::staffServiceStatuses($services,notes:true);
$measure=static function() use ($count,$batch,$notes,$list,$attention): array {
    $batch(); $notes(); // Warm framework caches once, as a page draw does.
    return ['batch'=>$count($batch),'notes'=>$count($notes),'list'=>$count($list),'attention'=>$count($attention)];
};

$short=$measure();
// With a subquery for the corrected registrations MariaDB read every request, also on a page with no alert on a request.
$subqueries=static function(array $domains): int {
    $page=Domain::whereKey(array_map(fn(Domain $d)=>$d->id,$domains))->with(['latestAcquisition'=>fn($q)=>$q->withAcquisitionStep()])->get();
    DB::flushQueryLog(); DB::enableQueryLog();
    try { StaffDomainInputs::for($page); return count(array_filter(DB::getQueryLog(),fn(array $q)=>in_array('contact_profile',$q['bindings'],true)&&str_contains($q['query'],'"domain_id" in (select'))); }
    finally { DB::disableQueryLog(); DB::flushQueryLog(); }
};
same([0,0],[$subqueries($later),$subqueries([$histories[6]->domain])],'The request query names its domains, with and without an alert on a request');
// Longer histories and more daily retries: every request tried again ten times, five more syncs stopped and retrying, four open requests on domains without an expiry date, two suspected departures.
foreach ($histories as $op) { $retried($op,10); }
foreach ($later as $d) { $stopped($d,'read_failed'); ObligationAlerts::record($d,'observation_review',$instant->getTimestamp()); }
foreach ([['renew','queued'],['renew','held'],['nameservers','queued'],['nameservers','uncertain']] as $i=>[$action,$state]) { $request($undated[$i+1],$action,$state); }
foreach ($gone as $d) {
    $d->update(['observation'=>[...$d->observation??[],'renewal_ownership'=>['identity'=>ObservationRecords::identity($d),'owned'=>false,'at'=>$instant->format(DATE_ATOM)]]]);
    same(true,DepartureChecks::suspected($d->fresh()),'Fixture: the domain may have left the account');
    $stopped($d,'read_unavailable'); ObligationAlerts::record($d,'observation_review',$instant->getTimestamp());
}
$long=$measure();
$queries=static fn(array $m)=>array_map(fn(array $r)=>$r[0],$m);
echo 'Staff status batch queries for 200 domains: '.json_encode(['short history'=>$queries($short),'long history'=>$queries($long),'contact step reads'=>$long['batch'][2]])."\n";
same(count(array_unique($services)),count($long['notes'][1]),'Fixture: every service has its status and note');
expect($long['notes'][0]<=$long['batch'][0]+4,'Notes cost a few reads a batch, not one a row: '.$long['notes'][0].' beside '.$long['batch'][0]);
same(100,count($long['list'][1]),'Fixture: the list draws a page of 100');
$ids=static fn(array $domains)=>array_map(fn(Domain $d)=>$d->id,$domains); $daily=$ids([...$retrying,...$later]);
$own=[]; foreach ($page() as $d) { $own[$d->id]=HoldingReadRetry::status($d)['read_retry_at']; }
same(array_fill_keys($daily,$due),array_filter($own),'Fixture: seven syncs read again daily, each at its own next check');
same([],array_intersect($daily,$long['attention'][1]),'A daily retry is not in Needs attention');
same([],array_diff($ids($needStaff),$long['attention'][1]),'A stop that needs staff is');
same($queries($short),$queries($long),'Status reads do not grow with request history, daily sync retries, suspected departures or their saved alerts');
$shared=static fn(int $id)=>RecordFamilies::read(Domain::findOrFail($id),$instant);
same('read_deadline',$shared($retrying[1]->id)['failure_code'],'The timeout keeps its own code');
foreach ($daily as $id) { same($shared($id)['read_cause'],$long['list'][1][$id][1],'The list gives the reason the domain and customer pages give'); }
// One ProfileAttempt::load per order reads the step twice (the step, then its latest attempt).
expect($long['batch'][2]<=2*count($contacts),'Each order\'s contact step is read once per page, actual step queries: '.$long['batch'][2]);
// What is left is read per open request (its holding and account for the release check), never per domain or per attempt.
expect($long['batch'][0]<=140,'Staff status for 200 domains reads at most 140 queries, actual: '.$long['batch'][0]);

// The batch says what each domain's own read says. Without an expiry date only its own page names the request.
$fresh=[]; foreach ($page() as $d) { $fresh[$d->id]=DomainDecisions::status($d->fresh()); }
$open=array_flip($ids($undated));
same(array_diff_key($fresh,$open),array_diff_key($long['batch'][1],$open),'The page batch gives each domain the status its own read gives');
// A request's send history read for the page decides as a read of that request alone.
$requests=Operation::withAcquisitionStep()->whereIn('id',array_map(fn(Operation $op)=>$op->id,[...$histories,...$contacts]))->get()->all();
Operation::loadAcquisitionAttempts($requests,sends:true);
foreach ($requests as $op) {
    $paged=OperationAttempts::purchaseSend($op); $own=OperationAttempts::purchaseSend(Operation::withAcquisitionStep()->findOrFail($op->id));
    expect($own->state===$paged->state&&$own->latest?->token==$paged->latest?->token,'Request #'.$op->id.' reads the same send decision from the page ledger');
}
// The count asks SQL which domains can need staff. One domain per cause: it must name exactly those each domain's own rule does.
$raw=static fn(Domain $d, array $values)=>DB::table('domains_domains')->where('id',$d->id)->update($values);
$observed=static fn(Domain $d, array $facts)=>$d->fresh()->update(['observation'=>[...$d->observation,...$facts]]);
$held=static fn(Domain $d)=>['record_hold'=>['identity'=>ObservationRecords::identity($d),'reason'=>'caa_unsupported','at'=>$instant->format(DATE_ATOM)]];
$causes=[]; $cause=static function(string $name, string $status='active', ?string $action=null, ?string $state=null, ?string $code=null) use (&$causes,$domain): Domain
    { return $causes[$name]=$domain('cause',$status,$action,$state,$code); };
$cause('unknown status','not_a_status');
$cause('held order','registration_pending','register','held','staff_review_required');
$raw($cause('import'),['provenance'=>'adoption_pending']);
$raw($cause('past expiry'),['provider_expires_at'=>now()->subDays(2)->format('Y-m-d')]);
$raw($cause('no expiry'),['provider_expires_at'=>null]);
ObligationAlerts::record($cause('open alert'),'unknown_price',$instant->getTimestamp());
$raw($cause('no account','cancelled'),['account_fingerprint'=>str_repeat('0',64)]);
$stopped($cause('stopped sync'),'read_unavailable');
$observed($d=$cause('held records'),$held($d));
$observed($d=$cause('not in the account'),['renewal_ownership'=>['identity'=>ObservationRecords::identity($d),'owned'=>false,'at'=>$instant->format(DATE_ATOM)]]);
$raw($cause('unreadable'),['observation'=>'not-encrypted']);
foreach (['held','uncertain'] as $state) { $d=$cause('renewal '.$state); $request($d,'renew',$state,extra:['base_expires_at'=>$d->provider_expires_at->format('Y-m-d')]); }
$cause('refused order','registration_rejected','register','rejected','refund_approved');
$d=$cause('closed order with money','cancelled'); $request($d,'register','rejected','acquisition_cancelled_unpaid',['return_to'=>'late']);
$request($queued=$domain('quiet','active'),'renew','queued',extra:['base_expires_at'=>$queued->provider_expires_at->format('Y-m-d')]);
$quiet=[$queued,$domain('quiet','cancelled'),$domain('quiet','transfer_rejected','transfer','rejected'),$domain('quiet','registration_rejected','register','rejected','registration_provider_rejected')];
// A replacement finishes the current cycle. The older hold must not put it back on the list.
$quiet[]=$replaced=$domain('quiet','active');
$cycle=['base_expires_at'=>$replaced->provider_expires_at->format('Y-m-d')];
$request($replaced,'renew','held',extra:$cycle);
$request($replaced,'renew','succeeded',extra:$cycle);
// A later entry for an earlier expiry cannot hide a current hold.
$held=$causes['renewal held'];
$past=$request($held,'renew','succeeded',extra:['base_expires_at'=>$held->provider_expires_at->subYear()->format('Y-m-d')]);
$expected=$listed=[];
$all=Domain::with('latestAcquisition')->orderBy('id')->get();
$pastLoaded=false;
Operation::retrieved(static function(Operation $op)use($past,&$pastLoaded):void{ if ($op->id===$past->id) { $pastLoaded=true; } });
$listInputs=StaffDomainInputs::for($all);
expect(!$pastLoaded,'The list leaves past renewals without linked alerts in history');
foreach ($all as $d) {
    $sync=StaffDomainSync::sync($d); $missing=DomainDecisions::account($d)===null;
    if (DomainDecisions::act(DomainDecisions::status($d->fresh()),$sync,$missing,$d)) { $expected[$d->id]=$d->domain; }
    if (DomainDecisions::act(DomainDecisions::status($d,$listInputs[$d->id]),$sync,$missing,$d)) { $listed[$d->id]=$d->domain; }
}
same([],array_keys(array_filter($causes,fn(Domain $d)=>!isset($expected[$d->id]))),'Fixture: every cause needs staff');
same([],array_intersect($ids($quiet),array_keys($expected)),'Fixture: resolved requests need no one');
same($expected,$listed,'The staff list names the same domains as individual reads');
same($expected,DomainQueries::alerting(Domain::query())->orderBy('id')->pluck('domain','id')->all(),'The count names the same domains as individual reads');
// Two hundred more healthy domains, each with replaced sync work of an earlier phase, get two more pages of reads and none of their requests is loaded.
$loaded=0; app('events')->listen('eloquent.retrieved: '.Operation::class,static function() use (&$loaded): void { $loaded++; });
// Every opened saved read is counted: a model opens an encrypted field once, and again only once it holds another text.
$opened=new class(app('encrypter')->getKey(),config('app.cipher')) extends Illuminate\Encryption\Encrypter {
    public int $times=0;
    public function decrypt($payload,$unserialize=true) { $this->times++; return parent::decrypt($payload,$unserialize); }
};
Domain::encryptUsing($opened);
$alerts=static function() use ($count,&$loaded,$opened): array { $loaded=$opened->times=0; [$queries,$found]=$count(static fn()=>DomainQueries::openAlertCount(Domain::query())); return [$queries,$found,$loaded,$opened->times]; };
$before=$alerts();
for ($i=0;$i<200;$i++) { $healthy=$domain('z','active','transfer','succeeded'); $stopped($healthy,'superseded',['phase'=>'earlier']); }
$after=$alerts();
same([$before[1],$before[2]],[$after[1],$after[2]],'Healthy domains load no requests for the count: '.json_encode([$before,$after]));
expect($after[0]-$before[0]<=2*3,'Healthy domains add one page of reads for each hundred: '.json_encode([$before,$after]));
same(200,$after[3]-$before[3],'The count opens each healthy domain\'s saved read once: '.json_encode([$before,$after]));
echo 'Alert count queries, alerts and loaded requests: '.json_encode([$before,$after])."\n";
// 150 domains whose alert names a held request, each after twenty finished changes. The count holds one batch of domains, and no finished change.
$flagged=Domain::where('domain','like','batch-z-%')->orderBy('id')->limit(150)->get();
$row=static fn(Domain $d,string $key,string $state)=>['domain_id'=>$d->id,'service_id'=>$d->service_id,'operation_key'=>$key,'action'=>'nameservers','state'=>$state]+array_diff_key($queued->operations()->firstOrFail()->getAttributes(),['id'=>1]);
$rows=[]; foreach ($flagged as $d) { for ($i=0;$i<20;$i++) { $rows[]=$row($d,'finished-'.$d->id.'-'.$i,'succeeded'); } $rows[]=$row($d,'stuck-'.$d->id,'held'); }
foreach (array_chunk($rows,300) as $some) { DB::table('domains_operations')->insert($some); }
$stuck=DB::table('domains_operations')->where('operation_key','like','stuck-%')->pluck('id','domain_id');
foreach ($flagged as $d) { ObligationAlerts::record($d,'operation_review',$instant->getTimestamp(),(int)$stuck[$d->id]); }
unset($rows,$d);
$alive=new WeakMap; $most=$finished=0;
app('events')->listen('eloquent.retrieved: '.Domain::class,static function(string|Domain $d,array $with=[])use($alive,&$most):void { $alive[$d instanceof Domain?$d:$with[0]]=true; $most=max($most,count($alive)); });
Operation::retrieved(static function(Operation $op)use(&$finished):void { if (str_starts_with($op->operation_key,'finished-')) { $finished++; } });
$named=DomainQueries::alerting(Domain::query())->pluck('id')->map(intval(...))->all();
same([],array_diff($ids($flagged->all()),$named),'Every domain with a held request is counted');
expect($most<=100,'The count holds at most one batch of domains at once, actual: '.$most);
same(0,$finished,'The count leaves finished changes in the database');
// However often a page reads a saved field, it is opened once; a changed or refreshed field reads its new text.
$saved=static fn(string $probe)=>DB::table('domains_domains')->where('id',$queued->id)->update(['observation'=>Domain::currentEncrypter()->encrypt(json_encode(['probe'=>$probe]),false)]);
$saved('first'); $read=Domain::findOrFail($queued->id); $opened->times=0;
same(['first','first','first'],[$read->observation['probe'],$read->observation['probe'],$read->observation['probe']],'A saved field reads the same each time');
same(1,$opened->times,'A model opens a saved field once however often it is read');
$read->observation=['probe'=>'changed']; same('changed',$read->observation['probe'],'A changed field reads its new value');
$saved('elsewhere'); same('elsewhere',$read->refresh()->observation['probe'],'A refreshed field reads what another writer saved');
same(3,$opened->times,'Each new text is opened once');
// Registrar requests: unsent orders at two sizes, half of them tried before. Each still reads its holding for the release check, and nothing else.
$orders=static function(string $group, string $action, string $state, ?string $code, int $times) use ($domain,$retried,$paid): void {
    for ($i=0;$i<$times;$i++) {
        $op=$domain($group,'registration_pending','register','queued')->latestAcquisition; $op->forceFill(['action'=>$action])->saveQuietly(); $op=$op->fresh();
        if ($i%2===0) { $retried($op,1); }
        $paid($op); DB::table('domains_operations')->where('id',$op->id)->update(['state'=>$state,'safe_code'=>$code]);
    }
};
$requestList=static function(string $group) use ($count,$viewer): array {
    $page=Livewire::actingAs($viewer)->test(ListOperations::class);
    [$queries]=$count(static fn()=>$page->update(updates:['tableSearch'=>'batch-'.$group.'-','tableRecordsPerPage'=>100])->assertSuccessful());
    $column=$page->instance()->getTable()->getColumns()['note']; $notes=[];
    foreach ($page->instance()->getTableRecords() as $op) { $notes[$op->id]=$column->record($op)->getState(); }
    return [$queries,$notes];
};
Account::query()->update(['processing_enabled'=>false]); $off=OperationQueries::ordersOffAccounts();
foreach (['queued'=>['register','queued',null,4],'stopped'=>['register','held','processing',4],'nocode'=>['transfer','held','processing',0],'funds'=>['register','held','registrar_balance_insufficient',0]] as $group=>[$action,$state,$code,$holding]) {
    $orders($group,$action,$state,$code,2); [$few]=$requestList($group);
    $orders($group,$action,$state,$code,6); [$many,$notes]=$requestList($group);
    same(8,count($notes),'Fixture: the list draws every '.$group.' order');
    expect($many-$few<=6*$holding,'Six more '.$group.' orders read at most '.$holding.' queries each: '.json_encode([$few,$many]));
    $own=[]; foreach (array_keys($notes) as $id) { $op=Operation::findOrFail($id); $own[$id]=RequestFacts::reason($op,OperationQueries::ordersOff($op,$off),accounts:$off); }
    same($own,$notes,'The list says what each '.$group.' order\'s own read says');
}
echo "Staff status batch: a fixed query count per 200 domains, the same words as each domain's own read.\n";
$nativeSuccessful=true;
