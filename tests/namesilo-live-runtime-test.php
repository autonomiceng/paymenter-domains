<?php
// Synthetic installed Live composition only; no provider access or activation proof.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;
require __DIR__.'/native-app.php';
require __DIR__.'/Support/namesilo-live.php';
use Paymenter\Extensions\Servers\Domains\Catalogue\{Context, Query as OfferQuery};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Offers;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\StatusRead;
use App\Models\{Credit, Service};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestOffers;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts;
use Paymenter\Extensions\Servers\Domains\Operations\{ExecutionRecord, OperationFailure, OperationRefused, WriteHeld};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountReadBudget, LiveActivation, LiveReservations, LocalAccountEnrollment, RegistrarBalances};
use Paymenter\Extensions\Servers\Domains\Registration\Execution\ContactStepRetries;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Action, AttemptEvidence, Environment, Money, Query, RequestBudget, RequestContext, RequestOrigin, SendState, TransferStatus};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationClaims, ProfileAttempt};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\LiveReservationLimit;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperations;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReviewRefused;
// Report both missing installation seams on the base, before testing their retained guards.
$missing=[];
if(!$ports->registered($account)||!$ports->accepted($account)){$missing[]='Built-in Live runtime must compose the existing engines before activation';}
try{$reader=$bindings->reader($server->id);}catch(\Throwable){$missing[]='Built-in Live enrollment must install its admitted holding reader';}
expect($missing===[],implode('; ',$missing));
same([], $GLOBALS['liveCalls'],'Composition and readiness are local');
same(['register'=>false,'transfer'=>false],$ports->acquisitionGates($account),'Deployment flags alone cannot grant acquisition');
expect(!$account->fresh()->processing_enabled,'Composition cannot enable processing');
expect(!$reader instanceof \Paymenter\Extensions\Servers\Domains\Contracts\AdmittedRegistrarDriver,'Reader exposes no writer');
$usage=fn()=>(new LiveReservations(new NameSiloLiveReservationPolicy))->usage($binding);
same('123.45',$bindings->reader($server->id,true)->balance($context())->evidence()->balance?->amount,'Balance-only entry uses admitted reader');
same(true,$reader->readDomain('example.com',$context())->evidence()->domain?->owned,'Installed holding reads normalize ownership');
$attempt=new AttemptEvidence($binding,new Query('example.com',Action::Transfer,1),'live-runtime-transfer',1,ExecutionRecord::RecordedNull,SendState::PossiblySent,$clock->now()->modify('-1 minute'),$clock->now());
same(TransferStatus::Pending,$reader->reconcile($attempt, $context(), StatusRead::Poll)->result()->evidence()->transfer,'Installed pending poll uses existing status adapter');
same(['used'=>3,'spend_micros'=>0],$usage(),'Read and poll attempts share the existing durable ledger');
$balances=new RegistrarBalances($bindings,$clock,new AccountReadBudget($clock));$balances->daily($account);$balances->daily($account);
same(4,count($GLOBALS['liveCalls']),'Daily balance due claim sends once');
same(4,$usage()['used'],'Daily worker uses admitted accounting');
$initial=$composition();
foreach(RuntimePorts::TYPES as $key=>$type){expect($initial[$key] instanceof $type,'Real shared runtime port: '.$key);}
expect($ports->dedicatedObservationReader($binding) instanceof ObservationReader,'Dedicated read-only observation is installed');
expect($ports->observationReader($binding)->bindsTo($binding),'Observation reader has the same immutable account');
$turnOn();
expect($engine->current($binding),'Synthetic receipt models local activation only');
expect(Offers::salesFeature($binding,'register',false),'Live catalogue recognizes the accepted registration choice');
same(['register'=>true,'transfer'=>true],$ports->acquisitionGates($account),'The current approval alone opens the installed acquisition gates');
$cached=$composition();$features=(new \ReflectionProperty($cached['renewal'],'features'))->getValue($cached['renewal']);
expect($features->renewal&&$features->management,'Current reviewed renewal and management choices reach the shared engines');
$deny=static function(callable $work):void {
    $before=count($GLOBALS['liveCalls']);$refused=false;
    try{$work();}catch(\Throwable $e){$refused=true;expect(!str_contains($e->getMessage().$e->getTraceAsString(),'placeholder-live-key'),'Refusal redacts credentials');}
    expect($refused,'Stale or unadmitted handle must refuse');same($before,count($GLOBALS['liveCalls']),'Refusal performs no physical send');
};
$accepted=(new \ReflectionProperty($cached['renewal'],'accepted'))->getValue($cached['renewal']);
$accepted->requireCurrent($binding);
// Each retained engine also has to honor later withdrawals, without rebuilding its objects.
$save('domains_namesilo_renewal',['fingerprint'=>$binding->fingerprint,'enabled'=>false]);
$deny(fn()=>$accepted->requireCurrent($binding));
$save('domains_namesilo_renewal',['fingerprint'=>$binding->fingerprint,'enabled'=>true]);
$cached=$composition();
$accepted=(new \ReflectionProperty($cached['renewal'],'accepted'))->getValue($cached['renewal']);$accepted->requireCurrent($binding);
$exchange=(new \ReflectionProperty(\Paymenter\Extensions\Servers\Domains\Contracts\ManagementProtocol::class,'exchange'))->getValue($cached['management_protocol'])->getValue();
$transport=(new \ReflectionFunction($exchange))->getClosureThis();
$credentialCheck=(new \ReflectionProperty(AdmittedTransport::class,'credentials'))->getValue($transport)->getValue();
DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>true]);
expect(is_array($credentialCheck(true)),'Current receipt and Orders On pass the final local credential guard');
$receipt(false);
expect(!Offers::salesFeature($binding,'register',false),'Withdrawing the approval closes catalogue sales');
same(['register'=>false,'transfer'=>false],$ports->acquisitionGates($account),'An account without its approval has every acquisition gate closed');
$deny(fn()=>$credentialCheck(true));
$receipt();
// The same installed Live account can publish the complete price list without per-ending configuration.
$catalogue=$publishPrices();
foreach(range(1,10) as $years){
    $sale=$catalogue->readOffers(new OfferQuery($binding,['com'],'register',$years),Context::Public)[0];
    expect($sale->available,'Live .com registration for '.$years.' years. '.$sale->reason);
}
// Exercise the installed transports with armed grants. The guard hook runs after credentials and cURL setup.
$profilesFor=static function()use($composition) {
    $runtime=$composition();
    $registration=(new \ReflectionProperty($runtime['acquisition'],'registration'))->getValue($runtime['acquisition']);
    return (new \ReflectionProperty($registration,'profiles'))->getValue($registration);
};
$liveTransport=static function()use($composition):AdmittedTransport {
    $runtime=$composition();
    $exchange=(new \ReflectionProperty(\Paymenter\Extensions\Servers\Domains\Contracts\ManagementProtocol::class,'exchange'))
        ->getValue($runtime['management_protocol'])->getValue();
    return (new \ReflectionFunction($exchange))->getClosureThis();
};
$purchaseParams=['domain'=>'example.com','auto_renew'=>0,'private'=>0];
// Transfers stop alone only when the site admin withdraws their dated answer. Site config never changes inside a request,
// so a withdrawal during a send is the approval's, as for a registration.
$transferAnswer=static function(bool $on)use($identity,$history):void {
    $accounts=config('domains.namesilo_live.accounts');$accounts[$identity]['evidence']['history']['transfer']=$on?$history:null;config(['domains.namesilo_live.accounts'=>$accounts]);
};
$contactParams=['fn'=>'Synthetic','ln'=>'Contact'];
$finalCheck=false;$queryCount=0;$withdrawOn=null;$withdraw=null;
DB::listen(static function($query)use(&$finalCheck,&$queryCount,&$withdrawOn,&$withdraw):void {
    if($finalCheck&&str_starts_with($query->sql,'select')&&in_array(LocalAccountEnrollment::KEY,$query->bindings,true)
        &&++$queryCount===$withdrawOn){
        $finalCheck=false;$withdraw(false);
    }
});
$GLOBALS['finishFinalCheck']=static function()use(&$finalCheck):void {$finalCheck=false;};
$send=static function(string $feature,string $command,array $params,?Money $cost,callable $hook)use($liveTransport):array {
    $sendTransport=$liveTransport();$grant=$sendTransport->reservation;$before=count($GLOBALS['liveCalls']);$refused=false;
    config(['domains.provider_send_guard'=>static function($provider,$env,$wireCommand)use($command,$hook):void {
        if($wireCommand===$command){$hook();}
    }]);
    try {
        $unconsumed=$grant->run($feature,77,static function()use($grant,$sendTransport,$command,$params,$cost,&$refused):bool {
            $grant->reserve($command,$params,$cost);
            try {($sendTransport->exchange())('https://www.namesilo.com/apibatch',$command,$params,25000);}
            catch (LiveReservationLimit) {$refused=true;}
            return $grant->unconsumed(77);
        });
    } finally {config(['domains.provider_send_guard'=>null]);}
    return [$refused,$unconsumed,count($GLOBALS['liveCalls'])-$before];
};
$arm=static function()use(&$finalCheck,&$queryCount):void {$queryCount=0;$finalCheck=true;};
$results=[];
foreach ([
    'registration'=>['registerDomain',$purchaseParams+['years'=>1],$receipt,new Money('1.00','USD')],
    'transfer'=>['transferDomain',$purchaseParams,$receipt,new Money('1.00','USD')],
    'management'=>['contactAdd',$contactParams,$receipt,null],
] as $feature=>[$command,$params,$toggle,$cost]) {
    if($feature==='management'){$transferAnswer(false);}
    // Measure the last credential query on this route, then withdraw there during a fresh final check.
    same([false,false,1],$send($feature,$command,$params,$cost,$arm),'Current '.$feature.' reaches the wire');
    $finalCheck=false;expect($queryCount>0,'Final credential queries ran for '.$feature);
    $withdrawOn=$queryCount;$withdraw=$toggle;
    $results[$feature.' during final check']=$send($feature,$command,$params,$cost,$arm);
    $finalCheck=false;same($withdrawOn,$queryCount,'Withdrawal ran during the final credential query for '.$feature);
    $withdrawOn=null;$toggle(true);
    if($feature==='management'){$transferAnswer(true);}
}
$claims=new OperationClaims($bindings,$clock,$caps);
$staffOperations=new StaffOperations($clock);

$creditMinor=static fn():int=>PricingRule::minor((string)(Credit::where('user_id',$user->id)
    ->where('currency_code','USD')->value('amount')??'0.00'));
$refundTicket=static fn(Operation $op):string=>StaffOperationReview::ticket(
    $staff->id,$op->domain_id,$op->id,'refund',StaffOperationReview::stamp($op,$op->domain),$clock);
$cancel=static fn(Operation $op,string $ticket)=>$staffOperations->run(
    $staff,$op->domain_id,$op->id,'refund',$ticket,'Customer requested cancellation');
$closedResults=$expectedClosures=[];
$GLOBALS['liveProfileReply']=$profileReply;
foreach($orders as $action=>$scenarios){
    $parent=$receipt;
    // Transfers stop alone with their dated answer; registrations stop only with the switch.
    $other=$action==='register'?$transferAnswer:static fn(bool $on=true)=>null;
    $other(false);
    foreach($scenarios as $scenario=>$id){
        $profiles=$profilesFor();$claim=$claims->claim($id);
        expect($claim!==null,'A funded '.$action.' receives its installed parent claim');
        $before=count($GLOBALS['liveCalls']);$held=null;
        config(['domains.provider_send_guard'=>static function($provider,$env,$command)use($arm):void {if($command==='contactAdd'){$arm();}}]);
        $GLOBALS['liveFail']=$scenario==='lost';
        try{$profiles->prepare($claim[0],$context());}catch(WriteHeld $error){$held=$error->reason;}
        finally{$finalCheck=false;unset($GLOBALS['liveFail']);config(['domains.provider_send_guard'=>null]);}
        $row=ProfileAttempt::load($id);
        $physical=array_slice($GLOBALS['liveCalls'],$before);
        if($scenario==='allowed'){
            same([null,'verified',['contactAdd','contactList']],[$held,$row->state(),$physical],'Funded '.$action.' uses its own acceptance for contact creation: '.json_encode([$held,$row->state(),$physical]));
            expect($queryCount>0,'Acquisition contact ran final credential queries');
            $withdrawOn=$queryCount;$withdraw=$parent;
            continue;
        }
        if($scenario==='withdrawn'){
            same($withdrawOn,$queryCount,'Withdrawal ran during the final credential query for '.$action.' contact');
            $results[$action.' contact during final check']=[$held,$row->state(),$row->facts->sendState->value,$physical];
            $withdrawOn=null;
            $parent(true);
        }else{
            same(['uncertain','possibly_sent',['contactAdd']],[$row->state(),$row->facts->sendState->value,$physical],
                'A lost reply after consuming the contact grant leaves the contact unresolved');
        }
        expect($row->dispatched(),'Both contact outcomes retain the spent contact grant');
        $op=$claims->finish($claim[0],holdReason:$held);
        same(['held','contact_profile_proof_required',false],[$op->state,$op->safe_code,$op->acquisitionAttemptFacts()?->sealed()],
            'The contact failure holds the funded purchase without sealing it');
        expect(!RequestOffers::relevant('release',$op)&&!ContactStepRetries::readmit($op->id,$clock),
            'A terminal contact cannot be readmitted after acceptance is restored');
        $creditBefore=$creditMinor();$refusal=null;
        if($scenario==='lost'){
            // Once NameSilo shows the domain, the purchase may have gone through: no close and no return.
            $op->domain->update(['provider_domain_id'=>'synthetic-provider-id']);
            try{$cancel($op->fresh(),$refundTicket($op->fresh()));}catch(OperationRefused $e){$refusal=$e->reason;}
            same([false,OperationFailure::ProviderEvidence,'held',0],[RequestOffers::relevant('refund',$op->fresh()),$refusal,$op->fresh()->state,$creditMinor()-$creditBefore],
                'Staff cannot close or return payment once the purchase may have been sent');
            $op->domain->update(['provider_domain_id'=>null]);$op->refresh();$refusal=null;
        }
        // A possibly sent contact with no purchase sent bought nothing, so staff can close and return payment once.
        $offered=RequestOffers::relevant('refund',$op);$ticket=$refundTicket($op);
        try{$cancel($op,$ticket);}catch(OperationRefused $e){$refusal=$e->reason;}
        $current=$op->fresh();
        if($refusal===null){
            try{$cancel($current,$ticket);throw new \LogicException('A completed cancellation ticket cannot replay');}
            catch(StaffReviewRefused){}
        }
        $return=\MoneyFacts::returnOf($current)??[];
        $closedResults[$action.' '.$scenario]=[$offered,$refusal?->value,$current->state,$current->domain->status,
            Service::findOrFail($current->service_id)->status,$return['minor']??null,$return['currency']??null,
            $return['to']??null,$creditMinor()-$creditBefore,array_key_exists('epp',$current->payload)];
        $expectedClosures[$action.' '.$scenario]=[true,null,'rejected',$action==='register'?'registration_rejected':'transfer_rejected',
            Service::STATUS_CANCELLED,PricingRule::minor($op->amount),'USD','account_credit',PricingRule::minor($op->amount),false];
        same($physical,array_slice($GLOBALS['liveCalls'],$before),'Staff disposition and retry checks make no extra registrar calls');
        same([$row->state(),$row->facts->token->attemptId,$row->facts->sendState],[ProfileAttempt::load($id)->state(),ProfileAttempt::load($id)->facts->token->attemptId,ProfileAttempt::load($id)->facts->sendState],'Staff disposition retains the original contact evidence');
    }
    $parent(true);$other(true);
}
unset($GLOBALS['liveProfileReply']);$GLOBALS['finishFinalCheck']=null;
$expected=array_fill_keys([
    'registration during final check','transfer during final check','management during final check',
],[true,true,0]);
$expected+=array_fill_keys(['register contact during final check','transfer contact during final check'],
    ['contact_profile_proof_required','unsent','definitely_unsent',[]]);
same($expectedClosures,$closedResults,'Each funded purchase that was never sent allows one exact staff return');
same($expected,$results,'Live withdrawal leaves grants unconsumed and contacts definitely unsent: '.json_encode($results));
// A changed site list comes with a new process, so the reader is built under it.
$transferAnswer(false);
same(TransferStatus::Pending,$bindings->reader($server->id)->reconcile($attempt, $context(), StatusRead::Poll)->result()->evidence()->transfer,'A withdrawn transfer answer retains bound recovery polling');
$transferAnswer(true);
// Use the engine's real request authority with a synthetic holding snapshot.
$guarded=$composition();
$owner=77;$domain=new \Paymenter\Extensions\Servers\Domains\Models\Domain(['user_id'=>$owner,'status'=>'active']);
$holding=['domain'=>$domain,'account'=>$account->fresh(),'server'=>$server,'staff'=>null,'service'=>new \App\Models\Service(['user_id'=>$owner,'status'=>'active']),'user'=>(new \App\Models\User)->forceFill(['id'=>$owner]),'cancel'=>collect()];
$authority=new \ReflectionMethod($guarded['management'],'authority');
// Changes have nothing saved of their own: the approval and the switch are all they ask.
foreach(['lock','privacy_enable','glue_add'] as $action){
    $authority->invoke($guarded['management'],$holding,$owner,$action,$guarded['management_protocol'],null,true);
}
$server->settings()->where('key',LiveActivation::KEY)->delete();
$deny(fn()=>$authority->invoke($guarded['management'],$holding,$owner,'lock',$guarded['management_protocol'],null,true));
$receipt();DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>false]);
$cached=$composition();$accepted=(new \ReflectionProperty($cached['renewal'],'accepted'))->getValue($cached['renewal']);$accepted->requireCurrent($binding);
$server->settings()->where('key',LiveActivation::KEY)->delete();
$deny(fn()=>$accepted->requireCurrent($binding));same(['register'=>false,'transfer'=>false],$ports->acquisitionGates($account),'Receipt withdrawal closes writes but preserves recovery composition');
same('123.45',$reader->balance($context())->evidence()->balance?->amount,'Receipt withdrawal retains admitted read-only recovery');
$receipt();
$listed=config('domains.namesilo_live.accounts');config(['domains.namesilo_live.accounts'=>[]]);expect(!$ports->accepted($account),'An account off the site list closes automatic runtime');$deny(fn()=>$reader->balance($context()));
// The entry is found by the account's exact Live account ID: a row whose fingerprint is anything else admits no account.
config(['domains.namesilo_live.accounts'=>array_map(static fn(array $row):array=>['fingerprint'=>true]+$row,$listed)]);
expect(!$ports->accepted($account)&&\Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Accounts::holdsRenewalInvoices($binding),'A row with another fingerprint composes nothing and issues no renewal invoice');
$deny(fn()=>$reader->balance($context()));config(['domains.namesilo_live.accounts'=>$listed]);
config(['app.url'=>'https://copied.example.com']);expect(!$ports->accepted($account),'Copied site cannot reuse Live runtime');$deny(fn()=>$reader->balance($context()));config(['app.url'=>'https://billing.example.com']);
// The site's mode is the one gate between Test and Live: on a Test site this listed Live account composes and reads nothing.
config(['domains.namesilo_account.environment'=>'test']);expect(!$ports->accepted($account),'A Live account on a Test site composes nothing');$deny(fn()=>$reader->balance($context()));$deny(fn()=>$accepted->requireCurrent($binding));config(['domains.namesilo_account.environment'=>'live']);
$server->update(['enabled'=>false]);expect(!$ports->accepted($account),'Disabled server cannot compose Live runtime');$deny(fn()=>$reader->balance($context()));$server->update(['enabled'=>true]);
$wrong=new AccountBinding('namesilo',$binding->serverId+1,Environment::Live,LocalAccountEnrollment::PREFIX.'other');
$factory=LiveRuntime::factory($binding);$deny(fn()=>$factory($wrong));
// A cached writer cannot bypass processing Off, even when every feature and receipt is current.
// Call the final credential guard directly so the reservation policy cannot mask this refusal.
$cached=$composition();
$exchange=(new \ReflectionProperty(\Paymenter\Extensions\Servers\Domains\Contracts\ManagementProtocol::class,'exchange'))->getValue($cached['management_protocol'])->getValue();
$transport=(new \ReflectionFunction($exchange))->getClosureThis();
$credentialCheck=(new \ReflectionProperty(AdmittedTransport::class,'credentials'))->getValue($transport)->getValue();
DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>true]);
expect(is_array($credentialCheck(true)),'Current cached credentials allow writes with Orders On');
DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>false]);
expect(is_array($credentialCheck(false)),'Orders Off retains current read credentials');
$processingRefused=false;
try{$credentialCheck(true);}catch(\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeIneligible $e){
    same(\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeReason::ProcessingOff,$e->reason,'Final credential guard refuses Orders Off');
    $processingRefused=true;
}
expect($processingRefused,'Final credential guard requires processing independently of reservation policy');
$exchange=(new \ReflectionProperty(\Paymenter\Extensions\Servers\Domains\Contracts\ManagementProtocol::class,'exchange'))->getValue($cached['management_protocol'])->getValue();
$deny(fn()=>$exchange('https://www.namesilo.com/apibatch','domainLock',['domain'=>'example.com'],1000));
$before=$usage();$GLOBALS['liveExpectedKey']='placeholder-rotated-key';$store(['api_key'=>'placeholder-rotated-key']);
$deny(fn()=>$reader->balance($context()));$deny(fn()=>$accepted->requireCurrent($binding));$deny(fn()=>$factory($binding));
expect($ports->accepted($account),'Newly authenticated revision can compose read-only recovery');
same(['register'=>false,'transfer'=>false],$ports->acquisitionGates($account),'The approval names the old key, so a key saved around the key check reads off');
$fresh=$bindings->reader($server->id);$fresh->balance($context());
same($before['used']+1,$usage()['used'],'Credential rotation preserves daily ledger lineage');
// A lost read is counted and remains unresolved; no retry or write fallback is installed.
$GLOBALS['liveFail']=true;$before=$usage();$calls=count($GLOBALS['liveCalls']);
$denyFailure=false;try{$fresh->balance($context());}catch(\Throwable){$denyFailure=true;}
expect($denyFailure,'Lost reply remains unresolved');same($calls+1,count($GLOBALS['liveCalls']),'Lost reply sends once');same($before['used']+1,$usage()['used'],'Lost reply retains physical call accounting');
$GLOBALS['liveFail']=false;
$everyQueryFails(static fn()=>$bindings->reader($server->id)->balance(new RequestContext($binding,RequestOrigin::Background,$clock->now()->modify('+120 seconds'),new RequestBudget(10),$clock)));
echo "Installed NameSilo Live composition preserves shared engines, receipts, revisions and read accounting.\n";
$nativeSuccessful=true;
