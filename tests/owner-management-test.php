<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Offline native management boundary.
declare(strict_types=1);
require __DIR__.'/Support/management.php';
require __DIR__.'/Support/owner-management.php';

// The default nameservers above now answer. Both the form and stored readback use the actual host records.
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;
use Paymenter\Extensions\Servers\Domains\Management\Records\OwnerRecords;
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementProgress;
use Illuminate\Support\Facades\Cache;
$readZone=static function()use($d,$state,$driver,$clock){
    ObservationRecords::save($d->fresh(),['dns'=>['state'=>'complete','records'=>$state->dns],'srv'=>['state'=>'complete','records'=>[]]],$clock->now(),$driver->observationCapabilities());
};
$forward=static fn()=>$owners->present($d->fresh())->management['forwarding']??null;
$other=['name'=>'mail','type'=>'TXT','address'=>'keep','mx_pref'=>10];
$state->dns=[$other];$readZone();same(null,$forward(),'An existing record rules out setup');
$state->dns=[['type'=>'URL','name'=>'www','address'=>'https://example.org','mx_pref'=>10]];$readZone();
same([null,[]],[$forward()['state'],$forward()['actions']],'An individual redirect stays in the DNS list');
$state->dns=[];$readZone();same(false,$forward()['state'],'Empty domain can start forwarding');
foreach (['ftp://example.org','https:///path','https://example.org/'.str_repeat('a',2048)] as $invalid) {
    commerceReject(fn()=>$driver->validate('forwarding',['before'=>false,'target'=>$invalid],$d->domain));
}
$first='https://example.org';$next='http://example.org/shop?q=1';
// A refused address comes back in the form it was typed in, and nothing else does.
$session->forget(['_old_input','domains_failed_form']);$typed='ftp://typed.example.org';
$controller->manage($r=$post('forwarding',['digest'=>$forward()['digest'],'target'=>$typed,'password'=>'PRIVATE']),$d->id,'forwarding');
same(['target'=>$typed],$session->get('_old_input'),'Only the address is kept');
same(['target'],$session->get('errors')->keys(),'The refusal is about the address');app('view')->share('errors',$session->get('errors'));
$shown=static fn()=>(new Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedDomainController($owners))->show($r,$d->id)->render();
$field=static fn(string $of='value')=>storefrontDom($shown())->query('//input[@name="target"]')->item(0)?->getAttribute($of);
same($typed,$field(),'dns.forwarding-refused: The form keeps the address');same(1,storefrontDom($shown())->query('//dialog[@id="edit-forwarding"]//*[@id="'.$field('aria-describedby').'"]')->length,'Its reason is in the dialog');
// Any other refusal of this form is said in the dialog too, where the customer can act on it.
$controller->manage($r=$post('forwarding',['digest'=>'older','target'=>$first]),$d->id,'forwarding');app('view')->share('errors',$session->get('errors'));
same([['owner_action'],1],[$session->get('errors')->keys(),storefrontDom($shown())->query('//dialog[@id="edit-forwarding"]//*[@role="alert"]')->length],'A stale form says so in the dialog');
$session->put('domains_failed_form','another form');same('',$field(),'Another form\'s address stays out');$session->forget(['_old_input','domains_failed_form','errors']);app('view')->share('errors',new Illuminate\Support\ViewErrorBag);
// A nameserver form opened while forwarding was off, sent once the forward is queued.
$open=$post('nameservers',['nameservers'=>"ns1.example.net\nns2.example.net"]);
foreach ([[$first,'','succeeded'],[false,'refused','rejected'],[$next,'','succeeded'],[false,'','succeeded'],[$first,'SetHosts','uncertain']] as [$target,$fault,$expected]) {
    Cache::flush();$state->calls=[];$state->fault=$fault;$row=$forward();
    $input=['digest'=>$row['digest']]+($target?['target'=>$target]:['stop'=>'1']);
    $controller->manage($post('forwarding',$input),$d->id,'forwarding');
    $op=$d->operations()->where('action','forwarding')->latest('id')->firstOrFail();
    $queued=$owners->present($d->fresh())->management;
    same([[],[]],[$queued['dns']['actions'],$queued['nameservers']['actions']],'A queued forward withholds competing editors');
    // A failed read, of the records or of everything, leaves the running change on the page without its form.
    $kept=$d->fresh()->observation;
    foreach (['records'=>static fn()=>ObservationRecords::failPrimary($d->fresh(),$clock->now()),'all'=>static fn()=>$d->fresh()->update(['observation'=>null])] as $lost=>$lose) {
        $lose();$left=$forward();same([null,true,[],$op->id],[$left['state'],$left['unread'],$left['actions'],$left['progress']['id']],'The running change stays: '.$lost);
        same($lost==='records',domainPage($shown())['forwarding']['state']===Paymenter\Extensions\Servers\Domains\Presentation\State::CouldntRead->value,'Only a failed read says so: '.$lost);
        $d->fresh()->update(['observation'=>$kept]);
    }
    if ($open) {
        $had=$d->operations()->where('action','nameservers')->count();
        $controller->manage($open,$d->id,'nameservers');$open=null;
        same($had,$d->operations()->where('action','nameservers')->count(),'A queued forward refuses a nameserver form opened before it');
    }
    same($expected,$management->run($op->id,$driver)->state,'Forwarding outcome');
    $management->run($op->id,$driver);
    same(1,count(array_filter($state->calls,fn($call)=>$call[0]==='SetHosts')),'A forward uses one host save');
    $progress=ManagementProgress::for($d->fresh())['forwarding'];
    same([$expected==='rejected',$expected==='uncertain'],[$progress['refused'],$progress['unknown']],'The row separates refusal and uncertainty');
    $saved=OwnerRecords::forDomain($d->fresh())['dns'];
    same($fault?$row['state']:$target,OwnerRecords::pair($saved),'dns.forwarding: Both sources agree after readback');
    if ($expected==='succeeded' && $target===$first) {
        $state->dns[]=$other;$readZone();
        same($first,$forward()['state'],'An unrelated record leaves the existing forward visible');
    }
    if (!$target && !$fault) {
        same([$other],$state->dns,'Stop keeps other records');
        $stopped=$forward();
        same([false,[]],[$stopped['state']??null,$stopped['actions']??null],'Stop stays visible without setup when another record remains');
        $state->dns=[];$readZone();
    }
}
// Staff close the last change, still unconfirmed. Other changes work again, so its row stops saying they are paused.
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{StaffOperationReview, StaffOperations};
$said=static fn()=>storefrontDom($shown())->query('//li[@id="forwarding"]//*[@data-unknown]/*[@class="domains-sub"]')->item(0)?->textContent;
$paused=$said();
$staff=commerceUser();$staff->update(['role_id'=>App\Models\Role::create(['name'=>'Closes changes','permissions'=>['admin.domains.view','admin.domains.manage',StaffOperationReview::permission('mark_failed')]])->id]);
$key=StaffOperationReview::ticket($staff->id,$d->id,$op->id,'mark_failed',StaffOperationReview::stamp($op->fresh(),$d->fresh()),$clock);
(new StaffOperations($clock))->run($staff,$d->id,$op->id,'mark_failed',$key,'Synthetic outcome');
same([true,false],[ManagementProgress::for($d->fresh())['forwarding']['unknown'],ManagementProgress::for($d->fresh())['forwarding']['pending']],'The closed change blocks nothing');
expect($paused&&$said()&&$said()!==$paused,'The row says something else once nothing is paused');
// The owner changes the registrant, and the registrar's reply reads it back.
Cache::flush();$changed=[...$registrant,'first_name'=>'Changed'];
$controller->manage($post('contacts',['role'=>'all','contact'=>$changed]),$d->id,'contacts');
$op=$d->operations()->where('action','contacts')->latest('id')->firstOrFail();
same(['succeeded','Changed'],[$management->run($op->id,$driver)->state,Paymenter\Extensions\Servers\Domains\Management\Contacts\SavedContacts::contacts($d->fresh())['registrant']['first_name']],'domain.contacts-change: Change the owner\'s details.');
// A change in progress: its owner polls it, another customer cannot, and the answer holds no request key or payload.
$queued=$management->request($user,$d->id,'lock',['locked'=>!($owners->present($d->fresh())->management['lock']['state']??false)],hash('sha256','owner-progress'),$driver);
$poll=static function(App\Models\User $who)use($owners,$d){$r=Illuminate\Http\Request::create('/domains/'.$d->id.'/management-status');$r->setUserResolver(fn()=>$who);return (new Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedDomainController($owners))->status($r,$d->id)->getContent();};
$told=$poll($user);same([$queued->id,true],[json_decode($told,true)['lock']['id']??null,json_decode($told,true)['lock']['pending']??null],'The owner polls a change in progress');
expect(!str_contains($told,$queued->operation_key)&&!str_contains($told,'payload'),'The progress answer holds no request key or payload');
$seen=true;try{$poll(commerceUser());}catch(Illuminate\Database\Eloquent\ModelNotFoundException){$seen=false;}
same(false,$seen,'Another customer cannot poll this domain\'s progress');
