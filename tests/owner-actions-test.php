<?php
// Native owner POSTs need real checkout, encrypted payloads and native sessions.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/owner-actions.php';
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
$op=$newTransfer('owner-code-1-placeholder.com',1,true,false);$d=$op->domain;$exact='  Synthetic:Case-Sensitive + % é雪  ';
$session->forget('_old_input');
$r=$req($d,'code',['transfer_code'=>"bad\nvalue",'password'=>'PRIVATE-PASSWORD','auth_code'=>'PRIVATE-AUTH']);$action->code($r,$d->id);
expect(!$r->request->has('transfer_code'),'Even malformed code is scrubbed');expect(!$session->has('_old_input.transfer_code'),'Code is never flashed');
same([],$session->get('_old_input',[]),'Code failure flashes no submitted fields');
expect(!isset($op->fresh()->payload['epp']),'Invalid code not stored');
$r=$req($d,'code',['transfer_code'=>$exact]);$stale=clone $r;
$action->code($r,$d->id);same($exact,$op->fresh()->payload['epp'],'Controller preserves exact encrypted bytes');
expect(!str_contains(DB::table('domains_operations')->find($op->id)->payload,$exact),'No plaintext at rest');
expect(!str_contains(json_encode($session->all()),$exact),'No code in session');$replay(fn()=>$action->code($stale,$d->id));
$r=$req($d,'code',['transfer_code'=>'private-query']);$r->query->set('transfer_code','private-query');$action->code($r,$d->id);
expect(!$r->query->has('transfer_code'),'Query secret scrubbed');same($exact,$op->fresh()->payload['epp'],'Query code refused');
$r=$req($d,'code',['transfer_code'=>'foreign'],$other);
try{$action->code($r,$d->id);expect(false,'Foreign POST refused');}catch(Illuminate\Database\Eloquent\ModelNotFoundException){}
expect(!$r->request->has('transfer_code'),'Foreign secret scrubbed before ownership refusal');
// Setup saves once and keeps the code, paid clock, contacts and funding.
$before=$op->fresh();$session->forget(['domains_status','errors']);
$r=$req($d,'setup',['nameservers'=>"ns1.example.com\nns2.example.com",'confirmed'=>'1','privacy'=>'1']);
$action->setup($r,$d->id);$after=$op->fresh();expect(isset($after->policy['owner_setup']),'Setup without a privacy choice saves');
same(false,$after->payload['privacy'],'A stray form value cannot override the stored choice');
same($exact,$after->payload['epp'],'Setup preserves code');same($before->policy['paid_at'],$after->policy['paid_at'],'Setup preserves paid clock');
same($before->payload['contacts'],$after->payload['contacts'],'Setup preserves contacts');same(MoneyFacts::evidence($before),MoneyFacts::evidence($after),'Setup grants no funding');
commerceReject(fn()=>operationWrite($after->fresh(),['payload'=>[...$after->payload,'privacy'=>!$after->payload['privacy']]]));
commerceReject(fn()=>$setup->save($user,$d->id,['nameservers'=>['ns3.example.com','ns4.example.com'],'privacy'=>false]));
$r=$req($d,'code',['transfer_code'=>'replacement']);$action->code($r,$d->id);same('replacement',$op->fresh()->payload['epp'],'Setup freeze permits separate code correction');
// Entry stays open until the real cutoff.
$clock->instant=$now->modify('+30 days');$dto=$owners->present($d->fresh());expect(!$dto->transfer['open'],'Exact UTC cutoff closes entry');
$r=$req($d,'code',['transfer_code'=>'late']);$action->code($r,$d->id);same('replacement',$op->fresh()->payload['epp'],'POST enforces same exact cutoff');$clock->instant=$now;
// The registry says before the transfer whether a domain is signed. Then only its present nameservers keep it working.
$chosen="ns1.example.com\nns2.example.com";$present="ns1.signed.example\nns2.signed.example";
foreach([['signed',true,$present],['unsigned',false,null]]as[$case,$signed,$allowed]){
    $op=$newTransfer('owner-registry-'.$case.'-placeholder.com',1,true,false);$d=$op->domain;$session->forget(['errors','domains_status']);
    $registry->domain=['objectClassName'=>'domain','ldhName'=>strtoupper($d->domain),'status'=>['active'],'secureDNS'=>['delegationSigned'=>$signed],
        'nameservers'=>[['ldhName'=>'NS2.SIGNED.EXAMPLE'],['ldhName'=>'ns1.signed.example.']],
        'events'=>[['eventAction'=>'registration','eventDate'=>'2020-01-01T00:00:00Z'],['eventAction'=>'expiration','eventDate'=>'2027-01-01T00:00:00Z']]];
    $action->setup($req($d,'setup',['nameservers'=>$chosen]),$d->id);
    same($allowed===null,isset($op->fresh()->policy['owner_setup']),'Other nameservers before a transfer: '.$case);
    if($allowed===null){continue;}
    $r=$req($d,'setup',['nameservers'=>$allowed]);nativeNormalizeInput($r);$action->setup($r,$d->id);
    expect(isset($op->fresh()->policy['owner_setup']),'The present nameservers are taken');
}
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
// The registry changes the list between the lookup and the paid preflight: the list read last is sent and saved.
$state->during=static function(int $read)use($state,$now2):void{$state->nameservers=$now2;};
same([$now2,$now2,null],$sendRound($op,$old),'transfer.nameservers: A list that changed before the send goes as it is now');$state->during=null;
// Two lookups come before the send. The newest list read goes, never the older saved one, also from an answer without an expiry date.
$last=['ns1.last.example','ns2.last.example'];
foreach(['fails'=>[false,null,$now2],'fails after one without a date'=>[true,null,$now2],'has no date'=>[false,$last,$last]]as$case=>[$undated,$second,$sent]){
    $op=$newTransfer('owner-ns-last-'.str_replace(' ','-',$case).'-placeholder.com',1);$lookups=0;
    $state->during=static function()use($state,$now2,$undated,$second,&$lookups):void{
        $final=++$lookups>1;$state->nameservers=$final?$second:$now2;$state->rdapUnknown=$final&&$second===null;$state->rdapUndated=$final||$undated;
    };
    same([$sent,$sent,null],$sendRound($op,$old),'The last lookup before the send '.$case);
    $state->during=null;$state->rdapUnknown=$state->rdapUndated=false;
}
// No list or an empty one: nothing is sent, and the customer is asked with the reason. An answer later sends it without them.
// While we ask the registry again by ourselves the customer has no step.
foreach(['unread'=>null,'none'=>[]]as$case=>$listed){
    $op=$newTransfer('owner-ns-'.$case.'-placeholder.com',1);
    $waits=$case==='unread';same([null,null,$waits?null:'setup_required'],$sendRound($op,$listed),'Nothing is guessed or left out: '.$case);
    expect(($asked=$owners->present($op->domain->fresh()))->setup['reason']!==null&&isset($asked->actions['setup']),'The setup page gives the reason: '.$case);
    $clock->instant=$clock->instant->modify('+16 minutes');
    same([$old,$old,null],$sendRound($op,$old),'The next list is sent: '.$case);
}
$state->nameservers=null;$state->rdapUnknown=false;
$state->rdap404=true;$op=$newTransfer('owner-ns-gone-placeholder.com',1);$makeTransfer(1);$op=$engine->execute($op->id);$state->rdap404=false;
same('transfer_not_registered',$op->safe_code,'A domain the registry no longer has is refused, not read again and again');
// Reads end at the cutoff every transfer has, with the hold that tells staff.
$op=$newTransfer('owner-ns-cutoff-placeholder.com',1);$sendRound($op,null);$clock->instant=$now->modify('+31 days');$reads=$state->rdap;$sendRound($op,$old);
same([$reads,null,'held','transfer_setup_review_required'],[$state->rdap,$state->sent,$op->fresh()->state,$op->fresh()->safe_code],'No list by the cutoff is a staff hold');
$state->nameservers=null;$clock->instant=$now;
// JSON reaches the same owned boundary with the same form key and secret scrubbing.
$jsonOp=$newTransfer(placeholderComFixtureName('owner-json-code-placeholder.com'),0,true,false);$exactJson='  + % é雪  ';
$base=$req($jsonOp->domain,'code');$data=['transfer_code'=>$exactJson,'_request_key'=>$base->input('_request_key')];
$r=Request::create('/domains/'.$jsonOp->domain_id.'/transfer-code','POST',[],[],[],['CONTENT_TYPE'=>'application/json'],json_encode($data,JSON_THROW_ON_ERROR));
$r->setUserResolver(fn()=>$user);$r->setLaravelSession($session);
nativeNormalizeInput($r);
$action->code($r,$jsonOp->domain_id);same($exactJson,$jsonOp->fresh()->payload['epp'],'JSON code persists exact decoded bytes');
expect(!$r->json()->has('transfer_code')&&!$r->request->has('transfer_code'),'JSON and form input bags are scrubbed');
foreach(['setup-save','contacts-save','code-save','manage']as$name){$route=Illuminate\Support\Facades\Route::getRoutes()->getByName('domains.domains.'.$name);
    expect(in_array('web',$route->gatherMiddleware(),true),'Native CSRF group retained');expect((bool)array_filter($route->gatherMiddleware(),fn($m)=>str_starts_with($m,'throttle:')),'POST throttled');}
$nativeSuccessful=true;echo "Owner code and setup POST, exact cutoff, encrypted bytes, replay and nameserver sends passed.\n";
