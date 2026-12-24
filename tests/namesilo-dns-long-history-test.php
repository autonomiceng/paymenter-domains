<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. A NameSilo domain with a long request history, through the shared DNS editor.
declare(strict_types=1);
require __DIR__.'/Support/namesilo-dns-form.php';
require_once __DIR__.'/Support/fixture-checkpoint.php';
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Cache,DB};
use Paymenter\Extensions\Servers\Domains\Http\FormKeys;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{DomainObservation,ObservationSchema};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\ObservationReader;
use Paymenter\Extensions\Servers\Domains\Presentation\RequestStatus;
use Paymenter\Extensions\Servers\Domains\Support\FreshTransaction;
$setup('dns-long-history',[$a]);storefrontViews();$shop=['name'=>'shop','type'=>'A','address'=>'192.0.2.8','mx_pref'=>10,'ttl'=>3600];
$seed=$submit($d,$driver,'dns',['records'=>[$a,$shop]]);Cache::flush();same('succeeded',$management->run($seed->id,$driver)->state,'Synthetic records are saved');$wire->writes=[];
$restore=nativeRegistrarCheckpoint($clock,$wire,$ms);
$new=['record'=>['type'=>'A','name'=>'new','value'=>'192.0.2.9']];$alias=['type'=>'CNAME','name'=>'shop','value'=>'example.net'];
// A staff save of four new records whose second one is refused.
$rows=$form();foreach(['one','two','three','four'] as $name){$rows[]=['type'=>'A','name'=>$name,'value'=>'192.0.2.9'];}
$wire->answer=fn()=>count($wire->writes)===2?$beside:null;$post($rows);$drive();$wire->answer=null;
$steps=$d->operations()->where('action','dns')->orderByDesc('id')->limit(4)->get()->reverse()->values();
$told=fn()=>array_map(fn($row)=>[$row['state'],$row['note'],$row['changed']],array_values(array_filter($owners->present($d->fresh())->progress,fn($row)=>$row['label']==='DNS records')));
// Later requests push the refused step out of the last 100, and the request keeps its outcome.
$ended=$seed->fresh();$copies=0;$finished=function(int $count,string $action='dns')use($ended,&$copies):void{
    DB::table('domains_operations')->insert(array_map(function()use($ended,$action,&$copies){
        $key=hash('sha256','finished-'.++$copies);$policy=$ended->policy;$policy['management']['sequence']['steps'][0]['key']=$key;
        return $ended->replicate()->forceFill(['action'=>$action,'operation_key'=>$key,'state'=>'rejected','policy'=>$policy,'created_at'=>now(),'updated_at'=>now()])->getAttributes();
    },range(1,$count)));
};
$finished(98-$d->operations()->where('id','>',$steps[3]->id)->count());$all=$told();
same(['Failed',RequestStatus::REFUSED,[['added','A','one']]],end($all),'The oldest request of a full History is told by its refused step and its confirmed one');
// A domain with 300 finished changes works like one with 3.
$restore();$d=$d->fresh();
$opened=function()use($dnsOpen):array{DB::flushQueryLog();DB::enableQueryLog();$status=$dnsOpen()->getStatusCode();$count=count(DB::getQueryLog());DB::disableQueryLog();return [$status,$count];};
$names=fn()=>array_column(array_column($dnsOpen()->getOriginalContent()->getData()['page']->list,'row'),'name');
$finished(3);$opened();$few=$opened();$finished(297);same([200,$few],[$few[0],$opened()],'300 finished changes cost the DNS page no more than 3');
$dnsSend($new);same('succeeded',$drive()->state,'A record is saved');same(['','new','shop'],$names(),'The confirmed change shows before the next sync');
$finished(100,'contacts');$contact=[...$d->operations()->where('action','transfer')->sole()->payload['contacts']['registrant'],'city'=>'New City'];
$r=Request::create('/domains/'.$d->id.'/manage/contacts','POST',['role'=>'all','contact'=>$contact,'opened_contacts_digest'=>OwnedDomains::contactsFormDigest($d->fresh())]);
$r->setUserResolver(fn()=>$user);$r->setLaravelSession($session);$r->request->set('_request_key',FormKeys::issue($r,'owner:'.$d->id.':contacts'));
expect(isset($owners->present($d->fresh())->management['contacts']['actions']['contacts']),'The contacts form is open');same(302,$controller->manage($r,$d->id,'contacts')->getStatusCode(),'The contacts are sent');
$op=$d->operations()->where('action','contacts')->latest('id')->first();for($i=0;$i<4&&$op->fresh()->state==='queued';$i++){Cache::flush();$management->run($op->id,$driver);}
same(['succeeded','New City'],[$op->fresh()->state,OwnedDomains::contacts($d->fresh())['registrant']['city']],'The contacts are saved');
// Those 100 older contact requests are retired after the newer change. The form still opens on what a save checks it against.
$d->operations()->where(['action'=>'contacts','state'=>'rejected'])->update(['updated_at'=>$op->fresh()->updated_at->addMinute()]);
$locked=FreshTransaction::run(fn()=>OwnedDomains::contactsFormDigest($d->fresh(),HoldingLocks::take($d->fresh(),(int)$user->id)['operations']));$shown=$owners->present($d->fresh())->management['contacts'];
same(['New City',$locked],[$shown['saved']['city']??null,$shown['digest']],'The page shows the confirmed contacts, and a save from it is not out of date');
ObservationSchema::install();$observer=new DomainObservation($readBindings,$clock,new AccountReadBudget($clock),observationReader:static fn($b)=>new ObservationReader($b,$dnsExchange,records:true));
$wire->records[]=['name'=>'elsewhere','record_id'=>'elsewhere']+$a;$clock->instant=$clock->now()->modify('+61 seconds');$ms->route='apibatch';Cache::flush();
same('refreshed',$observer->run($d->id),'The next sync runs');$ms->route='api';same(['','elsewhere','new','shop'],$names(),'The sync refreshes the list');
// The first of two steps is confirmed and the second refused, so the list read with the refusal is the newest one.
$clock->instant=$clock->now()->modify('+2 minutes');$wire->answer=$refusing('dnsAddRecord',$beside);$dnsSend(['key'=>$dnsKey('A','192.0.2.8'),'record'=>$alias]);$op=$drive();$wire->answer=null;
same(['rejected',['','elsewhere','new'],$clock->now()->format(DATE_ATOM)],[$op->state,$names(),$d->fresh()->observation['records']['families']['dns']['at']],'A partial save leaves the page open on what is there now');
same(302,$dnsSend(['record'=>['type'=>'A','name'=>'next','value'=>'192.0.2.10']])->getStatusCode(),'The next save goes through there too');
$d->operations()->whereKey($d->operations()->where(['action'=>'dns','state'=>'succeeded'])->max('id'))->update(['policy'=>'damaged']);
same(302,$dnsOpen()->getStatusCode(),'A later change nobody can read closes the list, since it may no longer be complete');
$nativeSuccessful=true;echo "namesilo-dns-long-history-test.php passed\n";
