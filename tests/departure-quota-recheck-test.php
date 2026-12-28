<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. All transports are synthetic.
declare(strict_types=1);
// Nightly. A saturated public lookup quota cannot postpone the one registrar recheck that can clear a false departure,
// or make it repeat.
require __DIR__.'/Support/observation-records-ready.php';
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Holding\Retention\DepartureChecks;
use Paymenter\Extensions\Servers\Domains\Storefront\Search\{PublicDnsQuota,PublicRegistryReader};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingObservationWork;
use Paymenter\Extensions\Servers\Domains\Contracts\DnsReader;
use Paymenter\Extensions\Servers\Domains\Dns\{DnsAnswer,DnsContext,DnsQuery};
$nativeSuccessful=false;
$clock->instant=$clock->now()->modify('+61 seconds');$observation->fault='absent';
same('domain_not_in_account',$observer->run($d->id,readRecords:true),'A definite absence is recorded');
$wire=0;
$dns=new class implements DnsReader {
    public function read(DnsQuery $q,DnsContext $c):DnsAnswer { $c->reserve();return $q->type==='A'?DnsAnswer::rrset($q,[['host'=>$q->name,'type'=>'A','class'=>'IN','ttl'=>60,'ip'=>'8.8.8.8']]):DnsAnswer::negative($q); }
};
$registry=new DepartureChecks($dns,$clock,static function($dns)use(&$wire,$d){return new PublicRegistryReader($dns,['services'=>[[['com'],['https://rdap.example.com']]]],static function()use(&$wire,$d){same(0,DB::transactionLevel(),'RDAP runs outside locks');$wire++;return ['status'=>200,'body'=>json_encode(['objectClassName'=>'domain','ldhName'=>$d->domain,'status'=>['ok'],'events'=>[['eventAction'=>'expiration','eventDate'=>'2028-10-25']],'entities'=>[['roles'=>['registrar'],'vcardArray'=>['vcard',[['fn',[], 'text','Example Registrar']]]]]])];});});
app()->instance(DepartureChecks::class,$registry);
$worker=new HoldingObservationWork($observer,$clock);
$queue=(object)['server_id'=>$d->server_id,'account_fingerprint'=>$d->account_fingerprint];$guard=static fn()=>null;
same('departure_recheck',$worker->turn($queue,$guard),'First absence queues one public registry read');
$clock->instant=$clock->now()->modify('+61 seconds');
DB::transaction(function()use($d,$clock):void{$fresh=$d->fresh();$p=$fresh->observation;$p['departure_check']['at']=$clock->now()->getTimestamp()-86400;$p['departure_check']['rechecked']=false;unset($p['departure_check']['registry']);$fresh->update(['observation'=>$p]);});
HoldingObservationWork::current($d->fresh())->update(['safe_code'=>'departure_registry','due_at'=>$clock->now()->getTimestamp(),'lease_until'=>0]);
$pool=new PublicDnsQuota();$one=$pool->acquire($clock->now()->getTimestamp());$two=$pool->acquire($clock->now()->getTimestamp());
$before=count($observation->calls);
same('departure_registry',$worker->turn($queue,$guard),'The registrar recheck runs at 24 hours despite public quota saturation');
expect(count($observation->calls)>$before,'The saturated-quota turn reads the registrar');
same(true,$d->fresh()->observation['departure_check']['rechecked']??false,'The saturated-quota turn completes the automatic registrar recheck');
$calls=count($observation->calls);
same('idle',$worker->turn($queue,$guard),'The recheck turn already tried the saturated registry and left its one-minute wait');
$clock->instant=$clock->now()->modify('+60 seconds');
same('read_deferred',$worker->turn($queue,$guard),'Only the uncompleted registry read remains queued');
same($calls,count($observation->calls),'The automatic registrar recheck is not repeated');$pool->release($one);$pool->release($two);
$nativeSuccessful=true;echo "A saturated public quota leaves the registrar recheck due and done once.\n";
