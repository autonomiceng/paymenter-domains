<?php
// Full native observation matrix; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/observation-records-ready.php';
require_once __DIR__.'/Support/staff-panel.php';
use Illuminate\Support\Facades\{Cache,DB};
use Paymenter\Extensions\Servers\Domains\Data\{
    AccountBinding, Environment, RequestBudget, RequestContext, RequestOrigin,
};
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementRequest;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\{Management as NameSiloManagement,ObservationReader as NameSiloObservationReader};
use Paymenter\Extensions\Servers\Domains\Management\Records\OwnerRecords;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;
// Empty TEST list captured on 2026-11-10; only the request IP is replaced with a documentation address.
$emptyGlueReply='{"request":{"operation":"listRegisteredNameServers","ip":"192.0.2.10"},"reply":{"code":300,"detail":"success"}}';
$glueReply=$emptyGlueReply;$glueCalls=[];$glueError=null;
$glueBinding=new AccountBinding('namesilo',1,Environment::Test,'synthetic-account');
$glueWire=static function($origin,$command,$parameters,$timeout)use(&$glueReply,&$glueCalls,&$glueError):string {
 same(\Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\Environment::Sandbox->url($command,true),$origin,'Glue observation uses the TEST background route for each read');
 expect($timeout>0&&$timeout<=25000,'Glue observation wire has a bounded deadline');$glueCalls[]=$command;
 if($command==='listRegisteredNameServers'){if($glueError){throw $glueError;}same(['domain'=>'example.com'],$parameters,'Glue read names the bound domain');return $glueReply;}
 $reply=['code'=>300,'detail'=>'synthetic']+match($command){
  'getDomainInfo'=>['created'=>'2020-01-01','expires'=>'2028-01-01','status'=>'Active','locked'=>'Yes','private'=>'No','auto_renew'=>'No',
   'nameservers'=>[['nameserver'=>'ns1.dnsowl.com'],['nameserver'=>'ns2.dnsowl.com']],
   'contact_ids'=>array_fill_keys(['registrant','administrative','technical','billing'],'900001')],
  'contactList'=>['contact'=>['contact_id'=>'900001','first_name'=>'Synthetic','last_name'=>'Person','company'=>'','address'=>'1 Example Street','address2'=>'',
   'city'=>'Portland','state'=>'OR','zip'=>'97201','country'=>'US','email'=>'synthetic@example.com','phone'=>'+1.5035550123']],
  default=>throw new LogicException('Unexpected glue observation command'),
 };
 return json_encode(['request'=>['operation'=>$command],'reply'=>$reply],JSON_THROW_ON_ERROR);
};
$glueReader=new NameSiloObservationReader($glueBinding,$glueWire);
$glueContext=fn()=>new RequestContext($glueBinding,RequestOrigin::Background,$clock->now()->modify('+250 seconds'),new RequestBudget(25),$clock,stopOnReadFailure:true);
$glueRequest=new ManagementRequest($glueBinding,'empty-glue','example.com','discovery',[]);
$knownGlue=['ns1.example.com'=>'8.8.8.8'];
$emptyGlue=$glueReader->discover($glueRequest,$glueContext(),$knownGlue);
same(['state'=>'complete','records'=>[]],$emptyGlue['glue'],'Captured successful omitted hosts proves zero observed glue');
same('complete',$emptyGlue['settings']['contacts']['state'],'Empty glue does not leave contacts Missing');
same(['registrant','admin','tech','auxbilling'],array_keys($emptyGlue['settings']['contacts']['facts']['contacts']),'All four contact roles are observed');
same(['getDomainInfo','listRegisteredNameServers','contactList'],$glueCalls,'Empty glue reads the shared contact once and sends no writes');
expect(!isset($emptyGlue['failure_code'])&&!isset($emptyGlue['failed_family']),'Captured empty glue has no observation failure');
expect((new NameSiloManagement($glueBinding,$glueWire))->observe(new ManagementRequest($glueBinding,'glue-readback','example.com','glue_delete',['host'=>'ns1.example.com']),$glueContext())->confirmed,'The same reply confirms that the last glue record is gone');
// A refused glue list never proves an empty list.
$glueReply=json_encode(['request'=>['operation'=>'listRegisteredNameServers'],'reply'=>['code'=>280,'detail'=>'failed']],JSON_THROW_ON_ERROR);$glueCalls=[];
$failedGlue=$glueReader->discover($glueRequest,$glueContext(),$knownGlue);
same(['state'=>'partial','records'=>$knownGlue],$failedGlue['glue'],'An invalid glue reply never proves an empty list');
same('glue',$failedGlue['failed_family'],'An invalid glue reply retains its failed family');
same('complete',$failedGlue['settings']['contacts']['state'],'A failed glue read does not block independent contacts');
same(['getDomainInfo','listRegisteredNameServers','contactList'],$glueCalls,'Contact read follows a failed glue read without writes');
// No connection retains known glue and ends the read: the next call would fail the same way.
$glueError=new RuntimeException('Synthetic glue wire failure');$glueCalls=[];
$wireFailure=$glueReader->discover($glueRequest,$glueContext(),$knownGlue);
same(['state'=>'partial','records'=>$knownGlue],$wireFailure['glue'],'Wire failure preserves known glue');
same('glue',$wireFailure['failed_family'],'Wire failure identifies glue');
same([['getDomainInfo','listRegisteredNameServers'],'unknown'],[$glueCalls,$wireFailure['settings']['contacts']['state']],'No connection leaves contacts unread');
$glueError=null;
$glueReply='{"request":{"operation":"listRegisteredNameServers"},"reply":{"code":300,"detail":"success","hosts":[{"host":"ns2","ip":"8.8.4.4"}]}}';
$nextGlue=$glueReader->discover($glueRequest,$glueContext(),$knownGlue);
same(['state'=>'complete','records'=>['ns2.example.com'=>'8.8.4.4']],$nextGlue['glue'],'A later successful list replaces old glue after a failed read');
expect(!isset($nextGlue['failure_code'])&&!isset($nextGlue['failed_family']),'A later valid reply clears the glue failure');
$state->dns=[];$state->srv=[];$state->ds=[];$clock->instant=$clock->now()->modify('+61 seconds');same('refreshed',$observer->run($d->id,readRecords:true),'Empty current record premise');
// Known glue refreshes host by host; a failed read keeps it, and a whole read proves a host gone.
Cache::flush();$op=$submit($d,$driver,'glue_add',['host'=>'ns1.discovery-placeholder.com','ip'=>'8.8.8.8']);same('succeeded',$management->run($op->id,$driver)->state,'Known local child host');
$state->glue['ns1.discovery-placeholder.com']='1.1.1.1';$state->calls=[];$clock->instant=$clock->now()->modify('+61 seconds');$observer->run($d->id,readRecords:true);
same('1.1.1.1',OwnerRecords::forDomain($d->fresh())['glue'][0]['ip'],'Known host refreshed through CheckNSStatus');
expect(in_array('CheckNSStatus',array_column($state->calls,0),true),'Only explicit known child queried');
$clearRecords();$state->fault='GetHosts';$clock->instant=$clock->now()->modify('+61 seconds');
same('refreshed',$observer->run($d->id,readRecords:true),'A failed record read holds only records');
same('1.1.1.1',OwnerRecords::forDomain($d->fresh())['glue'][0]['ip'],'Failed read retains confirmed partial child history');
$state->fault='';$clearRecords();
$state->glue=[];$clock->instant=$clock->now()->modify('+61 seconds');$observer->run($d->id,readRecords:true);same([],OwnerRecords::forDomain($d->fresh())['glue'],'Exact missing-host proof removes local history');
// Scheduled holding reads refresh records as well as core facts under the shared budget.
require_once __DIR__.'/Support/observation-work.php';
$work=observationFixtureScheduler($observer,$clock,$fixturePorts);
$state->glue=['ns1.discovery-placeholder.com'=>'8.8.8.8'];$before=$d->fresh()->observation['records'];$io=count($state->calls);$domainIo=count($observation->calls);
$clock->instant=$clock->now()->modify('+1 day');$work->tick(2);
expect(count($state->calls)>$io,'Daily holding work refreshes registrar records');
$daily=$d->fresh()->observation['records']['families'];
foreach(['dns','srv','ds'] as $family){same($before['families'][$family],$daily[$family],'Daily work retains unchanged '.$family.' inventory');}
same('partial',$daily['glue']['state'],'Known child refresh never claims full glue enumeration');
same(['ns1.discovery-placeholder.com'],$daily['glue']['checked']??[],'Daily observation preserves the checked hosts');
same(['ns1.discovery-placeholder.com'=>'8.8.8.8'],$daily['glue']['records'],'Daily work refreshes the saved child candidate from the current registrar reply');
same($clock->now()->format(DATE_ATOM),$d->fresh()->observation['records']['at'],'Daily work advances the successful record observation time');
expect(in_array(\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\ReadCommand::Nameservers,array_slice($observation->calls,$domainIo),true),'Daily primary read still checks nameservers');
// An explicit sync can retry a failed record read, without a new staff recovery step.
$state->fault='GetHosts';$observer->run($d->id,readRecords:true);expect(ObservationRecords::held($d->fresh()),'Failed explicit record read is visible');
$state->fault='';$observer->run($d->id,readRecords:true);expect(!ObservationRecords::held($d->fresh()),'Next explicit sync recovers record read');
// A form opened before a failed registrar read cannot save after staff resume the stopped read.
$stale=['digest'=>$dnsOpen()->getOriginalContent()->getData()['page']->digest,'record'=>['type'=>'A','name'=>'','value'=>'192.0.2.1']];
$clock->instant=$clock->now()->modify('+1 day');$state->calls=[];$observation->fault='info_missing';
same('read_no_evidence',$work->tick(2)[$d->server_id]['holding'],'An unreadable domain read stops the record stage');
$observation->fault='';$work->resume(DB::table('domains_observation_work')->where('domain_id',$d->id)->sole()->id,'staff_primary_resume');
$count=\Paymenter\Extensions\Servers\Domains\Models\Operation::count();$dnsSend($stale);
same($count,\Paymenter\Extensions\Servers\Domains\Models\Operation::count(),'A form opened before the failed read cannot save after the resume');
same([],$state->calls,'The stale form writes nothing at the registrar');
// Enom discovers an in-domain nameserver it has never managed locally.
$observation->nameservers=$state->ns=['ns-fresh.'.$d->domain,'ns2.example.net'];$state->glue['ns-fresh.'.$d->domain]='8.8.4.4';
$state->calls=[];$observer->run($d->id,readRecords:true);
expect(in_array(['CheckNSStatus',['CheckNSName'=>'ns-fresh.'.$d->domain]],$state->calls,true),'Current nameservers seed unknown child hosts');
$nativeSuccessful=true;echo "Record watermark, known and discovered glue, advisory locks and history caps passed.\n";
