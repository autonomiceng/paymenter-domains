<?php
// Native owner POSTs need real checkout, encrypted payloads, native sessions and Blade.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/owner-actions.php';
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Cache};
use Paymenter\Extensions\Servers\Domains\Http\{FormKeys};
use Paymenter\Extensions\Servers\Domains\Http\Controllers\{OwnedDomainController, OwnerActionController};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Presentation\DomainPage;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\OwnerSetup;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{DomainManagement, OwnerNameservers};
foreach([0,1]as$i){
    $op=$newTransfer('owner-code-'.$i.'-placeholder.com',$i,true,false);$d=$op->domain;$exact='  Synthetic:Case-Sensitive + % é雪  ';
    foreach(['',"bad\nvalue",str_repeat('x',513),['private']]as$bad){
        $session->forget('_old_input');
        $r=$req($d,'code',['transfer_code'=>$bad,'password'=>'PRIVATE-PASSWORD','auth_code'=>'PRIVATE-AUTH']);$action->code($r,$d->id);
        expect(!$r->request->has('transfer_code'),'Even malformed code is scrubbed');expect(!$session->has('_old_input.transfer_code'),'Code is never flashed');
        same([],$session->get('_old_input',[]),'Code failure flashes no submitted fields');
        expect(!isset($op->fresh()->payload['epp']),'Invalid code not stored');
    }
    $r=$req($d,'code',['transfer_code'=>$exact]);$stale=clone $r;
    $saved=$action->code($r,$d->id);same($exact,$op->fresh()->payload['epp'],'Controller preserves exact encrypted bytes');
    // A paid transfer with incomplete setup only saves the code; no registrar work has started.
    same([route('domains.domains.show',$d->id),OwnerActionController::CODE_SAVED],[$saved->getTargetUrl(),$session->get('domains_status')],'Saved code opens the domain page with what happens next');
    \Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$op->server_id)->update(['processing_enabled'=>false]);
    $session->forget(['domains_status','errors']);
    $saved=$action->code($req($d,'code',['transfer_code'=>$exact]),$d->id);
    same(route('domains.domains.show',$d->id),$saved->getTargetUrl(),'Orders off returns to the domain page after saving');
    expect(!$session->has('errors'),'Orders off saves without errors');
    same(OwnerActionController::CODE_SAVED,$session->get('domains_status'),'Orders off confirms the save without claiming transfer progress');
    \Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$op->server_id)->update(['processing_enabled'=>true]);
    expect(!str_contains(DB::table('domains_operations')->find($op->id)->payload,$exact),'No plaintext at rest');
    expect(!str_contains(json_encode($session->all()),$exact),'No code in session');$replay(fn()=>$action->code($stale,$d->id));
    $r=$req($d,'code',['transfer_code'=>'private-query']);$r->query->set('transfer_code','private-query');$action->code($r,$d->id);
    expect(!$r->query->has('transfer_code'),'Query secret scrubbed');same($exact,$op->fresh()->payload['epp'],'Query code refused');
    $r=$req($d,'code',['transfer_code'=>'foreign'],$other);
    try{$action->code($r,$d->id);expect(false,'Foreign POST refused');}catch(Illuminate\Database\Eloquent\ModelNotFoundException){}
    expect(!$r->request->has('transfer_code'),'Foreign secret scrubbed before ownership refusal');
    // The existing native fixture covers the controller, frozen operation and real Blade notice together.
    $before=$op->fresh();$session->forget(['domains_status','errors']);
    $r=$req($d,'setup',['nameservers'=>$i?"ns1.example.com\nns2.example.com":'','confirmed'=>'1','privacy'=>'1']);
    storefrontViews();app('view')->share('errors',new Illuminate\Support\ViewErrorBag);
    $html=(new OwnedDomainController($owners))->show($r,$d->id)->render();
    same(0,storefrontDom($html)->query('//input[@name="privacy"]')->length,'Privacy is not a setup input');
    $action->setup($r,$d->id);$after=$op->fresh();expect(isset($after->policy['owner_setup']),'Setup without a privacy choice saves');
    same(false,$after->payload['privacy'],'A stray form value cannot override the stored choice');
    same($exact,$after->payload['epp'],'Setup preserves code');same($before->policy['paid_at'],$after->policy['paid_at'],'Setup preserves paid clock');
    same($before->payload['contacts'],$after->payload['contacts'],'Setup preserves contacts');same(MoneyFacts::evidence($before),MoneyFacts::evidence($after),'Setup grants no funding');
    commerceReject(fn()=>operationWrite($after->fresh(),['payload'=>[...$after->payload,'privacy'=>!$after->payload['privacy']]]));
    commerceReject(fn()=>$setup->save($user,$d->id,['nameservers'=>['ns3.example.com','ns4.example.com'],'privacy'=>false]));
    $r=$req($d,'code',['transfer_code'=>'replacement']);$action->code($r,$d->id);same('replacement',$op->fresh()->payload['epp'],'Setup freeze permits separate code correction');
    // The form shows the last full day in the site's zone, and no date once that day is over. Entry stays open until the real cutoff.
    $settings=config('domains');
    foreach(['UTC','Pacific/Auckland','America/Los_Angeles'] as $zone){
        config(['domains'=>['time_zone'=>$zone]+(array)$settings]);$cutoff=$now->modify('+30 days');$midnight=$cutoff->setTimezone(new DateTimeZone($zone))->setTime(0,0);
        $clock->instant=$midnight->modify('-1 second');$last=$owners->present($d->fresh())->transfer;
        same([true,$midnight->modify('-1 day')->format('Y-m-d')],[$last['open'],(new DateTimeImmutable((string)$last['deadline']))->format('Y-m-d')],'Last full day to enter the code: '.$zone);
        $clock->instant=$cutoff->modify('-1 second');$late=$owners->present($d->fresh())->transfer;same([true,null],[$late['open'],$late['deadline']],'No past day on an open form: '.$zone);
    }
    config(['domains'=>$settings]);
    $clock->instant=$now->modify('+30 days');$dto=$owners->present($d->fresh());expect(!$dto->transfer['open'],'Exact UTC cutoff closes entry');
    $r=$req($d,'code',['transfer_code'=>'late']);$action->code($r,$d->id);same('replacement',$op->fresh()->payload['epp'],'POST enforces same exact cutoff');$clock->instant=$now;
}
// The registry says before the transfer whether a domain is signed. Then only its present nameservers keep it working.
$chosen="ns1.example.com\nns2.example.com";$present="ns1.signed.example\nns2.signed.example";
$bare=['nameservers'=>null,'events'=>null,'status'=>null];$lame=['nameservers'=>[['ldhName'=>'ns1.signed.example'],['unicodeName'=>'ns2.signed.example']]];
foreach([['signed',1,true,$chosen,$present],['unsigned',1,false,$chosen,null],['silent',1,null,$chosen,null],['kept',0,true,$chosen,''],
    ['no-expiry',1,true,$chosen,$present,['events'=>[]]],['no-names',1,true,$present,null,$bare],['one-name-unread',1,true,$present,null,$lame]]as$row){
    [$case,$i,$signed,$asked,$allowed]=$row;$more=$row[5]??[];$unchecked=array_key_exists('nameservers',$more);
    $op=$newTransfer('owner-registry-'.$case.'-placeholder.com',$i,true,false);$d=$op->domain;$session->forget(['errors','domains_status']);
    $registry->domain=$signed===null?null:['objectClassName'=>'domain','ldhName'=>strtoupper($d->domain),'status'=>['active'],'secureDNS'=>['delegationSigned'=>$signed],
        'nameservers'=>[['ldhName'=>'NS2.SIGNED.EXAMPLE'],['ldhName'=>'ns1.signed.example.']],
        'events'=>[['eventAction'=>'registration','eventDate'=>'2020-01-01T00:00:00Z'],['eventAction'=>'expiration','eventDate'=>'2027-01-01T00:00:00Z']]];
    if($more){$registry->domain=array_filter([...$registry->domain,...$more],static fn($value)=>$value!==null);}
    $action->setup($req($d,'setup',['nameservers'=>$asked]),$d->id);
    same($allowed===null&&!$unchecked,isset($op->fresh()->policy['owner_setup']),'Other nameservers before a transfer: '.$case);
    $said=$session->get('errors')?->first('nameservers');
    if($unchecked){same(OwnerNameservers::UNCHECKED,$said,'A list nobody can check is not saved, and the refusal says how to go on');continue;}
    if($allowed===null){continue;}
    if($i){foreach(explode("\n",$present)as$host){expect(str_contains($said,$host),'It names the nameservers to keep');}}
    else{same(OwnerNameservers::KEEP,$said,'With no list it says to keep them');}
    $r=$req($d,'setup',['nameservers'=>$allowed]);nativeNormalizeInput($r);$action->setup($r,$d->id);
    expect(isset($op->fresh()->policy['owner_setup']),'The present nameservers are taken');
}
// A signed domain served from under its own name can't move to a registrar that takes no such host, so it is told why, not asked for hosts it can't enter.
$op=$newTransfer('owner-registry-inside-placeholder.com',1,true,false);$d=$op->domain;$session->forget(['errors','domains_status']);
$registry->domain=[...$registry->domain,'ldhName'=>strtoupper($d->domain),'nameservers'=>[['ldhName'=>'ns1.'.$d->domain],['ldhName'=>'ns2.signed.example']]];
$action->setup($req($d,'setup',['nameservers'=>$chosen]),$d->id);
same([false,true],[isset($op->fresh()->policy['owner_setup']),str_contains((string)$session->get('errors')?->first('nameservers'),'under '.$d->domain)],'One host under a signed domain refuses the setup with the reason');
$registry->domain=null;
// A transfer keeps the nameservers the registry lists. Nobody types them, and the list read last is the one sent and saved with the attempt.
$nextStep=static fn($op)=>$owners->present($op->domain->fresh())->order['next']??null;
$sendRound=static function($op,?array $listed)use($state,$makeTransfer,&$engine,$nextStep):array {
    $state->rdapUnknown=$listed===null;$state->nameservers=$listed;$state->sent=null;$makeTransfer(1);$op=$engine->execute($op->id);
    return [$state->sent,$op->acquisitionAttempt()?->transferAdmission()['nameservers']??null,$nextStep($op)];
};
$old=['ns1.old.example','ns2.old.example'];$now2=['ns2.new.example','ns1.new.example','ns3.new.example'];
$state->nameservers=$old;$op=$newTransfer('owner-keeps-ns-placeholder.com',1);
same([null,false],[$nextStep($op),isset($owners->present($op->domain)->actions['setup'])],'Setup asks for nothing');
$state->during=static function(int $read)use($state,$now2):void{$state->nameservers=$now2;};
same([$now2,$now2,null],$sendRound($op,$old),'A list that changed before the send goes as it is now');$state->during=null;
// No list, too short a list or a host this registrar can't take: nothing is sent, and the customer is asked with the reason. An answer later sends it without them.
// While we ask the registry again by ourselves the customer has no step.
foreach(['unread'=>null,'none'=>[],'one'=>['ns1.old.example'],'inside'=>['ns1.%s','ns2.old.example'],'many'=>array_map(fn($n)=>"ns$n.old.example",range(1,14))]as$case=>$listed){
    $op=$newTransfer('owner-ns-'.$case.'-placeholder.com',1);$listed=$listed===null?null:array_map(fn($host)=>sprintf($host,$op->domain->domain),$listed);
    $waits=$case==='unread';same([null,null,$waits?null:'setup_required'],$sendRound($op,$listed),'Nothing is guessed or left out: '.$case);
    expect(($asked=$owners->present($op->domain->fresh()))->setup['reason']!==null&&isset($asked->actions['setup']),'The setup page gives the reason: '.$case);
    same($case==='inside',$asked->setup['asksHost'],'Only a host under the domain asks for others: '.$case);
    same([$waits?'prog':'warn',$waits?'Pending transfer':'Action required',$waits],[DomainPage::notice($asked)['tone'],$asked->status,DomainPage::optionalSetup($asked)],'Only a list we can\'t read again is the customer\'s step: '.$case);
    // Requests off change no word, and the cutoff ends the customer's step before a worker comes by.
    $account=\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$op->server_id);$account->update(['processing_enabled'=>false]);
    $off=$owners->present($op->domain->fresh());same([$asked->status,DomainPage::notice($asked),$asked->setup],[$off->status,DomainPage::notice($off),$off->setup],'Requests off read the same: '.$case);
    $at=$clock->instant;$clock->instant=$at->modify('+31 days');$cut=$owners->present($op->domain->fresh());$clock->instant=$at;$account->update(['processing_enabled'=>true]);
    same([false,null,'Pending transfer','prog'],[isset($cut->actions['setup']),$cut->order['next'],$cut->status,DomainPage::notice($cut)['tone']??null],'Nothing is asked after the cutoff: '.$case);
    $reads=$state->rdap;$sendRound($op,$old);same($reads,$state->rdap,'The registry is not asked at every pass');
    if($case==='inside'){$setup->save($user,$op->domain_id,['nameservers'=>['ns1.chosen.example','ns2.chosen.example']]);$expected=['ns1.chosen.example','ns2.chosen.example'];}
    else{$clock->instant=$clock->instant->modify('+16 minutes');$expected=$old;}
    same([$expected,$expected,null],$sendRound($op,$old),'The next list, or the customer\'s own choice, is sent: '.$case);
}
$state->nameservers=null;$state->rdapUnknown=false;
$state->rdap404=true;$op=$newTransfer('owner-ns-gone-placeholder.com',1);$makeTransfer(1);$op=$engine->execute($op->id);$state->rdap404=false;
same('transfer_not_registered',$op->safe_code,'A domain the registry no longer has is refused, not read again and again');
// Reads end at the cutoff every transfer has, with the hold that tells staff.
$op=$newTransfer('owner-ns-cutoff-placeholder.com',1);$sendRound($op,null);$clock->instant=$now->modify('+31 days');$reads=$state->rdap;$sendRound($op,$old);
same([$reads,null,'held','transfer_setup_review_required'],[$state->rdap,$state->sent,$op->fresh()->state,$op->fresh()->safe_code],'No list by the cutoff is a staff hold');
$cut=$owners->present($op->domain->fresh());same([false,null,'prog'],[isset($cut->actions['setup']),$cut->order['next'],DomainPage::notice($cut)['tone']],'The customer has no step then');
$state->nameservers=null;$clock->instant=$now;
// JSON reaches the same owned boundary with the same form key and secret scrubbing.
$jsonOp=$newTransfer(placeholderComFixtureName('owner-json-code-placeholder.com'),0,true,false);$exactJson='  + % é雪  ';
$base=$req($jsonOp->domain,'code');$data=['transfer_code'=>$exactJson,'_request_key'=>$base->input('_request_key')];
$r=Request::create('/domains/'.$jsonOp->domain_id.'/transfer-code','POST',[],[],[],['CONTENT_TYPE'=>'application/json'],json_encode($data,JSON_THROW_ON_ERROR));
$r->setUserResolver(fn()=>$user);$r->setLaravelSession($session);
nativeNormalizeInput($r);
$action->code($r,$jsonOp->domain_id);same($exactJson,$jsonOp->fresh()->payload['epp'],'JSON code persists exact decoded bytes');
expect(!$r->json()->has('transfer_code')&&!$r->request->has('transfer_code'),'JSON and form input bags are scrubbed');
// Exercise the real global trimming middleware, including native whitespace conversion.
$r=Request::create('/','POST',['transfer_code'=>'  keep  ','other'=>'  trim  ']);
nativeNormalizeInput($r);
same('keep',$r->request->get('transfer_code'),'Unrelated core route transfer_code is trimmed again');
same('trim',$r->request->get('other'),'Other native input transformations unchanged');
foreach(['setup-save','contacts-save','code-save','manage']as$name){$route=Illuminate\Support\Facades\Route::getRoutes()->getByName('domains.domains.'.$name);
    expect(in_array('web',$route->gatherMiddleware(),true),'Native CSRF group retained');expect((bool)array_filter($route->gatherMiddleware(),fn($m)=>str_starts_with($m,'throttle:')),'POST throttled');}
$nativeSuccessful=true;echo "Owner setup/code native POST, exact cutoff, encrypted bytes, replay and trim regressions passed.\n";
