<?php
// Frozen .us choices and recovery; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Data\{RequestBudget, RequestContext, RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Operations\WriteHeld;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{ContactSetup, RegistryInputs};
use Paymenter\Extensions\Servers\Domains\Registration\Execution\{AcquisitionSetup, ContactRecovery, SetupValidation};
$domain=$nexusOp->domain;
$payload=$nexusOp->payload+['nameservers'=>['ns1.provider.example','ns2.provider.example'],'privacy'=>false];
$nexusOp->update(['payload'=>$payload]);
$nexusOp->refresh()->setRelation('domain',$domain);
ContactSetup::requireReady($nexusOp);
expect(AcquisitionSetup::ready($nexusOp),'Frozen explicit nexus passes the pre-claim grammar');
$before=$nexusOp->getRawOriginal();
commerceReject(fn()=>operationWrite($nexusOp->fresh(),['payload'=>array_replace($payload,['registry'=>['usnc'=>'C11','usap'=>'P1']])]));
$nexusOp->refresh();same($before,$nexusOp->getRawOriginal(),'Ordinary saves cannot replace frozen nexus');
foreach([[],['usnc'=>'C11'],['usnc'=>'C11','usap'=>'bad'],['usnc'=>'bad','usap'=>'P1'],
    ['usnc'=>11,'usap'=>'P1'],['usnc'=>'C11','usap'=>'P1','extra'=>'value'],null] as $values){
    commerceReject(fn()=>RegistryInputs::validate('namesilo','us',$schema,$values));
    $invalid=clone $nexusOp;$invalid->payload=array_replace($payload,['registry'=>$values]);$invalid->setRelation('domain',$domain);
    expect(!AcquisitionSetup::ready($invalid),'Missing or invalid frozen nexus refuses before any profile or purchase');
    ContactSetup::recoveryWrite(fn()=>$nexusOp->fresh()->update(['payload'=>$invalid->payload]));
    ContactRecovery::hold($nexusOp->id);
    same('registry_details_unsupported',$nexusOp->fresh()->safe_code,'Invalid nexus uses the existing registry hold');
    same(null,$nexusOp->fresh()->acquisitionAttempt()?->attempt(),'Nexus refusal creates no dispatch attempt');
    DB::table('domains_operations')->where('id',$nexusOp->id)->update($before);
}
commerceReject(fn()=>\Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\PurchaseMapping::register($name,1,true,'1',$payload['nameservers'],RegistryInputs::nameSiloNexus('us',$payload['registry'])));
$private=clone $nexusOp;$private->payload=array_replace($payload,['privacy'=>true]);$private->setRelation('domain',$domain);
expect(!AcquisitionSetup::ready($private),'Privacy remains forbidden for .us');
try { AcquisitionSetup::validate($domain,$private,$payload['nameservers'],true); expect(false,'Private nexus must fail owner setup'); }
catch (SetupValidation $error) { same(['privacy'],$error->fields,'Privacy refusal identifies the owner setting'); }
$nexusContext=new RequestContext($binding,RequestOrigin::Background,$clock->now()->modify('+120 seconds'),new RequestBudget(10),$clock);
$beforeCalls=$registration->calls;
try { $fresh->inspect($private,$domain,$nexusContext); expect(false,'Private nexus must fail preflight'); }
catch (WriteHeld $error) { same('registry_details_unsupported',$error->reason,'Preflight privacy refusal keeps existing registry vocabulary'); }
same($beforeCalls,$registration->calls,'Invalid nexus/privacy makes no profile or purchase call');
commerceReject(fn()=>RegistryInputs::validate('namesilo','us',[['name'=>'unaccepted']],$payload['registry']));
commerceReject(fn()=>RegistryInputs::validate('namesilo','com',[],$payload['registry']));
