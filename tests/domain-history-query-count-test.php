<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Offline query counts for one domain's history, not a latency benchmark.
declare(strict_types=1);
require __DIR__.'/Support/owned.php';
require_once __DIR__.'/Support/renewal-attempts.php';
require __DIR__.'/Support/staff-panel.php';
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\RelationManagers\RequestsRelationManager;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Sheet;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainHistory;

staffPanel();
$domain=$newTransfer('history-count-placeholder.com',0,false,false)->domain;
$baseOp=$domain->operations()->sole();$started=$clock->now()->modify('-30 days');
// Finished renewals, each sealed on the ledger: the history sorts them by their send time.
$renewals=0;
$renew=static function()use($domain,$baseOp,$started,&$renewals):void {
    $key='renew:history-count:'.(++$renewals);
    $row=(array)DB::table('domains_operations')->where('id',$baseOp->id)->first();unset($row['id']);
    $id=(int)DB::table('domains_operations')->insertGetId([...$row,'action'=>'renew','state'=>'succeeded','operation_key'=>$key,'invoice_id'=>null,'invoice_item_id'=>null]);
    sealRenewal((new Operation)->newFromBuilder(['id'=>$id,'action'=>'renew','operation_key'=>$key]),at:$started->modify('+'.$renewals.' hours'));
};
// The History tab renders every row and the Activity rail its newest steps, each from the entries read once.
$tab=new ReflectionMethod(RequestsRelationManager::class,'rows');
$paths=[
    'entries'=>static fn(Domain $d)=>DomainHistory::entries($d),
    'History tab'=>static fn(Domain $d)=>$tab->invoke(null,$d,null,null),
    'Activity rail'=>static function(Domain $d){ $renewals=[];$entries=DomainHistory::entries($d,$renewals);return DomainHistory::trace($d,array_slice($entries,0,Sheet::RAIL_STEPS),null,null,$renewals); },
];
$count=static function(Closure $path)use($domain):int {
    $fresh=$domain->fresh();
    DB::flushQueryLog();DB::enableQueryLog();
    try { $path($fresh);return count(DB::getQueryLog()); }
    finally { DB::disableQueryLog();DB::flushQueryLog(); }
};
$renew();$renew();
$two=[];foreach($paths as $name=>$path){$count($path);$two[$name]=$count($path);}
for($i=0;$i<6;$i++){$renew();}
$eight=array_map($count,$paths);
$counts=json_encode(['2'=>$two,'8'=>$eight],JSON_THROW_ON_ERROR);
same($two,$eight,'Domain history, its History tab and its Activity rail read a fixed number of queries however many renewals the domain has: '.$counts);
echo 'Domain history query counts: '.$counts."\n";
$nativeSuccessful=true;
