<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Synthetic shared DNS editor coverage.
declare(strict_types=1);
require __DIR__.'/Support/namesilo-dns-form.php';
require_once __DIR__.'/Support/fixture-checkpoint.php';
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth,Cache,DB};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Http\Controllers\{OwnedDomainController,OwnerActionController};
use Paymenter\Extensions\Servers\Domains\Http\FormKeys;
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use Paymenter\Extensions\Servers\Domains\Data\NameserverEvidence;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationProjection;
use Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds;
use Paymenter\Extensions\Servers\Domains\Presentation\RequestStatus;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\OwnerSetup;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{DomainManagement, OwnerPorts};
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
$drive=function()use($latest,$management,&$driver){$op=$latest();for($i=0;$i<4&&$op->fresh()->state==='queued';$i++){Cache::flush();$management->run($op->id,$driver);}return $op->fresh();};
$refusing=fn(string $refused,array|string $reply)=>fn(string $cmd)=>$cmd===$refused?$reply:null;
$beside=['code'=>280,'detail'=>'Cannot add or modify a record if an A, AAAA, MX, TXT, SRV, CAA with the same host already exists.'];$invalid=['code'=>210,'detail'=>'Invalid IPv4 address'];$missing=['code'=>280,'detail'=>'record_id missing or invalid'];
$new=['record'=>['type'=>'A','name'=>'new','value'=>'192.0.2.9']];$text=['type'=>'TXT','name'=>'shop','value'=>'moved'];$alias=['type'=>'CNAME','name'=>'shop','value'=>'example.net'];$old=['type'=>'A','name'=>'shop','value'=>'192.0.2.8'];
$changed=fn(string $name,string $ip)=>function()use($wire,$beside,$name,$ip):array{$wire->records[]=['name'=>$name,'type'=>'A','address'=>$ip,'mx_pref'=>10,'record_id'=>'other','ttl'=>7207];return $beside;};
$waits=['uncertain',true,null,['dnsAddRecord'],422];$got=[];
$cases=[ // What is sent, what the registrar says to it, and then: the state, whether it holds the page, the record that comes back and why, the writes, and the answer to the next save.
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
// More than 100 requests on the domain, freshly synced: the refusal's list is the newest one read, so the page keeps showing it and staff can save again.
$restore();$d=$d->fresh();$raw=[...$latest()->getRawOriginal(),'state'=>'rejected'];unset($raw['id']);
foreach(range(1,101) as $i){DB::table('domains_operations')->insert([...$raw,'operation_key'=>hash('sha256','history-'.$i)]);}
$seen=$d->observation;$seen['records']['sequence']=$seen['management_sequence'];$d->update(['observation'=>$seen]);$clock->instant=$clock->now()->modify('+2 minutes');
$wire->answer=$refusing('dnsAddRecord',$invalid);$post([...$form(),$new['record']]);$op=$drive();$wire->answer=null;
same(['rejected',200,$clock->now()->format(DATE_ATOM)],[$op->state,$dnsOpen()->getStatusCode(),$d->fresh()->observation['records']['families']['dns']['at']],'A long history does not close the page on a refusal');
$post([...$form(),$new['record']]);same('succeeded',$drive()->state,'The next save goes through there too');
$nativeSuccessful=true;echo "namesilo-dns-form-test.php passed\n";
