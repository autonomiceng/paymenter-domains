<?php
// Enom 444f31c management-actions/request-gates; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/management.php';
use App\Models\Role;
use Illuminate\Support\Facades\{Cache, DB};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer;
use Paymenter\Extensions\Servers\Domains\Data\{DateEvidence, DomainSnapshot, ExpiryPrecision, NameserverEvidence, RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Management\Changes\{DomainManagement, ManagementEvidence, ManagementRequest};
use Paymenter\Extensions\Servers\Domains\Holding\{Customer\DomainStateInputs, History\DomainHistory, History\RegistrarChanges};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Presentation\Reader;
[$d,$driver,$original]=$holding(placeholderComFixtureName('manage-basic-placeholder.com'));
$history=static fn(Paymenter\Extensions\Servers\Domains\Models\Domain $of,Reader $reader)=>DomainHistory::entries($of->fresh(),DomainStateInputs::one($of->fresh()),$reader);
$registered=$history($d,Reader::Customer)[0];
same(['register','done',$original->invoice_id],[$registered['kind'],$registered['outcome'],$registered['invoice']?->id],'domain.history: See what happened to the domain, with its invoices.');
commerceReject(fn()=>$management->request(commerceUser(),$d->id,'lock',['locked'=>false],$key(),$driver));
commerceReject(fn()=>$submit($d,$driver,'auth_code_display'));same([],$state->calls,'Unsupported/stranger actions do no I/O');
$nonce=$key();$op=$management->request($user,$d->id,'lock',['locked'=>false],$nonce,$driver);
same($op->id,$management->request($user,$d->id,'lock',['locked'=>false],$nonce,$driver)->id,'Idempotent request');
commerceReject(fn()=>$management->request($user,$d->id,'lock',['locked'=>true],$nonce,$driver));
$off=new DomainManagement($bindings,$clock);same('queued',$off->run($op->id,$driver)->state,'Disabled writes leave virgin request queued');same([],$state->calls,'Default gate no provider I/O');
same('succeeded',$management->run($op->id,$driver)->state,'domain.lock: Lock fresh readback confirms');same(['GetDomainInfo','SetRegLock','GetDomainInfo','GetRegLock'],array_column($state->calls,0),'One lock write with owned readback');
$nativeBeforeReplay = nativeFinancialSnapshot($op);
$before=count($state->calls);$management->run($op->id,$driver);same($before,count($state->calls),'Completed write never replayed');same(true,ManagementEvidence::resolved($op->fresh(),$d),'Durable proof resolves management');
same($nativeBeforeReplay, nativeFinancialSnapshot($op), 'Replay preserves native/financial state');
commerceReject(fn()=>operationWrite($op->fresh(),['policy'=>array_diff_key($op->fresh()->policy,['management'=>true])]));
$r=new ManagementRequest($driver->capabilities()->binding,'forged',$d->domain,'lock',['locked'=>true],'456');$ctx=requestContext($r->binding, CallConsumer::Staff, $clock, 100, 10, origin: RequestOrigin::Interactive);
commerceReject(fn()=>$driver->perform($r,$ctx,$management));same($before,count($state->calls),'Forged descriptor no wire authority');
Cache::flush();$ns=$submit($d,$driver,'nameservers',['nameservers'=>['NS3.Example.com.','ns4.example.com']]);same('succeeded',$management->run($ns->id,$driver)->state,'dns.nameservers: Canonical nameservers read back');
Cache::flush();$state->fault='refused';$no=$submit($d,$driver,'nameservers',['nameservers'=>['ns7.example.net','ns8.example.net']]);same('rejected',$management->run($no->id,$driver)->state,'The registrar refuses a nameserver change');$state->fault='';
$told=array_values(array_filter($history($d,Reader::Customer),static fn($e)=>$e['kind']==='nameservers'))[0];
same(['refused',['ns7.example.net','ns8.example.net'],2],[$told['outcome'],$told['facts']['to'],count($told['lines'])],'domain.refused: Learn that the registrar refused a change, and what to do.');
// A new-sales stop must leave the holder's renewal price and transfer-out tools usable.
$stopped=Paymenter\Extensions\Servers\Domains\Models\Tld::where(['server_id'=>$d->server_id,'tld'=>$d->tld])->sole();
$holderPrice=(new \Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\HolderPricing())->renewal($d,'USD',$clock->now())->retail;
$acquisition=$stopped->only(['catalogue_intent']);$stopped->update(tldColumns(['register_enabled'=>false,'transfer_enabled'=>false],$stopped));
activeFixtureRepublish($fixturePorts,$fixtureClock,$stopped->id,$clock->now());
same($holderPrice,(new \Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\HolderPricing())->renewal($d,'USD',$clock->now())->retail,'New-sales stop keeps the holder renewal price');
Cache::flush();
$failed=$submit($d,$driver,'auth_code_email');
$warnings=[];
Illuminate\Support\Facades\Log::listen(static function($entry)use(&$warnings,$failed):void {
    if ($entry->level==='warning' && ($entry->context['record']??null)===$failed->id) { $warnings[]=$entry->context; }
});
$state->during=static fn()=>throw new Paymenter\Extensions\Servers\Domains\Registrars\SendFailure('timeout',1000);
same('auth_email_unread',$management->run($failed->id,$driver)->safe_code,'A failed check closes unsent');
same(['timeout'],array_column($warnings,'kind'),'The failed check logs the transport cause once');
Cache::flush();$email=$submit($d,$driver,'auth_code_email');same('auth_email_accepted',$management->run($email->id,$driver)->safe_code,'domain.auth-code: Email accepted distinct from delivery');commerceReject(fn()=>$submit($d,$driver,'auth_code_email'));
$stopped->update($acquisition);activeFixtureRepublish($fixturePorts,$fixtureClock,$stopped->id,$clock->now());
[$d,$driver]=$holding(placeholderComFixtureName('manage-unknown-placeholder.com'));$state->fault='SetRegLock';$op=$submit($d,$driver,'lock',['locked'=>false]);same('uncertain',$management->run($op->id,$driver)->state,'Malformed write and unmatched readback uncertain');$nativeBeforeReplay=nativeFinancialSnapshot($op);
$calls=count($state->calls);$management->run($op->id,$driver);same($calls,count($state->calls),'Unknown send never replayed');
same($nativeBeforeReplay,nativeFinancialSnapshot($op),'Unknown management replay preserves native/financial state');
$state->fault='';$state->locked=false;same('succeeded',$management->reconcile($op->id,$driver)->state,'Explicit read-only reconciliation confirms');same(true,$op->fresh()->managementAttempt()->reads[1]['confirmed'],'Reconcile appends confirming readback');same(1,count(array_filter($state->calls,fn($v)=>$v[0]==='SetRegLock')),'Reconciliation never repeats write');
$ledger = \Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationAttempts::sealed(
    (int) $op->id, \Paymenter\Extensions\Servers\Domains\Operations\Authority\StepKey::management());
expect($ledger !== null && $ledger->readToken === null, 'Management keeps the original sealed step and releases its read claim');
[$d,$driver]=$holding(placeholderComFixtureName('manage-foreign-placeholder.com'));$state->fault='owner';$op=$submit($d,$driver,'lock',['locked'=>false]);same('held',$management->run($op->id,$driver)->state,'Foreign provider owner refuses send');same(['GetDomainInfo'],array_column($state->calls,0),'Private/write followups blocked');
[$d,$driver]=$holding(placeholderComFixtureName('manage-permission-placeholder.com'));$role=Role::create(['name'=>'Manage staff','permissions'=>['admin.domains.manage']]);$staff=commerceUser();$staff->update(['role_id'=>$role->id]);$op=$management->request($staff,$d->id,'lock',['locked'=>false],$key(),$driver,'staff_correction');$role->update(['permissions'=>[]]);same('queued',$management->run($op->id,$driver)->state,'Fresh permission revocation refuses claim');same([],$state->calls,'Revoked staff no I/O');
// Staff make a change: staff read their name, the customer reads Support.
[$named]=$holding(placeholderComFixtureName('manage-staff-name-placeholder.com'));$role->update(['permissions'=>['admin.domains.manage']]);$staff->update(['first_name'=>'Alex','last_name'=>'Admin']);
same('succeeded',$management->run($management->request($staff->fresh(),$named->id,'lock',['locked'=>false],$key(),$driver,'staff_correction')->id,$driver)->state,'A staff change completes');
$told=static fn(Reader $reader)=>json_encode($history($named,$reader),JSON_THROW_ON_ERROR);
expect(str_contains($told(Reader::Staff),'Alex Admin')&&!str_contains($told(Reader::Customer),'Alex')&&array_filter(array_column($history($named,Reader::Customer),'request'))===[],'domain.history-names: A customer never sees a staff name.');
// Complete reads a day apart. The second can't tell the privacy; our own request changes it before the fourth, which can't tell either.
$binding=$driver->capabilities()->binding;foreach([true,null,false,null,true] as $day=>$privacy){$at=$clock->now()->modify('+'.($day+1).' days');
    $ours=collect($day===3?[(new Operation)->forceFill(['action'=>'privacy_enable','state'=>'succeeded','completed_at'=>$at])]:[]);
    DB::transaction(static fn()=>RegistrarChanges::record($named->fresh(),new DomainSnapshot($binding,$named->domain,true,new DateEvidence('2028-10-18',ExpiryPrecision::Date,'synthetic'),false,$privacy,true,$named->provider_domain_id,true,NameserverEvidence::observed(['ns1.example.net','ns2.example.net'],'enom_getdns',$at)),false,$ours,$at));}
same([['privacy',['on'=>false]]],array_values(array_map(static fn($e)=>[$e['kind'],$e['facts']],array_filter($history($named,Reader::Customer),static fn($e)=>$e['outcome']==='found'))),'domain.history-registrar: A change made at the registrar itself is told once, and our own never as the registrar\'s.');
[$d,$driver]=$holding(placeholderComFixtureName('manage-race-placeholder.com'));$op=$submit($d,$driver,'lock',['locked'=>false]);$state->during=static fn()=> $d->service->update(['status'=>'suspended']);same('held',$management->run($op->id,$driver)->state,'Native drift during preflight refuses seal');same(['GetDomainInfo'],array_column($state->calls,0),'Changed authority no send');
// A refused contact keeps the customer's details out of the error's trace, even where traces keep arguments.
$ignore=ini_set('zend.exception_ignore_args','0');$sensitive=[...$original->payload['contacts']['registrant'],'email_address'=>'CONTACT-TRACE-SENTINEL'];
try{\Paymenter\Extensions\Servers\Domains\Registrars\Enom\ManagementInput::validate('contacts',['contact'=>$sensitive],$d->domain);throw new \RuntimeException('Expected validation refusal.');}
catch(\Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactValidation $e){expect(!str_contains(print_r($e->getTrace(),true),'CONTACT-TRACE-SENTINEL'),'A refused contact is not in its trace');}
finally{ini_set('zend.exception_ignore_args',$ignore);}
$nativeSuccessful=true;echo "Native management scenario passed\n";
