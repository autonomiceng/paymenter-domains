<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. All transports are synthetic.
declare(strict_types=1);
require __DIR__.'/Support/observation-records-ready.php';
use Illuminate\Support\Facades\{Auth,DB};
use Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainStates;
use Paymenter\Extensions\Servers\Domains\Holding\Retention\DepartureChecks;
use Paymenter\Extensions\Servers\Domains\Storefront\Search\PublicRegistryReader;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{HoldingObservationWork,HoldingReadRetry};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain;
use Paymenter\Extensions\Servers\Domains\Contracts\DnsReader;
use Paymenter\Extensions\Servers\Domains\Dns\{DnsAnswer,DnsContext,DnsQuery};
require_once __DIR__.'/Support/staff-panel.php';
require_once __DIR__.'/Support/staff-alerts.php';
staffPanel();staffAlertFixture();$viewer=staffUser([Staff::VIEW]);$blind=staffUser(['admin.domains.dns.view']);
$eligible=static fn()=>App\Models\User::whereHas('role')->get()->filter(static fn($u)=>Staff::allows($u,Staff::VIEW))->values()->all();
$noticeUrl=route('filament.admin.resources.domains.view',['record'=>$d->id]);
$money=$nativeMoney();$originalBefore=$original->fresh()->getAttributes();
$clock->instant=$clock->now()->modify('+61 seconds');$observation->fault='absent';
same('domain_not_in_account',$observer->run($d->id,readRecords:true),'A definite absence is recorded');
staffAlerts(null,null,$noticeUrl,$eligible());
same('departure_suspected',DomainStates::managed($d->fresh(),null,null)[0],'Absence derives suspected departure');
$wire=0;
$dns=new class implements DnsReader {
    public function read(DnsQuery $q,DnsContext $c):DnsAnswer { $c->reserve();return $q->type==='A'?DnsAnswer::rrset($q,[['host'=>$q->name,'type'=>'A','class'=>'IN','ttl'=>60,'ip'=>'8.8.8.8']]):DnsAnswer::negative($q); }
};
$registry=new DepartureChecks($dns,$clock,static function($dns)use(&$wire,$d){return new PublicRegistryReader($dns,['services'=>[[['com'],['https://rdap.example.com']]]],static function()use(&$wire,$d){same(0,DB::transactionLevel(),'RDAP runs outside locks');$wire++;return ['status'=>200,'body'=>json_encode(['objectClassName'=>'domain','ldhName'=>$d->domain,'status'=>['ok'],'events'=>[['eventAction'=>'expiration','eventDate'=>'2028-10-25']],'entities'=>[['roles'=>['registrar'],'vcardArray'=>['vcard',[['fn',[], 'text','Example Registrar']]]]]])];});});
app()->instance(DepartureChecks::class,$registry);
$worker=new HoldingObservationWork($observer,$clock);
$queue=(object)['server_id'=>$d->server_id,'account_fingerprint'=>$d->account_fingerprint];$guard=static fn()=>null;
$work=static fn()=>HoldingObservationWork::current($d->fresh())->sole();
same('departure_recheck',$worker->turn($queue,$guard),'First absence queues one public registry read');
same(1,$wire,'One registry request');$first=$clock->now()->getTimestamp();
same($first+86400,(int)$work()->due_at,'Registrar recheck is due in 24 hours');
same('idle',$worker->turn($queue,$guard),'No registrar repeat before 24 hours');same(1,$wire,'No duplicate RDAP read');
app()->instance(\Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains::class,$owners);
$actor=staffUser([Staff::VIEW,'admin.domains.manage']);Auth::setUser($actor);
// The moments the staff page shows, however they are written.
$moments=static function()use($actor,$d):array{preg_match_all('/datetime="([^"]+)"/',Livewire\Livewire::actingAs($actor)->test(ViewDomain::class,['record'=>$d->id])->assertSuccessful()->html(),$found);return array_map('strtotime',$found[1]);};
expect(in_array($first+86400,$moments(),true),'The staff page gives the time of the future recheck');
$observation->fault='';$clock->instant=$clock->now()->modify('+24 hours 1 minute');
expect(!in_array($first+86400,$moments(),true),'An overdue departure recheck no longer has a future appointment');
same('refreshed',$worker->turn($queue,$guard),'Automatic recheck heals a false absence');
same(false,HoldingReadRetry::absent($d->fresh()),'Ownership clears absence without a person');
same(0,DB::table('domains_obligation_alerts')->where('domain_id',$d->id)->where('code','departure_review')->whereNull('resolved_at')->count(),'Ownership clears the single alert');
$clock->instant=$clock->now()->modify('+61 seconds');$observation->fault='absent';$observer->run($d->id,readRecords:true);
$clock->instant=$clock->now()->modify('+61 seconds');$observation->fault='transport';$observer->run($d->id,readRecords:true);
same(true,HoldingReadRetry::absent($d->fresh()),'Unknown read cannot clear definite absence');
$page=Livewire\Livewire::actingAs($actor)->test(ViewDomain::class,['record'=>$d->id]);
$page->assertActionVisible('check_departure')->assertActionEnabled('check_departure');
$observation->fault='';app()->instance(\Paymenter\Extensions\Servers\Domains\Holding\Observation\DomainObservation::class,$observer);
Illuminate\Support\Facades\Schema::create('cache',function($t){$t->string('key')->primary();$t->mediumText('value');$t->integer('expiration');});
Illuminate\Support\Facades\Schema::create('cache_locks',function($t){$t->string('key')->primary();$t->string('owner');$t->integer('expiration');});
Illuminate\Support\Facades\Queue::fake();config(['queue.default'=>'database','queue.connections.database.driver'=>'database','queue.connections.database.retry_after'=>900,'cache.default'=>'database']);
$page->callAction('check_departure');
Illuminate\Support\Facades\Queue::assertPushed(\Paymenter\Extensions\Servers\Domains\Jobs\SyncDomainRecords::class,function($job)use($observer){expect($job->departure,'Check again requests RDAP too');$job->handle($observer);return true;});
same(false,HoldingReadRetry::absent($d->fresh()),'staff.left-check: Staff Check again runs the registrar read');same(2,$wire,'Check again also refreshes RDAP');
$clock->instant=$clock->now()->modify('+61 seconds');$observation->fault='absent';$observer->run($d->id,readRecords:true);
foreach(['lock'=>['locked'=>false],'auth_code_email'=>[],'contacts'=>[],'ds_add'=>[],'ds_delete'=>[],'nameservers'=>['nameservers'=>['ns1.example.com','ns2.example.com']],'glue_add'=>['host'=>'ns1.'.$d->domain,'ip'=>'8.8.8.8']] as $action=>$input){
    $count=\Paymenter\Extensions\Servers\Domains\Models\Operation::count();$refused=false;
    try{$management->request($user,$d->id,$action,$input,hash('sha256','suspected-'.$action),$driver);}catch(DomainException $error){same(DepartureChecks::PAUSED,$error->getMessage(),'Refusal names the departure pause');$refused=true;}
    expect($refused,'Suspected departure refuses '.$action);same($count,\Paymenter\Extensions\Servers\Domains\Models\Operation::count(),'Refusal writes no request');
}
$allowed=$management->available($user,$d->fresh(),$driver,['dns','lock','nameservers','contacts','auth_code_email']);
same(['dns'],$allowed,'DNS stays available while registrar changes pause');
$dnsOp=$management->request($user,$d->id,'dns',['records'=>[['name'=>'@','type'=>'A','address'=>'8.8.8.8']],'preimage_digest'=>\Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementPayload::digest(\Paymenter\Extensions\Servers\Domains\Management\Records\OwnerRecords::forDomain($d->fresh())['dns'],'dns')],hash('sha256','suspected-dns'),$driver);
same('queued',$dnsOp->state,'DNS request is admitted while suspected');
// DNS editors opened before the registry's answer queue nothing once it lists another registrar: no save, removal or request.
$digest=$dnsOpen()->getOriginalContent()->getData()['page']->digest;$row=$dnsKey('A');
same('departure_recheck',$worker->turn($queue,$guard),'The new absence asks the public registry');
expect(DepartureChecks::dnsStopped($d->fresh())!==null,'The registry lists another registrar, so its DNS is stopped');
$count=\Paymenter\Extensions\Servers\Domains\Models\Operation::count();$refused=null;
try{$management->request($user,$d->id,'dns',['records'=>[['name'=>'@','type'=>'A','address'=>'8.8.4.4']],'preimage_digest'=>\Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementPayload::digest(\Paymenter\Extensions\Servers\Domains\Management\Records\OwnerRecords::forDomain($d->fresh())['dns'],'dns')],hash('sha256','transferred-dns'),$driver);}
catch(DomainException $error){$refused=$error->getMessage();}
foreach([['record'=>['type'=>'A','name'=>'','value'=>'8.8.4.4']],['do'=>'delete','key'=>$row]] as $draft){$dnsSend($draft+['digest'=>$digest]);}
same([DepartureChecks::dnsStopped($d->fresh()),$count],[$refused,\Paymenter\Extensions\Servers\Domains\Models\Operation::count()],'After another registrar is listed, no DNS save or removal queues a request');
// The list stays open to copy. Each button that is off points at the reason.
$left=storefrontDom($dnsOpen()->getContent());$off=[...$left->query('//a[@aria-disabled="true"]')];
expect($off!==[]&&!array_filter($off,fn($a)=>$a->getAttribute('aria-describedby')===''||trim($left->evaluate('string(//*[@id="'.$a->getAttribute('aria-describedby').'"])'))===''),'DNS buttons are off after the transfer without a reason');
same($money,$nativeMoney(),'Departure checks make no money changes');same($originalBefore,$original->fresh()->getAttributes(),'Original purchase stays intact');
$nativeSuccessful=true;echo "Departure state, automatic false-absence recovery, staff recheck and management guard passed.\n";
