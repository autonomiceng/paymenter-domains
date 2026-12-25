<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Synthetic shared DNS editor coverage.
declare(strict_types=1);
require __DIR__.'/Support/namesilo-dns-form.php';
require_once __DIR__.'/Support/fixture-checkpoint.php';
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth,Cache,Log};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ViewOperation;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Http\Controllers\{OwnedDomainController,OwnerActionController};
use Paymenter\Extensions\Servers\Domains\Http\FormKeys;
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use Paymenter\Extensions\Servers\Domains\Data\NameserverEvidence;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{HoldingObservationWork, ObservationProjection};
use Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds;
use Paymenter\Extensions\Servers\Domains\Presentation\RequestStatus;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\OwnerSetup;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{DomainManagement, ManagementEvidence, ManagementForms, OwnerPorts};
use Paymenter\Extensions\Servers\Domains\Registrars\SendFailure;
use Paymenter\Extensions\Servers\Domains\Management\Records\OwnerRecords;
use Paymenter\Extensions\Servers\Domains\Support\UnexpectedError;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\LoginRefused;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\RegistrarFacts;
// The NameSilo glue form takes IPv4 addresses only.
$setup('dns-form-glue',[$a]);storefrontViews();
$glue = Request::create('/domains/'.$d->id.'/manage/glue_add', 'POST', ['host'=>'ns1.'.$d->domain, 'ip'=>'2606:4700:4700::1111']);
$glue->setUserResolver(fn()=>$user);
$glue->setLaravelSession($session);
$glue->request->set('_request_key', FormKeys::issue($glue, 'owner:'.$d->id.':glue_add'));
$rejected = $controller->manage($glue, $d->id, 'glue_add');
$glueError = $rejected->getOriginalContent()->getData()['errors']->first('glue.ip');
expect($rejected->getStatusCode() === 422 && str_contains($glueError,'IPv4') && !str_contains($glueError,'or IPv6'),
    'The owner refusal must direct NameSilo glue edits to IPv4 addresses.');
// The opt-in editor needs observed default delegation, even with a complete saved inventory.
$setup('dns-form-external',[],['ns1.provider.example.net','ns2.provider.example.net']);
$seed=$submit($d,$driver,'dns',['records'=>[array_diff_key($a,['record_id'=>true])]]);Cache::flush();same('succeeded',$management->run($seed->id,$driver)->state,'Synthetic external-delegation inventory is saved');
same([true,1],[$section()['saved'],count($section()['records'])],'On external nameservers the list is saved, not in use');
foreach(['mixed'=>NameserverEvidence::observed(['ns1.dnsowl.com','ns2.provider.example.net'],'namesilo_domain_info',$clock->now()),
    'unconfirmed'=>NameserverEvidence::requested(['ns1.dnsowl.com','ns2.dnsowl.com','ns3.dnsowl.com'],'registration_request',$clock->now())] as $delegation=>$proof){
    $d->observation=ObservationProjection::recordNameservers($d,$proof);$d->save();
    same(null,$section(),'NameSilo DNS stays hidden on '.$delegation.' delegation');
}
// A save the registrar refuses, from the form to the registrar and back. The codes and texts are the TEST registrar's (measured 2026-12-23).
$setup('dns-form-refused',[$a]);$shop=['name'=>'shop','type'=>'A','address'=>'192.0.2.8','mx_pref'=>10,'ttl'=>3600];
$seed=$submit($d,$driver,'dns',['records'=>[$a,$shop]]);Cache::flush();same('succeeded',$management->run($seed->id,$driver)->state,'Synthetic records are saved');$wire->writes=[];
$restore=nativeRegistrarCheckpoint($clock,$wire,$ms);
$invalid=['code'=>210,'detail'=>'Invalid IPv4 address'];$missing=['code'=>280,'detail'=>'record_id missing or invalid'];
$new=['record'=>['type'=>'A','name'=>'new','value'=>'192.0.2.9']];$text=['type'=>'TXT','name'=>'shop','value'=>'moved'];$alias=['type'=>'CNAME','name'=>'shop','value'=>'example.net'];$old=['type'=>'A','name'=>'shop','value'=>'192.0.2.8'];
$changed=fn(string $name,string $ip)=>function()use($wire,$beside,$name,$ip):array{$wire->records[]=['name'=>$name,'type'=>'A','address'=>$ip,'mx_pref'=>10,'record_id'=>'other','ttl'=>7207];return $beside;};
$authority=['type'=>'CAA','name'=>'','flags'=>'128','tag'=>'issuewild','value'=>'ca.example.com'];
$waits=['uncertain',true,null,['dnsAddRecord'],422];$got=[];
$cases=[ // What is sent, what the registrar says to it, and then: the state, whether it holds the page, the record that comes back and why, the writes, and the answer to the next save.
    'a refused CAA returns its fields'=>[['record'=>$authority],$refusing('dnsAddRecord',$beside),['rejected',false,[$authority,'save'],['dnsAddRecord'],302]],
    'the only step'=>[$new,$refusing('dnsAddRecord',$invalid),['rejected',false,[$new['record'],'save'],['dnsAddRecord'],302]],
    'the only step, a delete'=>[['do'=>'delete','key'=>'shop'],$refusing('dnsDeleteRecord',$missing),['rejected',false,[$old,'delete'],['dnsDeleteRecord'],302]],
    'the first of two'=>[['key'=>'shop','record'=>$text],$refusing('dnsAddRecord',$beside),['rejected',false,[$text,'save'],['dnsAddRecord'],302]],
    'the first of two, a delete'=>[['key'=>'shop','record'=>$alias],$refusing('dnsDeleteRecord',$missing),['rejected',false,[$alias,'save'],['dnsDeleteRecord'],302]],
    'the second of two, a delete'=>[['key'=>'shop','record'=>$text],$refusing('dnsDeleteRecord',$missing),['rejected',false,[$old,'delete left'],['dnsAddRecord','dnsDeleteRecord'],302]],
    'the second of two, an add'=>[['key'=>'shop','record'=>$alias],$refusing('dnsAddRecord',$beside),['rejected',false,[$alias,'save left'],['dnsDeleteRecord','dnsAddRecord'],302]],
    'refused, but the list changed'=>[$new,$changed('other','192.0.2.7'),$waits],
    'refused, but the list shows the change'=>[$new,$changed('new','192.0.2.9'),['succeeded',false,null,['dnsAddRecord'],302]],
    'a code that says work may go on'=>[$new,$refusing('dnsAddRecord',['code'=>201,'detail'=>'synthetic']),$waits],
    'a code with more behind it'=>[$new,$refusing('dnsAddRecord',['code'=>'280 trailing']+$beside),$waits],
    'a code that is no whole number'=>[$new,$refusing('dnsAddRecord',['code'=>280.5]+$beside),$waits],
    'two codes'=>[$new,$refusing('dnsAddRecord','{"request":{"operation":"dnsAddRecord"},"reply":{"code":300,"code":280,"detail":"synthetic"}}'),$waits],
    'a refusal that names a record'=>[$new,$refusing('dnsAddRecord',$beside+['record_id'=>'made']),$waits],
    'a lost reply'=>[$new,fn()=>throw new RuntimeException('Synthetic lost DNS response'),$waits],
];
foreach($cases as $case=>[$data,$answer]){
    $restore();$d=$d->fresh();if(isset($data['key'])){$data['key']=$dnsKey('A','192.0.2.8');}
    $wire->answer=$answer;$dnsSend($data);$op=$drive();$wire->answer=null;['page'=>$list,'form'=>$back]=$dnsOpen(['sent'=>$op->id])->getOriginalContent()->getData();
    $got[$case]=[$op->state,$list->sending!==null,$back?[$back['row'],$back['failed']]:null,$wire->writes,$dnsSend(['record'=>['type'=>'A','name'=>'next','value'=>'192.0.2.10']])->getStatusCode()];
}
same(array_map(fn($case)=>$case[2],$cases),$got,'A refusal with the list unchanged ends the save, and anything else waits');
// The registrar refuses and the list can't be read right after. The refusal is kept: the next check that reads the same list ends the save, and one that reads another list does not.
$got=[];$unread=function(string $cmd)use($wire,$invalid):array{$wire->fault='down';return $invalid;};
foreach(['unchanged','changed','lost'] as $case){
    $restore();$d=$d->fresh();$wire->answer=$case==='lost'?function()use($wire){$wire->fault='down';throw new RuntimeException('Synthetic lost DNS response');}:$unread;$dnsSend($new);$first=$drive();$wire->answer=null;$wire->fault='';
    if($case==='changed'){$wire->records[]=['name'=>'other','type'=>'A','address'=>'192.0.2.7','mx_pref'=>10,'record_id'=>'other','ttl'=>7207];}
    $clock->instant=$clock->now()->modify('+7 minutes');$ms->route='apibatch';$got[$case]=[$first->state,$management->reconcile($first->id,$driver)->state,$first->fresh()->safe_code,count($wire->writes)];
}
same(['unchanged'=>['uncertain','rejected','management_provider_refused',1],'changed'=>['uncertain','uncertain','management_unconfirmed',1],'lost'=>['uncertain','uncertain','management_unconfirmed',1]],$got,'A refusal outlives a failed read, and a lost answer stays unconfirmed');
// A save refused while the plan is made, before anything is sent. $told gives the answer and the sentence; $lines holds what was logged meanwhile.
$lines=[];Log::listen(function($log)use(&$lines){$lines[]=[$log->level,$log->message,$log->context];});
$told=function(callable $arrange)use($restore,&$d,&$lines,$dnsSend,$new,$wire,$ms):array{
    $restore();$d=$d->fresh();$arrange();$lines=[];$answer=$dnsSend($new);$wire->fault=$ms->fault='';$ms->during=null;
    return [$answer->getStatusCode(),$answer->getOriginalContent()->getData()['form']['said']];
};
// The registrar holds the domain back, and the customer reads the general sentence: staff find the refusal in the log by its place, never by its words.
same([422,UnexpectedError::CUSTOMER],$told(function()use($ms){$ms->fault='owner';}),'A domain the registrar holds back gets the general sentence');
same([['info','Domains customer dns refused.',['record'=>$d->id,'exception_class'=>DomainException::class,'file'=>'Registrars/NameSilo/Management.php']]],
    array_map(fn($line)=>[$line[0],$line[1],array_diff_key($line[2],['line'=>true])],$lines),'A refusal the customer cannot read is logged with its place alone');
// The registrar's list is ahead of the stored one. The customer reads that the records changed, and the stored list is read again at once, so the next save can pass.
$later=$clock->now()->getTimestamp()+86400;
same([422,OwnerRecords::CHANGED],$told(function()use($wire,&$d,$clock,$later){
    $wire->records[]=['name'=>'other','type'=>'A','address'=>'192.0.2.7','mx_pref'=>10,'record_id'=>'other','ttl'=>7207];
    HoldingObservationWork::queueInitial($d,$clock->now());HoldingObservationWork::current($d)->update(['due_at'=>$later,'tries'=>0,'claim'=>null]);
}),'Records changed at the registrar say so');
same([[],$clock->now()->getTimestamp()],[$lines,(int)HoldingObservationWork::current($d)->value('due_at')],'Its own sentence needs no log line, and the next read is due now');
// The registrar gives no answer while the plan is read. Nothing was sent and it passes by itself, so the customer is asked to try again, and staff find the kind of failure in the log.
same([422,ManagementForms::REGISTRAR_BUSY],$told(function()use($ms){$ms->during=fn()=>throw new RuntimeException('Synthetic unanswered read',0,new SendFailure('http 502',25000));}),'A registrar that does not answer the plan asks for another try');
same([['warning','Domains request plan failed.',['record'=>$d->id,'exception_class'=>RuntimeException::class,'file'=>'Contracts/ManagementProtocol.php','kind'=>'http 502']]],
    array_map(fn($line)=>[$line[0],$line[1],array_diff_key($line[2],['line'=>true])],$lines),'The failed read is logged with its kind');
// The registrar answers the plan with a reply nobody can read. That says nothing about the domain, so it also asks for another try.
same([422,ManagementForms::REGISTRAR_BUSY],$told(function()use($ms){$ms->fault='getDomainInfo';}),'A reply nobody can read asks for another try');
// Nobody can confirm the first of two steps. Staff end it: both steps close, nothing more is sent, and the customer can save again.
$restore();$d=$d->fresh();$wire->answer=fn()=>throw new RuntimeException('Synthetic lost DNS response');$dnsSend(['key'=>$dnsKey('A','192.0.2.8'),'record'=>$text]);$last=$drive();$wire->answer=null;
$step=$d->operations()->where('action','dns')->where('state','uncertain')->sole();$staffRole=$staff->role;$staffRole->update(['permissions'=>[...$staffRole->permissions,StaffOperationReview::permission('mark_failed')]]);
Livewire::actingAs($staff->fresh())->test(ViewOperation::class,['record'=>$step->id])->assertActionVisible('mark_failed')->callAction('mark_failed',['reason'=>'NameSilo support found no change'])->assertHasNoActionErrors();
$step=$step->fresh();$history=$step->policy['staff_actions'];['page'=>$list,'form'=>$back]=$dnsOpen(['sent'=>$last->id])->getOriginalContent()->getData();
same([['rejected',ManagementEvidence::STAFF_FAILED],['rejected','management_definitely_unsent'],['mark_failed','completed',$staff->id],['dnsAddRecord'],null,'unconfirmed'],
    [[$step->state,$step->safe_code],[$last->fresh()->state,$last->fresh()->safe_code],[end($history)['action'],end($history)['phase'],end($history)['actor_id']],$wire->writes,$list->sending,$back['failed']],'Staff end a plan nobody can confirm');
same('rejected',$drive()->state,'An ended plan is never sent again');same(1,count($wire->writes),'Nothing more was sent');
$dnsSend($new);same('succeeded',$drive()->state,'The next save goes through beside it');
// A staff save of four new records whose second one is refused: the first stays, the rest is never sent, and only the second is told as refused.
$restore();$d=$d->fresh();$rows=$form();foreach(['one','two','three','four'] as $name){$rows[]=['type'=>'A','name'=>$name,'value'=>'192.0.2.9'];}
$wire->answer=fn()=>count($wire->writes)===2?$beside:null;$post($rows);$drive();$wire->answer=null;
$steps=$d->operations()->where('action','dns')->orderByDesc('id')->limit(4)->get()->reverse()->values();$told=fn($op)=>Audit::used(hash('sha256','request:'.$op->id.':failed|'.$staff->id));
same([['succeeded','rejected','rejected','rejected'],[false,true,false,false],['dnsAddRecord','dnsAddRecord'],['@','shop','one']],
    [$steps->pluck('state')->all(),$steps->map($told)->all(),$wire->writes,array_column($wire->records,'name')],'One refusal ends the four steps');
same(['readback_confirmed','management_provider_refused','management_definitely_unsent','management_definitely_unsent'],$steps->pluck('safe_code')->all(),'Only the refused step is the registrar\'s refusal');
$told=fn()=>array_map(fn($row)=>[$row['state'],$row['note']],array_values(array_filter($owners->present($d->fresh())->progress,fn($row)=>$row['label']==='DNS records')));
same([['Failed',RequestStatus::REFUSED],['Completed',null]],$told(),'The customer reads one outcome for each request');
$dnsSend($new);same(['succeeded','rejected'],[$drive()->state,$steps[3]->fresh()->state],'The next save goes through beside the ended one');
// The registrar refuses the account's login while staff save: they read which account to fix, and nothing is queued.
$panel=Filament\Facades\Filament::getCurrentPanel();Illuminate\Support\Facades\Route::name('filament.admin.')->prefix($panel->getPath())->group(fn()=>Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount::registerRoutes($panel));
app('router')->getRoutes()->refreshNameLookups();
$count=$d->operations()->count();$rows=$form();$rows[0]['value']='192.0.2.7';$ms->during=static fn()=>throw new LoginRefused;
$staffPage()->callAction(TestAction::make('edit_dns')->schemaComponent('relationManagerTabs.sheet','content'),['records'=>$rows,'preimage_digest'=>$section()['digest']]);
same([null,true,$count],[$ms->during,collect(fixtureNotifications())->contains('body',RegistrarFacts::refusedLoginHelp((int)$d->server_id)),$d->operations()->count()],'A refused login names the account to fix');
$nativeSuccessful=true;echo "namesilo-dns-form-test.php passed\n";
