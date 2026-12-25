<?php
// Synthetic provider adapter through durable management. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{ManagementProgress,ManagementStart};
require __DIR__.'/bootstrap.php';
$transferEnvironment=\Paymenter\Extensions\Servers\Domains\Data\Environment::Live;
require __DIR__.'/Support/management-namesilo.php';
require_once __DIR__.'/Support/management-attempts.php';
$legacyTransferExchange=$exchange;$exchange=static fn($o,$cmd,$p,$t)=>$legacyTransferExchange(str_replace('https://www.namesilo.com','https://ote.namesilo.com',$o),$cmd,$p,$t);
$legacyManagementExchange=$managementExchange;$managementExchange=static fn($o,$cmd,$p,$t)=>$legacyManagementExchange(str_replace('https://www.namesilo.com','https://ote.namesilo.com',$o),$cmd,$p,$t);
$ms->live=true; // Live keeps every call on the batch route.
use Illuminate\Support\Facades\{Cache,DB};
use Paymenter\Extensions\Servers\Domains\Contracts\ReadLimiter;
use Paymenter\Extensions\Servers\Domains\Data\{RequestOrigin, Support};
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget;
use Paymenter\Extensions\Servers\Domains\Support\SystemClock;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\{Management,Dns};
$wire=(object)['records'=>[],'writes'=>[],'fault'=>'','next'=>0,'lists'=>0];
$dnsExchange=static function($origin,$cmd,$p,$timeout)use($wire,$managementExchange):string {
    if(!str_starts_with($cmd,'dns')){return $managementExchange($origin,$cmd,$p,$timeout);}
    same(0,DB::transactionLevel(),'DNS wire remains outside holding locks');$reply=['code'=>300,'detail'=>'synthetic'];
    if($cmd==='dnsListRecords'){
        $wire->lists++;$rows=[];
        foreach($wire->records as $r){$rows[]=['record_id'=>$r['record_id'],'type'=>$r['type'],'host'=>($r['name']==='@'?'':$r['name'].'.').$p['domain'],'value'=>$r['address'],'ttl'=>$r['ttl'],'distance'=>$r['mx_pref']];}
        if($wire->fault!=='missing'){if($rows){$reply['resource_record']=$rows;}else{$reply['detail']='No DNS records associated with this domain';}}
        if($wire->fault==='partial'){$reply['extra']='unknown';}
    }else{
        $wire->writes[]=$cmd;$old=null;
        if($wire->fault==='refused'&&$cmd==='dnsAddRecord'){return json_encode(['request'=>['operation'=>$cmd],'reply'=>['code'=>280,'detail'=>'synthetic refusal']],JSON_THROW_ON_ERROR);}
        if(isset($p['rrid'])){foreach($wire->records as $i=>$r){if($r['record_id']===$p['rrid']){$old=$r;unset($wire->records[$i]);}}}
        if($cmd!=='dnsDeleteRecord'){
            $id='made'.++$wire->next;$row=['name'=>$p['rrhost']===''?'@':$p['rrhost'],'type'=>$p['rrtype']??$old['type'],'address'=>$p['rrvalue'],'mx_pref'=>$p['rrdistance']??10,'record_id'=>$id,'ttl'=>$p['rrttl']];$wire->records[]=$row;
            if($wire->fault==='duplicate'){$wire->records[]=array_replace($row,['record_id'=>'duplicate']);}
            $reply['record_id']=$wire->fault==='wrongID'?'wrong':$id;
        }
        $wire->records=array_values($wire->records);
        if($wire->fault==='lost'){throw new RuntimeException('Synthetic lost DNS response');}
    }
    return json_encode(['request'=>['operation'=>$cmd],'reply'=>$reply],JSON_THROW_ON_ERROR);
};
$a=['name'=>'@','type'=>'A','address'=>'192.0.2.1','mx_pref'=>10,'record_id'=>'original','ttl'=>300];
$caa=['name'=>'@','type'=>'CAA','address'=>'1:issue:ca.example.com','mx_pref'=>10,'record_id'=>'opaque','ttl'=>600];
// Every scenario starts from one completed holding, restored with both fake registrars instead of bought again.
$firstHolding=null;
$setup=static function(array $rows)use($holding,&$binding,$wire,$dnsExchange,$clock,$ms,&$firstHolding){
    if($firstHolding===null){[$d]=$holding('dns-durable');$firstHolding=[nativeRegistrarCheckpoint($clock,$wire,$ms),$d];}else{($firstHolding[0])();}
    $wire->records=$rows;$wire->writes=[];$wire->fault='';return [$firstHolding[1]->fresh(),new Management($binding,$dnsExchange)];
};
[$d,$driver]=$setup([$a,$caa]);$want=array_replace($a,['address'=>'192.0.2.2']);$add=['name'=>'verify','type'=>'TXT','address'=>'  "synthetic"  ','mx_pref'=>10,'ttl'=>7207];
// The ownership read returns in 200 ms. The same save must wait for the inventory slot.
require __DIR__.'/Support/checkout-refresh-time.php';
$pace = new SystemClock(static fn () => $GLOBALS['checkout_fake_tick']);
app()->instance(Runtime::class, new Runtime);
app()->instance(ReadLimiter::class, new AccountReadBudget($pace));
$ms->during = static function ($command): void {
    same('getDomainInfo', $command, 'The save checks ownership first');
    $GLOBALS['checkout_fake_tick'] += 200_000_000;
};
$op = $pace->withinExecution(fn () => $submit($d,$driver,'dns',['records'=>[$want,$add]]));
app()->offsetUnset(Runtime::class);
same(1_000_000_000, $GLOBALS['checkout_fake_tick'], 'The save waits only for the rest of the interval');
same(1, $wire->lists, 'The save reads the inventory once');
same([],$wire->writes,'One save reads inventory but sends no mutation');
$children=$d->operations()->where('action','dns')->orderBy('id')->get();same(2,$children->count(),'Update and add have separate durable grants');
$wire->fault='lost';$management->run($op->id,$driver);same(['dnsUpdateRecord'],$wire->writes,'Lost update is sent only once');
// Run on their own while that reply is unknown, neither step sends: not the update again, and not the add before it.
$management->run($children->first()->id,$driver);$management->run($children[1]->id,$driver);same(['dnsUpdateRecord'],$wire->writes,'A change whose reply was lost is not sent again, and the next one waits for it');
$wire->fault='';$ms->route='apibatch';$driver=new Management($binding,$dnsExchange);$management->run($op->id,$driver);
same('succeeded',$children->first()->fresh()->state,'Unique new ID readback recovers the update without its response');same(['dnsUpdateRecord'],$wire->writes,'Recovery only reads');
$proof=$children->first()->fresh()->managementAttempt()->reads;$latest=end($proof);same('made1',$latest['facts']['sequence_preimage']['records'][1]['record_id'],'Replacement ID is durably retained for remaining preimage');
$ms->route='api';Cache::flush();same('succeeded',$management->run($op->id,$driver)->state,'Verified predecessor permits the separately granted add');
same(['dnsUpdateRecord','dnsAddRecord'],$wire->writes,'Exactly one provider mutation per delta');
expect(in_array($caa,$wire->records,true),'Unsupported CAA row and TTL remain unchanged');same(3,count($wire->records),'Only one requested TXT is added');
$made=array_values(array_filter($wire->records,fn($r)=>$r['type']==='TXT'))[0];same([$add['address'],7207],[$made['address'],$made['ttl']],'TXT bytes and explicit TTL survive');
$management->run($op->id,$driver);same(2,count($wire->writes),'No completed DNS replay');
foreach(['missing','partial'] as $fault){[$d,$driver]=$setup([$a]);$wire->fault=$fault;try{$submit($d,$driver,'dns',['records'=>[]]);throw new LogicException('Incomplete preimage accepted');}catch(DomainException){}same([],$wire->writes,'Incomplete inventory creates no writer');same(0,$d->operations()->where('action','dns')->count(),'Incomplete preimage leaves no partial sequence');}
foreach(['duplicate','wrongID'] as $fault){[$d,$driver]=$setup([]);$op=$submit($d,$driver,'dns',['records'=>[$add]]);$wire->fault=$fault;same('uncertain',$management->run($op->id,$driver)->state,'Ambiguous or mismatched receipt cannot complete');$wire->fault='';$ms->route='apibatch';$management->reconcile($op->id,$driver);same('uncertain',$op->fresh()->state,'Readback cannot silently replace the original receipt or choose duplicate IDs');same(['dnsAddRecord'],$wire->writes,'Unknown add never repeats');expect(str_contains(ManagementProgress::for($d)['dns']['text'],'Contact support'),'Unknown DNS gives the shared support next step');}
[$d,$driver]=$setup([$a]);$op=$submit($d,$driver,'dns',['records'=>[]]);$wire->fault='lost';same('uncertain',$management->run($op->id,$driver)->state,'Lost deletion stays unknown');$ms->route='apibatch';$wire->fault='missing';same('uncertain',$management->reconcile($op->id,$driver)->state,'Missing inventory cannot prove empty');$wire->fault='';same('succeeded',$management->reconcile($op->id,$driver)->state,'Explicit empty inventory proves final deletion');same(['dnsDeleteRecord'],$wire->writes,'Final delete is never replayed');
// A changed type sends the new record first, so a refusal leaves the site on its old one.
[$d,$driver]=$setup([$a]);$op=$submit($d,$driver,'dns',['records'=>[['name'=>'@','type'=>'AAAA','address'=>'2001:db8::1','mx_pref'=>10,'ttl'=>300]]]);
$wire->fault='refused';for($run=0;$run<2;$run++){Cache::flush();$management->run($op->id,$driver);}
same([$a],$wire->records,'The old A record still answers after the new record is refused');same(['dnsAddRecord'],$wire->writes,'Nothing is deleted');
// SRV through the engine, as recorded at the TEST registrar: added at priority 30, changed to 40, then deleted as the last record.
[$d,$driver]=$setup([]);$service=['name'=>'_sip._tcp.office','type'=>'SRV','ttl'=>3600,'priority'=>30,'weight'=>5,'port'=>5060,'target'=>'sip.example.com.'];
$op=$submit($d,$driver,'dns',['records'=>[$service]]);same('succeeded',$management->run($op->id,$driver)->state,'The first record, an SRV, is added and read back');
same(['5:5060:sip.example.com',30],[$wire->records[0]['address'],$wire->records[0]['mx_pref']],'The registrar holds the asked priority');
$row=Dns::inventory($dnsExchange('https://ote.namesilo.com/api','dnsListRecords',['domain'=>$d->domain],1000),$d->domain)['records'][0];same([30,5,5060],[$row['priority'],$row['weight'],$row['port']],'The read returns the same fields');
Cache::flush();$op=$submit($d,$driver,'dns',['records'=>[array_replace($row,['priority'=>40])]]);same('succeeded',$management->run($op->id,$driver)->state,'A new priority is confirmed');same(40,$wire->records[0]['mx_pref'],'The registrar holds the new priority');
Cache::flush();$op=$submit($d,$driver,'dns',['records'=>[]]);same('succeeded',$management->run($op->id,$driver)->state,'The last record is deleted and the empty list confirmed');
same([['dnsAddRecord','dnsUpdateRecord','dnsDeleteRecord'],[]],[$wire->writes,$wire->records],'One write each, and nothing is left');
// An exact synthetic reservation refuses before wire consumption, after the engine seal.
$refusal=static function()use(&$binding,$dnsExchange,$wire):Management {
    $reservation=new class($binding) implements \Paymenter\Extensions\Servers\Domains\Contracts\WriteReservation {
        public ?int $id=null;public bool $refused=false;
        public function __construct(private $binding){}
        public function bindsTo($b):bool{return $this->binding->matches($b);}
        public function run(string $feature,int $id,Closure $work):mixed {$this->id=$id;try{return $work();}finally{$this->id=null;}}
        public function reserve(string $command,array $parameters,?\Paymenter\Extensions\Servers\Domains\Data\Money $cost=null):void{}
        public function unconsumed(int $id):bool{return $this->id===$id && $this->refused;}
    };
    $driver=new Management($binding,static function($o,$cmd,$p,$t)use($dnsExchange,$wire,$reservation):string {
        if ($wire->fault==='prewire' && in_array($cmd,['dnsAddRecord','dnsUpdateRecord','dnsDeleteRecord'],true)) {$reservation->refused=true;throw new RuntimeException('Synthetic unconsumed reservation');}
        $reservation->refused=false;return $dnsExchange($o,$cmd,$p,$t);
    });$driver->useReservation($reservation);return $driver;
};
foreach (['first','partial'] as $scenario) {
    $partial = $scenario !== 'first';
    [$d,$driver]=$setup([$a]);$wire->next=0;
    $driver=$refusal();$op=$submit($d,$driver,'dns',['records'=>[$want,$add]]);$ms->route='apibatch';
    if($partial){$management->run($op->id,$driver,RequestOrigin::Background);Cache::flush();}
    $wire->fault='prewire';$management->run($op->id,$driver,RequestOrigin::Background);
    $stuck=$d->operations()->where('action','dns')->where('safe_code','management_definitely_unsent')->get()->sole(fn($step)=>$step->managementAttempt()?->sealed());$evidence=managementEvidence($stuck);
    same([['rejected',true],['rejected','management_definitely_unsent']],[[$stuck->state,$stuck->completed_at!==null],[$op->fresh()->state,$op->fresh()->safe_code]],'The step that never left ends, and the request ends with it');
    expect(!ManagementProgress::for($d)['dns']['pending'],'Proven-unsent child restores the existing save control');
    $read=ManagementProgress::for($d)['dns'];$drift=\App\Models\Server::findOrFail($d->server_id)->settings()->create(['key'=>'synthetic_revision','value'=>$scenario]);
    same($read,ManagementProgress::for($d->fresh())['dns'],'A later settings change leaves the ended request reading as it did');$drift->delete();
    $wire->fault='';$ms->route='api';$driver=new Management($binding,$dnsExchange);Cache::flush();
    $desired=$partial?[$wire->records[0],$add]:[$want,$add];$fresh=$submit($d,$driver,'dns',['records'=>$desired]);
    expect($fresh->id!==$op->id,'Ordinary fresh save replaces the proven-unsent sequence');
    same($evidence,managementEvidence($stuck->fresh()),'The fresh save leaves every seal and reservation proof byte');
    $management->run($fresh->id,$driver);Cache::flush();$management->run($fresh->id,$driver);
    same('succeeded',$fresh->fresh()->state,'Fresh sequence finishes only the remaining deltas');
    same(['dnsUpdateRecord','dnsAddRecord'],$wire->writes,'Completed prefix and unsent old child never replay');
    $before=$wire->writes;$management->run($op->id,$driver);$management->run($stuck->id,$driver);same($before,$wire->writes,'Retired descriptors have no grant');
}
// An identical save without record IDs keeps every row earlier adds confirmed, across repeated replacements, and sends only the unsent adds.
[$d,$driver]=$setup([$a]);$wire->next=0;
$intent=['records'=>[$a,$add,array_replace($add,['name'=>'second','ttl'=>7208]),array_replace($add,['name'=>'third','ttl'=>7209])]];
$op=$submit($d,$refusal(),'dns',$intent);
foreach([['second','third'],['third']] as $round=>$left){
    $driver=$refusal();$ms->route='apibatch';$management->run($op->id,$driver,RequestOrigin::Background);Cache::flush();
    $wire->fault='prewire';$management->run($op->id,$driver,RequestOrigin::Background);
    same(array_fill(0,$round+1,'dnsAddRecord'),$wire->writes,'Each round confirms one add and the next is refused before the wire');
    $wire->fault='';$ms->route='api';$driver=new Management($binding,$dnsExchange);Cache::flush();
    $fresh=$submit($d,$driver,'dns',$intent);expect($fresh->id!==$op->id,'An identical save replaces the proven-unsent sequence');
    same(array_map(fn($name)=>['kind'=>'add','name'=>$name],$left),array_map(fn($s)=>['kind'=>$s['input']['delta']['kind'],'name'=>($s['input']['delta']['after']??$s['input']['delta']['before'])['name']],$fresh->policy['management']['sequence']['steps']),'The new plan keeps every confirmed row and adds only the missing ones');
    $op=$fresh;
}
same('succeeded',$management->run($op->id,$driver)->state,'The last add completes the identical request');
same(['dnsAddRecord','dnsAddRecord','dnsAddRecord'],$wire->writes,'No confirmed row is ever deleted and added again');
same(['made1','made2','made3'],array_values(array_column(array_filter($wire->records,fn($r)=>$r['type']==='TXT'),'record_id')),'Each requested row exists once');
// An earlier confirmed add survives more than five identical replacements that made no progress.
[$d,$driver]=$setup([$a]);$wire->next=0;
$intent=['records'=>[$a,$add,array_replace($add,['name'=>'second','ttl'=>7208])]];
$op=$submit($d,$refusal(),'dns',$intent);$driver=$refusal();$ms->route='apibatch';$management->run($op->id,$driver,RequestOrigin::Background);Cache::flush();
for($round=1;$round<=7;$round++){
    $wire->fault='prewire';$management->run($op->id,$driver,RequestOrigin::Background);Cache::flush();
    $wire->fault='';$ms->route='api';$fresh=$submit($d,new Management($binding,$dnsExchange),'dns',$intent);expect($fresh->id!==$op->id,'An identical save replaces the proven-unsent sequence');
    same([['add','second']],array_map(fn($s)=>[$s['input']['delta']['kind'],($s['input']['delta']['after']??$s['input']['delta']['before'])['name']],$fresh->policy['management']['sequence']['steps']),'Replacement '.$round.' keeps the first confirmed row');
    $op=$fresh;$driver=$refusal();$ms->route='apibatch';
}
$ms->route='api';same('succeeded',$management->run($op->id,new Management($binding,$dnsExchange))->state,'The last add completes the repeatedly replaced request');
same(['dnsAddRecord','dnsAddRecord'],$wire->writes,'The first confirmed row is never deleted and added again');
[$d,$driver]=$setup([$a]);$op=$submit($d,$driver,'dns',['records'=>[$want]]);$wire->records[0]['ttl']=301;
$management->run($op->id,$driver);same('held',$op->fresh()->state,'Changed provider preimage refuses before send');
commerceReject(fn()=>$submit($d,$driver,'dns',['records'=>[$want]]));same('held',$op->fresh()->state,'A fresh save waits while the unsent one is retried');
$management->retire($user,$op->id);$fresh=$submit($d,$driver,'dns',['records'=>[$want]]);
Cache::flush();same('succeeded',$management->run($fresh->id,$driver)->state,'New snapshot permits the intended edit');same(['dnsUpdateRecord'],$wire->writes,'Unsent preparation cannot duplicate a mutation');
// Genuine admitted physical handoff, with namespace cURL fakes and no sockets.
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\AdmittedTransport;
foreach(['dnsListRecords'=>'catalogue','dnsAddRecord'=>'management','dnsUpdateRecord'=>'management','dnsDeleteRecord'=>'management'] as $command=>$feature) {
    $actual=null;try{$actual=AdmittedTransport::feature($command);}catch(\Paymenter\Extensions\Servers\Domains\Registrars\Contract\LiveReservationLimit){}
    same($feature,$actual,'DNS physical admission classifies each child and inventory read');
}
require __DIR__.'/Support/namesilo-write-wire.php';
\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLiveCallSchema::install();
[$d]=$setup([$a,$caa]);$wire->next=0;
$transport=\Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\nsWriteTransport($binding,$clock);
$driver=new Management($binding,$transport->exchange());$driver->useReservation($transport->reservation);
$GLOBALS['nsReply']=static fn($cmd,$p)=>$dnsExchange('https://www.namesilo.com/'.$ms->route,$cmd,$p,25000);
$usage=\Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\nsUsage($binding);
$financial=static fn()=>array_map(fn($t)=>DB::table($t)->orderBy('id')->get()->toJson(),['invoices','invoice_items','invoice_transactions','credits','jobs','failed_jobs']);$money=$financial();
$op=$submit($d,$driver,'dns',['records'=>[$want,$add]]);$first=$d->operations()->where('action','dns')->orderBy('id')->first();$GLOBALS['nsOperation']=$first->id;
$ms->route='apibatch';$wire->fault='lost';$management->run($op->id,$driver,RequestOrigin::Background);same('uncertain',$first->fresh()->state,'Physical lost reply retains its original consumed grant');
$wire->fault='';$driver=new Management($binding,$transport->exchange());$driver->useReservation($transport->reservation);
$management->run($op->id,$driver,RequestOrigin::Background);same('succeeded',$first->fresh()->state,'Physical recovery reads the exact independent changed inventory');
Cache::flush();$GLOBALS['nsOperation']=$op->id;same('succeeded',$management->run($op->id,$driver,RequestOrigin::Background)->state,'Final DNS child consumes its separately sealed physical grant');
same(['dnsUpdateRecord','dnsAddRecord'],array_values(array_filter($GLOBALS['nsPhysical'],fn($cmd)=>AdmittedTransport::feature($cmd)==='management')),'Exactly two physical mutations, no replay');
$after=\Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\nsUsage($binding);same($usage['used']+12,$after['used'],'Every physical inventory/ownership read and mutation is accounted once');same($usage['spend_micros'],$after['spend_micros'],'DNS grants spend no money');same($money,$financial(),'DNS sequence does not create invoices, credits or another queue');
$physical=$GLOBALS['nsPhysical'];$management->run($op->id,$driver,RequestOrigin::Background);same($physical,$GLOBALS['nsPhysical'],'No physical completion replay');

// A DNS save starts after the response with a real send reservation, even when DS discovery failed.
$existing = array_replace($add, ['name'=>'_domainconnect','address'=>'existing','record_id'=>'old']);
[$d] = $setup([$existing]);
$ms->ns = ['ns1.dnsowl.com','ns2.dnsowl.com','ns3.dnsowl.com'];
$driver = new Management($binding, $transport->exchange());
$driver->useReservation($transport->reservation);
ObservationRecords::save($d, ['dns'=>['state'=>'complete','records'=>[$existing]],
    'glue'=>['state'=>'partial','records'=>[]], 'failed_family'=>'ds','failure_code'=>'read_exception'],
    $clock->now(), $driver->observationCapabilities());
$op = $submit($d,$driver,'dns',['records'=>[$existing,$add]]);
$GLOBALS['nsOperation'] = $op->id;
ManagementStart::afterResponse($op,$management,$driver);
app()->terminate();
same('succeeded', $op->fresh()->state, 'The saved TXT change completes after the response');
same(['dnsAddRecord'], $wire->writes, 'The callback sends the addition once');
same(2, count($d->fresh()->observation['records']['families']['dns']['records']), 'Readback retains both TXT records');
$nativeSuccessful=true;echo "Dormant DNS durable execution passed\n";
