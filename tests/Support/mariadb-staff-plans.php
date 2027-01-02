<?php
// Rows MariaDB reads for the staff domain list, request list and alert counts beside a long history. No registrar calls.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/mariadb-bootstrap.php';
require __DIR__.'/staff-panel.php';
use Filament\Facades\Filament;
use Illuminate\Support\Facades\{Artisan, Auth, DB, Queue, Route};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ListDomains;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ListOperations;
use Paymenter\Extensions\Servers\Domains\Contracts\Reads;
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationSchema;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainQueries;

Artisan::call('migrate',['--force'=>true]);
Queue::fake();
staffPanel(); [,$seed]=staffData(); $panel=Filament::getPanel('admin');
Route::name('filament.admin.')->prefix($panel->getPath())->group(fn()=>RegistrarAccount::registerRoutes($panel));
app('router')->getRoutes()->refreshNameLookups();
Account::query()->update(['processing_enabled'=>true]);

// The domains staff work on: a request in each state the lists single out, with and without an alert.
$live=[];
foreach ([false,true] as $alert) {
    foreach ([['active','register','succeeded'], // The alert count reads later changes that can have corrected this one.
        ['active','renew','held'],['active','renew','uncertain'],['active','nameservers','uncertain'],
        ['registration_pending','register','held','staff_review_required'],['registration_pending','register','queued'],
        ['transfer_pending','transfer','pending','transfer_needs_action'],['registration_rejected','register','rejected','refund_approved']] as $row) {
        [$status,$action,$state,$code]=$row+[3=>null]; $n=count($live)+1;
        $d=$seed->replicate()->fill(['domain'=>"live-$n.example.com",'sld'=>"live-$n",'service_id'=>3000+$n,'status'=>$status]); $d->save();
        $live[]=[$d,$action,$state,$code,$alert];
    }
}
// Their history: 128 finished requests each, so the domains a page lists own nearly every row. An index on the domain
// then saves MariaDB nothing, and only a query that names the few requests it needs avoids the whole table.
const HISTORY=2048;
DB::statement('INSERT INTO domains_operations (domain_id,service_id,server_id,registrar_key,account_fingerprint,authority_generation,operation_key,action,state,created_at)
    SELECT id,service_id,server_id,registrar_key,account_fingerprint,1,CONCAT("old-",id,"-",seq),ELT(1+seq%4,"renew","nameservers","contacts","lock"),"succeeded",NOW()
    FROM domains_domains CROSS JOIN seq_1_to_128 WHERE domain LIKE "live-%" ORDER BY seq,id');
DB::statement('INSERT INTO '.OperationSchema::STEPS.' (operation_id,step_type,sequence) SELECT id,IF(action="renew","renew","management"),1 FROM domains_operations WHERE operation_key LIKE "old-%"');
DB::statement('INSERT INTO '.OperationSchema::ATTEMPTS.' (step_id,ordinal,claim_key,send_state,claimed_at,sealed_at) SELECT s.id,1,MD5(s.id),"sent",NOW(),NOW()
    FROM '.OperationSchema::STEPS.' s JOIN domains_operations o ON o.id=s.operation_id WHERE o.operation_key LIKE "old-%"');
DB::statement('INSERT INTO '.OperationSchema::EVIDENCE.' (operation_id,attempt_id,source,kind,outcome,authority_key,evidence) SELECT s.operation_id,a.id,"reply","reply","accepted",SHA2(a.id,256),"x"
    FROM '.OperationSchema::ATTEMPTS.' a JOIN '.OperationSchema::STEPS.' s ON s.id=a.step_id WHERE a.claim_key=MD5(s.id)');
DB::statement('INSERT INTO domains_obligation_alerts (alert_key,domain_id,generation,code,operation_id,first_seen,last_seen,resolved_at)
    SELECT SHA2(id,256),domain_id,1,"operation_review",id,1,1,2 FROM domains_operations WHERE operation_key LIKE "old-%"');
foreach ($live as $i=>[$d,$action,$state,$code,$alert]) {
    $op=$seed->operations()->sole()->replicate()->fill(['domain_id'=>$d->id,'service_id'=>$d->service_id,'operation_key'=>'live-'.$i,
        'action'=>$action,'state'=>$state,'safe_code'=>$code,'policy'=>[],'payload'=>[],'cost'=>[],...MoneyFacts::blank()]); $op->save();
    if ($alert) { ObligationAlerts::record($d,'operation_review',time(),(int)$op->id); }
}
foreach (['domains_operations',OperationSchema::STEPS,OperationSchema::ATTEMPTS,OperationSchema::EVIDENCE,'domains_obligation_alerts'] as $table) {
    expect(DB::table($table)->count()>=HISTORY,'Fixture: '.$table.' holds a history');
    DB::select('ANALYZE TABLE '.$table); // Plans follow saved statistics, so take them once the rows are in.
}

// Queries that need every request, by page, as exact SQL. Another has to be added here with its reason.
// The Type filter lists the kinds of request there are.
$types='select distinct action from domains_operations';
// The unfiltered list's pager shows how many requests there are. MariaDB reads them through the domain index, a few for each domain.
$total='select count(*) as aggregate from domains_operations where exists (select * from domains_domains where domains_operations.domain_id = domains_domains.id'
    .implode('',array_map(static fn(string $key)=>" and domains_domains.$key = domains_operations.$key",['service_id','server_id','registrar_key','account_fingerprint','authority_generation'])).')';
$whole=['request list'=>[$types,$total],'request list, needs staff'=>[$types]];
/** Rows each query text makes MariaDB read, added up over the page, so small reads repeated by a join or by the page count in full. */
$measure=static function(Closure $read): array {
    DB::flushQueryLog(); DB::enableQueryLog();
    try { expect((bool)$read(),'Fixture: the read finds something'); $log=DB::getQueryLog(); } finally { DB::disableQueryLog(); DB::flushQueryLog(); }
    $rows=[];
    foreach ($log as $query) {
        if (!str_starts_with(ltrim($query['query'],'('),'select ')) { continue; }
        DB::statement('FLUSH STATUS'); DB::select($query['query'],$query['bindings']);
        $count=array_column(DB::select("SHOW SESSION STATUS LIKE 'Handler_%'"),'Value','Variable_name');
        $sql=str_replace('`','',$query['query']);
        // A row that a pushed index condition rejects is read too, but only the icp counters have it.
        $rows[$sql]=($rows[$sql]??0)+$count['Handler_icp_attempts']-$count['Handler_icp_match']
            +array_sum(array_filter($count,static fn(string $name)=>str_starts_with($name,'Handler_read_'),ARRAY_FILTER_USE_KEY));
    }
    return $rows;
};
$viewer=staffUser([Staff::VIEW,'admin.domains.manage']); Auth::setUser($viewer);
$list=static fn(string $page,array $filters=[])=>static fn()=>Livewire::actingAs($viewer)->withQueryParams(['filters'=>$filters])->test($page)->assertSuccessful();
$pages=[
    'domain alert count'=>static fn()=>DomainQueries::openAlertCount(Domain::query()),
    'request count'=>static fn()=>OperationResource::getNavigationBadge(),
    'domain list'=>$list(ListDomains::class),
    'domain list, open alerts'=>$list(ListDomains::class,['alerts'=>['isActive'=>true]]),
    'request list'=>$list(ListOperations::class),
    'request list, needs staff'=>$list(ListOperations::class,['status'=>['values'=>OperationResource::NEEDS_STAFF]]),
    'domains staff must act on'=>static fn()=>Reads::flaggedDomains(),
];
$most=$failures=[];
foreach ($pages as $name=>$read) {
    $rows=$measure($read);
    foreach ($whole[$name]??[] as $sql) {
        // Reading the history once is what these need. Less means the query has changed or the counters missed rows.
        expect(($rows[$sql]??0)>=HISTORY&&$rows[$sql]<1.5*HISTORY,"$name reads the history once for: $sql, actual: ".($rows[$sql]??'not run'));
        unset($rows[$sql]);
    }
    $most[$name]=max($rows);
    foreach ($rows as $sql=>$n) { if ($n>=0.75*HISTORY) { $failures[]="$name: $n rows: $sql"; } }
}
if ($failures) { throw new RuntimeException("Staff pages read most of the history:\n".implode("\n",$failures)); }
echo json_encode(['complete'=>true,'prefix'=>'','most_rows'=>$most])."\n"; $nativeSuccessful=true;
