<?php
// Enom 444f31c management-actions/request-gates; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/management.php';
use App\Models\Role;
use Illuminate\Support\Facades\Cache;
use Paymenter\Extensions\Servers\Domains\Data\{RequestBudget, RequestContext, RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteFeatures;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{DomainManagement, ManagementEvidence, ManagementRequest, OwnerPorts};
$off=new DomainManagement($bindings,$clock);
[$d,$driver]=$holding(placeholderComFixtureName('manage-default-dns-placeholder.com'));$state->ns=['dns1.name-services.com','dns2.name-services.com'];
// Only a domain whose DS records were read, and are none, goes to the registrar's own nameservers.
\Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationSchema::install();
same('refreshed',(new \Paymenter\Extensions\Servers\Domains\Holding\Observation\DomainObservation($readBindings,$clock,new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget($clock),new OwnerPorts(static fn()=>$driver)))->run($d->id),'The DS list is read');Cache::flush();
$state->apply=false;$op=$submit($d,$driver,'nameservers',['nameservers'=>['dns3.name-services.com','dns4.name-services.com']]);same('succeeded',$management->run($op->id,$driver)->state,'Equivalent Enom default DNS sets');
Cache::flush();$state->apply=true;$state->renew=true;$op=$submit($d,$driver,'auto_renew_off');same('succeeded',$management->run($op->id,$driver)->state,'Provider renewal disabled with fresh readback');
[$d,$driver]=$holding(placeholderComFixtureName('manage-email-recovery-placeholder.com'));$state->afterWrite=static function()use($state){$state->fault='GetDomainInfo';};$op=$submit($d,$driver,'auth_code_email');same('uncertain',$management->run($op->id,$driver)->state,'Accepted email awaiting owned readback');same(true,$op->fresh()->managementAttempt()?->ack['email_accepted'],'Original accepted email retained before failed read');$state->fault='';$d->service->update(['status'=>'suspended']);same('succeeded',$off->reconcile($op->id,$driver)->state,'Read-only reconciliation survives lifecycle pause and gates off');same(1,count(array_filter($state->calls,fn($v)=>$v[0]==='SynchAuthInfo')),'Email never resent during recovery');
[$d,$driver]=$holding(placeholderComFixtureName('manage-expired-claim-placeholder.com'));$op=$submit($d,$driver,'lock',['locked'=>false]);$crash=null;
// The worker stops after its own claim, before any seal; a later delivery past the claim's deadline quarantines it without the network.
$state->during=static function()use($off,$op,$driver,$clock,$state,&$crash):void{$claim=$op->fresh()->managementAttempt()?->facts;$live=$claim?->claiming($clock->now());
    $clock->instant=$clock->now()->modify('+400 seconds');$calls=count($state->calls);$after=$off->run($op->id,$driver);
    $crash=[$live,$claim?->sealed(),$after->state,count($state->calls)-$calls,$after->managementAttempt()?->facts?->token->attemptId===$claim?->token->attemptId];
    throw new RuntimeException('Synthetic worker stop');};
$management->run($op->id,$driver);same([true,false,'held',0,true],$crash,'Expired unsealed claims quarantine with writes off and no network');same($op->fresh()->getAttributes(),$management->reconcile($op->id,$driver)->getAttributes(),'Unsealed held operation remains unchanged');
[$d,$driver]=$holding(placeholderComFixtureName('manage-duplicate-delivery-placeholder.com'));$op=$submit($d,$driver,'lock',['locked'=>false]);$duplicate=new DomainManagement($bindings,$clock,new WriteFeatures(management:true),true);$seen=[];
// Anything thrown inside the exchange hook becomes a failed exchange, so the hook records and the checks run afterwards.
$state->during=static function()use($duplicate,$op,$driver,$clock,$state,&$seen){
    $nativeBeforeDuplicate=nativeFinancialSnapshot($op);$seen[]=null;
    $held=$op->fresh();$claim=$held->managementAttempt()?->facts;$calls=count($state->calls);$after=$duplicate->run($op->id,$driver);$kept=$after->managementAttempt()?->facts;
    $seen=[[[$claim?->token->attemptId,true,$held->transition_revision,$calls,$nativeBeforeDuplicate],
        [$kept?->token->attemptId,$kept?->claiming($clock->now()),$after->transition_revision,count($state->calls),nativeFinancialSnapshot($op)]]];
};same('succeeded',$management->run($op->id,$driver)->state,'Winning worker completes one write');
same(1,count($seen),'The duplicate delivery runs once, while the winning claim is live');
same($seen[0][0]??'expected values',$seen[0][1]??'hook did not finish','Duplicate delivery preserves the winning claim, sends nothing and leaves native/financial state unchanged');
[$d,$driver]=$holding(placeholderComFixtureName('manage-free-privacy-placeholder.com'));$freeEnabled=true;$freeCalls=[];
$free=new class($driver->capabilities()->binding,static function($origin,$command,$parameters,$timeout)use(&$freeEnabled,&$freeCalls){$freeCalls[]=$command;if($command==='toggle'){$freeEnabled=$parameters['enabled'];}return $freeEnabled?'1':'0';}) extends \Paymenter\Extensions\Servers\Domains\Contracts\ManagementProtocol {
    public function capabilities(): \Paymenter\Extensions\Servers\Domains\Data\Capabilities { return new \Paymenter\Extensions\Servers\Domains\Data\Capabilities($this->binding,['privacy'=>new \Paymenter\Extensions\Servers\Domains\Data\Capability(\Paymenter\Extensions\Servers\Domains\Data\Support::Supported)],\Paymenter\Extensions\Servers\Domains\Data\PrivacyMode::Free); }
    public function validate(string $a,#[\SensitiveParameter] array $p,string $name):array{return ['enabled'=>$a==='privacy_enable'];}
    public function prepare(ManagementRequest $r,RequestContext $c):array{return $r->payload();}
    protected function readCommands():array{return ['read'];}
    protected function validateRead(string $command,#[\SensitiveParameter] array $parameters):void{if($parameters!==[]){throw new \DomainException('Invalid synthetic read.');}}
    protected function writeCommand(string $action):string{return 'toggle';}
    protected function origin(RequestContext $c, string $command):string{return 'https://synthetic.invalid/'.$c->origin->value;}
    protected function apply(ManagementRequest $r,RequestContext $c):\Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementResult{$this->write($r,$c,'toggle',$r->payload());return $this->observe($r,$c);}
    public function observe(ManagementRequest $r,RequestContext $c):\Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementResult{return new \Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementResult($this->read($r,$c,'read',[])===($r->payload()['enabled']?'1':'0'));}
};
commerceReject(fn()=>$submit($d,$free,'privacy_purchase'));same([],$freeCalls,'Free capability refuses paid purchase before billing reads');$op=$submit($d,$free,'privacy_disable');same(null,$op->invoice_id,'Free privacy toggle has no invoice');same('succeeded',$management->run($op->id,$free)->state,'Neutral free privacy one write and fresh readback');same(['toggle','read'],$freeCalls,'Free driver contract enforced');
$nativeSuccessful=true;echo "Native management scenario passed\n";
