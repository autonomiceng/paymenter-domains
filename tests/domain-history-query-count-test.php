<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Offline query counts for one domain's history, not a latency benchmark.
declare(strict_types=1);
require __DIR__.'/Support/owned.php';
require_once __DIR__.'/Support/renewal-attempts.php';
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainHistory;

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
$count=static function()use($domain):int {
    $fresh=$domain->fresh();
    DB::flushQueryLog();DB::enableQueryLog();
    try { DomainHistory::entries($fresh);return count(DB::getQueryLog()); }
    finally { DB::disableQueryLog();DB::flushQueryLog(); }
};
$renew();$renew();
$count();
$two=$count();
for($i=0;$i<6;$i++){$renew();}
$eight=$count();
same($two,$eight,'Domain history reads a fixed number of queries however many renewals the domain has ('.$two.' with 2, '.$eight.' with 8)');
echo 'Domain history query counts: '.json_encode(['2'=>$two,'8'=>$eight],JSON_THROW_ON_ERROR)."\n";
$nativeSuccessful=true;
