<?php
// Enom 444f31c management-actions/request-gates; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
$fixtureRegistrars=['enom'];
require __DIR__.'/Support/management.php';
use App\Models\Role;
use Illuminate\Support\Facades\Cache;
use Paymenter\Extensions\Servers\Domains\Data\{RequestBudget, RequestContext, RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteFeatures;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{DomainManagement, ManagementEvidence, ManagementRequest};
// Sealed uncertainty is read only; an expired unsealed claim can prepare again within our bounded retry budget.
[$d,$driver]=$holding(placeholderComFixtureName('manage-unsent-restored-placeholder.com'));$op=$submit($d,$driver,'lock',['locked'=>false]);$state->fault='GetDomainInfo';$management->run($op->id,$driver);
$state->fault='';$clock->instant=$clock->now()->modify('+16 minutes');Cache::flush();same('succeeded',$management->run($op->id,$driver)->state,'Unsent preparation recovers automatically when reads return');
same(1,count(array_filter($state->calls,fn($v)=>$v[0]==='SetRegLock')),'Recovered management request sends once');
// A contact change is held the same way and needs nobody: staff have no button for it, and the next pass sends it.
[$d,$driver,$original]=$holding(placeholderComFixtureName('manage-unsent-contacts-placeholder.com'));$contact=$original->payload['contacts']['registrant'];$contact['first_name']='Changed';
$op=$submit($d,$driver,'contacts',['role'=>'all','contact'=>$contact]);$state->fault='GetDomainInfo';$held=$management->run($op->id,$driver);
same(['held','management_unconfirmed',true],[$held->state,$held->safe_code,ManagementEvidence::recoverable($held)],'A contact change that could not be prepared waits for its next try');
$state->fault='';$clock->instant=$clock->now()->modify('+16 minutes');Cache::flush();same('succeeded',$management->run($op->id,$driver)->state,'The held contact change is sent when reads return');
same(1,count(array_filter($state->calls,fn($v)=>$v[0]==='Contacts')),'It is sent once');
$nativeSuccessful=true;echo "Unsent preparation single-send recovery passed.\n";
