<?php
// A paid NameSilo order held at its contact step: the shared staff, wire and worker setup.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use Paymenter\Extensions\Servers\Domains\Staff\Release\HeldRelease;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{
    AcquisitionLane, AcquisitionResult, OperationClaims, OperationWriter, ProfileAttempt, SealTerms, StepKey,
    Transition, WireOutcome,
};
use Paymenter\Extensions\Servers\Domains\Admin\Actions\OperationActions;
use Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds;
use Paymenter\Extensions\Servers\Domains\Operations\Work\BalanceRetries;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{WriteAcceptance, WriteFeatures};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\{
    ContactProfileHold, ContactStepRetries, DomainOperations, ProfileContactOperations, RegistrationProfiles,
};
require __DIR__.'/namesilo-registration-fixture.php';
require_once __DIR__.'/staff-panel.php';
require __DIR__.'/money-receipt.php'; class_alias(MoneyReceiptGateway::class,'Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe');
require_once __DIR__.'/fixture-checkpoint.php';
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\{Auth,Cache,DB};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\{ListOperations,ViewOperation};
use Paymenter\Extensions\Servers\Domains\Admin\Support\{NavigationCount, RequestRows};
use Paymenter\Extensions\Servers\Domains\Presentation\State;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,Money,SendState};
use Paymenter\Extensions\Servers\Domains\Models\{Account,Operation};
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{RequestFacts, StaffOperationReview, StaffReviewHistory};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{StaffOperations,StaffOperationWrites};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\RegistrationPreflight;
staffPanel();
app()->instance(Clock::class,$clock);app()->instance(Refunds::class,new Refunds($clock));
$all=[Staff::VIEW,'admin.domains.manage','admin.domains.fund','admin.invoices.update'];
foreach(array_keys(StaffOperationReview::ACTIONS) as $action){$all[]=StaffOperationReview::permission($action);}
$staff=staffUser($all);Auth::login($staff);$service=new StaffOperations($clock);
$ticket=fn(Operation $op,string $action)=>StaffOperationReview::ticket($staff->id,$op->domain_id,$op->id,$action,StaffOperationReview::stamp($op->fresh(),$op->domain->fresh()),$clock);
$run=fn(Operation $op,string $action,?string $key=null)=>$service->run($staff,$op->domain_id,$op->id,$action,$key??$ticket($op,$action),'Customer order reviewed by staff');
// Each refusal must be the expected one, so a type error or an unrelated failure cannot pass for it.
$refused=static function(callable $work,string $label,string $message,bool $prefix=false):void {
    try{$work();}catch(DomainException $e){if($prefix?str_starts_with($e->getMessage(),$message):$e->getMessage()===$message){return;}throw new LogicException($label.' (unexpected refusal: '.$e->getMessage().')',0,$e);}
    throw new LogicException($label);
};
$changed='This request changed. Reload the page and try again.';$original='This hold requires its original recovery or evidence path.';

// The order's own contact grant, as the installed runtime gives it: a local cap refusal stops before any send.
$grants=new OfflineProfileReservation($binding);
$sent=(object)['contactAdd'=>0,'registerDomain'=>0,'unlisted'=>false,'lost'=>false,'kill'=>false,'reads'=>[],'made'=>false,'lists'=>0,'malformed'=>false,'partial'=>false];
$wire=static function($origin,$command,$parameters,$timeout)use($exchange,$sent,$grants):string {
    if($command==='contactAdd'){$grants->consumed=true;$sent->contactAdd++;if($sent->kill){Fiber::suspend();}
        // made: NameSilo created the contact and only its reply was lost.
        if($sent->lost){if($sent->made){$exchange($origin,$command,$parameters,$timeout);}throw new RuntimeException('Synthetic lost contact response');}}
    if($command==='registerDomain'){$sent->registerDomain++;}
    if($command==='contactList'&&$parameters===[]){$sent->lists++;
        if($sent->malformed==='missing'){return '{"request":{"operation":"contactList"},"reply":{"code":300,"detail":"success"}}';}
        if($sent->malformed!==false){return '{"request":{"operation":"contactList"},"reply":{"code":300,"contact":'.$sent->malformed.'}}';}
        $list=json_decode($exchange($origin,$command,$parameters,$timeout),true);
        if($sent->made){$list['reply']['contact'][]=json_decode($exchange($origin,$command,['contact_id'=>'made'],$timeout),true)['reply']['contact'];}
        if($sent->partial){$list['reply']['note']='success : showing 1-'.count($list['reply']['contact']).' of 5000 contacts';}
        return json_encode($list);
    }
    if($command==='contactList'&&$parameters!==[]&&$sent->unlisted){
        $sent->reads[]=$parameters;
        return '{"request":{"operation":"contactList"},"reply":{"code":300,"contact":[]}}';
    }
    return $exchange($origin,$command,$parameters,$timeout);
};
$compose=static function()use($binding,$claims,$clock,$grants,$wire,$freshBindings,&$engine):DomainOperations {
    $features=new WriteFeatures(registration:true);
    $profiles=new RegistrationProfiles($binding,new ProfileContactOperations($binding,$claims,$clock,$grants,$wire));
    $acceptance=new WriteAcceptance($binding,true,true,25,$profiles,catalogue:$GLOBALS['caps']??null);
    $protocol=new NameSilo\Registration($binding,$profiles,$wire);
    $bridge=new \Paymenter\Extensions\Servers\Domains\Registration\Execution\RegistrationBridge($binding,$features,$acceptance,static function()use(&$engine){return $engine;},$protocol);
    $engine=new DomainOperations($claims,new RegistrationPreflight($freshBindings,$features,$acceptance,$profiles),$bridge,$clock);
    Cache::forget('domains-write-slot:'.$binding->fingerprint);return $engine;
};
$execute=static function(Operation $op)use($compose,$registration):Operation {
    $registration->query=OperationClaims::query($op,$op->domain);return $compose()->execute($op->id);
};
// One paid order held at its contact step, like request #290: purchase never sealed, contact row still waiting.
$heldOrder=static function(string $name)use($nsNew,$grants,$execute,$sent,$clock,$staff):Operation {
    $op=$nsNew(placeholderComFixtureName($name));
    $op->update(['payload'=>['nameservers'=>['ns1.provider.example','ns2.provider.example']]+$op->payload+['privacy'=>false]]);
    $grants->cap=true;$before=[$sent->contactAdd,$sent->registerDomain];
    $held=$execute($op);$grants->cap=false;
    same(['held','contact_profile_proof_required'],[$held->state,$held->safe_code],'The order holds at its contact step');
    same(['absent','definitely_unsent'],[($held->acquisitionAttempt()?->attempt() ?? [])['seal'],($held->acquisitionAttempt()?->attempt() ?? [])['send_state']],'The purchase was never sealed');
    same('ready',ProfileAttempt::load($op->id)->state(),'The contact step never sent');
    same($before,[$sent->contactAdd,$sent->registerDomain],'Nothing went to NameSilo');
    $clock->instant=$clock->now()->modify('+60 seconds');
    Auth::login($staff); // Checkout signs the customer in.
    return $held->fresh();
};
// Rows that differ only in a decision input read the request's own action objects; one page case keeps each effect.
// Like a page test, the reader acts as the named staff member: checkout fixtures sign the customer in.
$actions=static function(Operation $op,App\Models\User $as):array{Auth::setUser($as);$op=$op->fresh();return collect(OperationActions::make($op,StaffOperationReview::stamp($op,$op->domain)))->keyBy(fn($a)=>$a->getName())->all();};
$serviceStatus=fn(Operation $op)=>App\Models\Service::findOrFail($op->service_id)->status;
$gateway=App\Models\Gateway::create(['extension'=>'AeStripe','name'=>'Synthetic receipt','type'=>'gateway','enabled'=>true]);
$viaGateway=static function(Operation $op,string $receipt)use($gateway):void {
    DB::table('invoice_transactions')->where('invoice_id',$op->invoice_id)->update(['gateway_id'=>$gateway->id,'transaction_id'=>$receipt]);
};

$account=Account::where('server_id',$tlds[1]->server_id)->sole();
$costStaff=staffUser([...$all,Staff::COSTS]);
$heldRow=new ReflectionMethod(Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain::class,'heldOrderRow');
// The controls the domain page's held order row shows: name and whether staff can press it.
$heldControls=fn($d):?array=>($row=$heldRow->invoke(null,$d))===null?null:array_map(fn($x)=>[$x->getName(),$x->isDisabled()],(fn()=>$this->shownControls())->call($row));
