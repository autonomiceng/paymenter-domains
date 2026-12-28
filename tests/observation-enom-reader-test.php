<?php
// Full native observation matrix; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
$fixtureRegistrars=['enom'];
require __DIR__.'/Support/observation-records.php';
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer;
use Paymenter\Extensions\Servers\Domains\Data\{
    DomainSnapshot, TransferStatus,
};
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementRequest;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred;
use Paymenter\Extensions\Servers\Domains\Management\Records\GlueRecords;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{
    DomainObservation, ObservationProjection, ObservationRecords,
};
// NS15 uses the native encrypted model and existing synthetic provider transport: a plain codec cannot prove owner authority.
[$d,$driver,$original]=$holding(placeholderComFixtureName('ns15-enom-placeholder.com'));
$b=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$d->server_id)->sole());
$ns15=new \Paymenter\Extensions\Servers\Domains\Registrars\Enom\ObservationReader($b,$exchange);
$ctx=fn()=>requestContext($b, CallConsumer::Staff, $clock, stopOnReadFailure:true);
$request=new ManagementRequest($b,'ns15-enom',$d->domain,'discovery',[],$d->provider_domain_id,domainId:$d->id);
$state->contacts=['registrant'=>['FirstName'=>'Synthetic']];
$discovered=$ns15->discover($request,$ctx());
same('partial',$discovered['settings']['contacts']['state'],'Missing Enom contact roles are partial');
ObservationRecords::save($d,$discovered,$clock->now(),$ns15->observationCapabilities());
$r=$d->fresh()->observation['records'];same(1,$r['format'],'Bounded refresh emits versioned records');
same('partial',$r['settings']['contacts']['state'],'Encrypted partial contacts survive');
$view=ObservationProjection::recordStatus($d->fresh(),$clock->now());
same('complete',$view['families']['dns']['state'],'Supported complete empty remains complete');
same('partial',$view['settings']['contacts']['state'],'Staff can identify failed contact family');
$state->contacts=array_fill_keys(['registrant','admin','tech','auxbilling'],['FirstName'=>'Synthetic','LastName'=>'Person','Address1'=>'1 Example Street','City'=>'Portland','StateProvince'=>'OR','PostalCode'=>'97201','Country'=>'US','EmailAddress'=>'synthetic@example.com','Phone'=>'+1.5035550123']);
// A successful reply can include all owner fields with some values explicitly blank.
$normal=$state->contacts;
$state->contacts['registrant']=array_replace($normal['registrant'],['FirstName'=>'','LastName'=>'','EmailAddress'=>'','Phone'=>'','OrganizationName'=>'Synthetic Org']);
$blank=$ns15->discover($request,$ctx());
same('complete',$blank['settings']['contacts']['state'],'A blank owner field is an answer');
same('complete',$blank['settings']['flags']['state'],'Later settings are still read');
ObservationRecords::save($d->fresh(),$blank,$clock->now(),$ns15->observationCapabilities());
same(null,\Paymenter\Extensions\Servers\Domains\Management\Records\RecordInventory::firstIncomplete(ObservationRecords::current($d->fresh())),'Blank owner fields do not put the daily read on hold');
$observed=ObservationProjection::recordStatus($d->fresh(),$clock->now())['settings']['contacts']['facts']['contacts']['registrant'];
same(['Synthetic Org','1 Example Street',''],[$observed['organization_name'],$observed['address1'],$observed['email_address']],'Keep the returned organisation and address without inventing an email');
same(['first_name','last_name','email_address','phone'],\Paymenter\Extensions\Servers\Domains\Management\Contacts\SavedContacts::incompleteContacts($d->fresh())['missing']['registrant']??null,'The staff editor identifies exactly the blank fields');
// A blank state is missing only where a save would ask for it.
foreach (['US'=>['state_province'],'DE'=>null] as $country=>$expected) {
    $state->contacts['registrant']=array_replace($normal['registrant'],['Country'=>$country,'StateProvince'=>'']);
    ObservationRecords::save($d->fresh(),$ns15->discover($request,$ctx()),$clock->now(),$ns15->observationCapabilities());
    same($expected,\Paymenter\Extensions\Servers\Domains\Management\Contacts\SavedContacts::incompleteContacts($d->fresh())['missing']['registrant']??null,'Blank state in '.$country);
}
$state->contacts['registrant']=array_replace($normal['registrant'],['EmailAddress'=>'']);
unset($state->contacts['registrant']['Phone']);
same('partial',$ns15->discover($request,$ctx())['settings']['contacts']['state'],'An absent contact field is not an explicit blank');
foreach (['US'=>'partial','DE'=>'complete'] as $country=>$expected) {
    $state->contacts['registrant']=array_replace($normal['registrant'],['Country'=>$country]);unset($state->contacts['registrant']['StateProvince']);
    same($expected,$ns15->discover($request,$ctx())['settings']['contacts']['state'],'An absent state in '.$country.' leaves the read unfinished only where a save would ask for it');
}
$state->contacts=[];
same('contacts',$ns15->discover($request,$ctx())['failed_family']??null,'An unreadable contacts reply still fails');
$state->contacts=$normal;
$discovered=$ns15->discover($request,$ctx());
ObservationRecords::save($d->fresh(),$discovered,$clock->now(),$ns15->observationCapabilities());
same(null,\Paymenter\Extensions\Servers\Domains\Management\Records\RecordInventory::firstIncomplete(ObservationRecords::current($d->fresh())),'Successful bounded partial Enom glue is sufficient');
$good=$d->fresh()->observation['records'];
$date='1/4/2027 7:35:57 AM';
foreach ([
    ['Unverified','',false,'active'],
    ['Unverified',$date,true,'verify_email'],
    ['Pending Suspension',$date,true,'verify_email'],
    ['Pending Suspension','',true,'verify_email'],
    ['Unverified','2/30/2027',true,'verify_email'],
    ['Suspended','',true,'suspended'],
    ['Verified','',false,'active'],
    ['unread','',null,'active'],
] as [$status,$raw,$required,$expected]) {
    $due=$raw===$date?'2027-01-04':null;
    $reader=new \Paymenter\Extensions\Servers\Domains\Registrars\Enom\ObservationReader($b,static function($origin,$cmd,$p,$timeout)use($exchange,$xml,$status,$d,$raw){
        if ($cmd!=='RAA_GetInfo') { return $exchange($origin,$cmd,$p,$timeout); }
        same(['DomainName'=>$d->domain],$p,'Check the observed domain');
        return $status==='unread'?'invalid':$xml($cmd,'<Domain>'.$d->domain.'</Domain><VerificationStatus>'.$status.'</VerificationStatus>'.($status==='Unverified'?'<EmailAddress>raa@example.com</EmailAddress>':'').'<IsSuspended>'.($status==='Suspended'?'True':'False').'</IsSuspended><ToBeSuspendedDate>'.$raw.'</ToBeSuspendedDate>');
    });
    if ($status==='Pending Suspension' && $due) { $dated=$reader; }
    $state->calls=[];$context=$ctx(); $batch=$reader->discover($request,$context);
    same(count($state->calls)+1,$context->exchanges(),'The verification read consumes a call');
    ObservationRecords::save($d->fresh(),$batch,$clock->now(),$reader->observationCapabilities());
    ObservationProjection::save($d->fresh(),new DomainSnapshot($b,$d->domain,true),TransferStatus::Unknown,$clock->now(),$batch['verification']??null);
    $verification=ObservationRecords::verification($d->fresh());
    same($expected,\Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainStates::managed($d->fresh(),null,30)[0],$status.' '.$raw);
    same($required && !$due && $status!=='Suspended',$verification['deadline_unknown']??false,'Only an unreadable or missing suspension date needs staff');
    // Only the verification reply names where the link went. The registrant address from Contacts is never put in its place.
    same([$required,$required && $status==='Unverified'?'raa@example.com':null,$due,$status==='Suspended'? 'email':null],
        [$verification['required']??null,$verification['email']??null,$verification['due']??null,$verification['suspension']??null],$status);
}
// Enom sends its auto-renew setting twice. When the two disagree neither is believed, on a refresh or on the check after a change.
foreach ([['0','1',null],['1','0',null],['0','0',false],['1','1',true]] as [$flag,$name,$auto]) {
    $renew=static fn($origin,$cmd,$p,$timeout)=>$cmd==='GetRenew'?$xml($cmd,'<auto-renew>'.$flag.'</auto-renew><RenewName>'.$name.'</RenewName>'):$exchange($origin,$cmd,$p,$timeout);
    $flags=(new \Paymenter\Extensions\Servers\Domains\Registrars\Enom\ObservationReader($b,$renew))->discover($request,$ctx())['settings']['flags'];
    $check=(new \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Management($b,$renew))->observe(new ManagementRequest($b,'ns15-auto-renew',$d->domain,'auto_renew_off',[],$d->provider_domain_id,domainId:$d->id),$ctx());
    same([$auto,$auto===null?'partial':'complete',$auto===false,$auto],[$flags['facts']['auto_renew'],$flags['state'],$check->confirmed,$check->facts()['auto_renew']],'Auto-renew flags '.$flag.' and '.$name);
}
$state->fault='GetDomainSRVHosts';$state->calls=[];$clock->instant=$clock->now()->modify('+1 minute');
$partial=$ns15->discover($request,$ctx());
// A malformed SRV reply after DNS succeeds keeps its fixed cause for staff (ReadFailed), never the reply itself.
same(['read_failed','response_unavailable'],[$partial['failure_code']??null,$partial['failure_detail']??null],'A malformed SRV reply keeps its cause');
ObservationRecords::save($d->fresh(),$partial,$clock->now(),$ns15->observationCapabilities());
expect(\Paymenter\Extensions\Servers\Domains\Management\Records\RecordInventory::firstIncomplete(ObservationRecords::current($d->fresh()))!==null,'Failed expected Enom family needs resume');
same('complete',$d->fresh()->observation['records']['families']['dns']['state'],'Independent DNS remains complete');
same($good['at'],ObservationProjection::recordStatus($d->fresh(),$clock->now())['families']['srv']['last_good_at'],'Failed family retains last-good time');
same(['srv','complete','complete'],[$partial['failed_family'],$partial['ds']['state'],$partial['settings']['flags']['state']],'One unusable reply leaves every other family read');
$state->fault='';
// No connection, a refused account and a used up budget would fail every other read the same way.
$ends=static function(\Closure $srv,int $calls=25)use($b,$exchange,$clock,$request):array {
    $asked=[];$reader=new \Paymenter\Extensions\Servers\Domains\Registrars\Enom\ObservationReader($b,static function($origin,$command,$p,$timeout)use($exchange,$srv,&$asked){$asked[]=$command;return $command==='GetDomainSRVHosts'?$srv($origin,$command,$p,$timeout):$exchange($origin,$command,$p,$timeout);});
    $out=$reader->discover($request,requestContext($b, CallConsumer::Staff, $clock, calls: $calls, stopOnReadFailure:true));
    return [end($asked),$out['failed_family'],$out['dns']['state'],$out['ds']['state']];
};
same(['GetDomainSRVHosts','srv','complete','unknown'],$ends(static fn()=>throw new RuntimeException('Synthetic lost connection')),'No connection ends the read');
same(['GetDomainSRVHosts','srv','complete','unknown'],$ends(static fn($origin,$command)=>'<interface-response><Command>'.$command.'</Command><ErrCount>1</ErrCount><errors><Err1>Bad User name or Password</Err1></errors><Done>true</Done></interface-response>'),'A refused account ends the read');
same(['GetDomainSRVHosts','ds','complete','unknown'],$ends($exchange,3),'A used up budget ends the read');
// Only the optional last read is deferred. The new inventory still replaces the prior refresh.
$observation->nameservers=$state->ns;
$deferred=false;
ObservationProjection::save($d->fresh(),new DomainSnapshot($b,$d->domain,true),TransferStatus::Unknown,$clock->now(),
    ['required'=>true,'suspension'=>null,'email'=>'prior@example.com','due'=>'2027-01-04']);
$optional=new \Paymenter\Extensions\Servers\Domains\Registrars\Enom\ObservationReader($b,static function($origin,$cmd,$p,$timeout)use($exchange,&$deferred){
    if ($cmd==='RAA_GetInfo') { $deferred=true; throw new ReadDeferred(); }
    return $exchange($origin,$cmd,$p,$timeout);
});
$clock->instant=$clock->now()->modify('+61 seconds');
$code=(new DomainObservation($readBindings,$clock,$budget,observationReader:fn()=>$optional))->run($d->id);
same([true,'refreshed',$clock->now()->format(DATE_ATOM)],[$deferred,$code,$d->fresh()->observation['records']['last_complete_at']],'Deferring verification preserves the finished refresh');
$stale=ObservationRecords::verification($d->fresh());
same([true,null,null,null],[$stale['required'],$stale['email'],$stale['due'],$stale['checked_at']],'A missed check keeps the warning without sending to an old destination');
$refresh=static function(?array $answer)use($d,$b,$clock):array {
    ObservationProjection::save($d->fresh(),new DomainSnapshot($b,$d->domain,true),TransferStatus::Unknown,$clock->now(),$answer);
    return ObservationRecords::verification($d->fresh());
};
$legacy=$d->fresh()->observation;
$legacy['facts']['verification']=['required'=>true,'suspension'=>null,'due'=>'2027-01-04','email'=>'prior@example.com'];
$d->update(['observation'=>$legacy]);
$aged=$refresh(null);
same(['verify_email',null,null],[\Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainStates::managed($d->fresh(),null,30)[0],
    $aged['email'],$aged['due']],'A missed first refresh after upgrade hides stale details and preserves a dated warning');
$suspended=$refresh(['required'=>true,'suspension'=>'email','email'=>'prior@example.com','due'=>null]);
$missed=$refresh(null);
same(['email',null,null,$suspended['request']],[$missed['suspension'],$missed['email'],$missed['checked_at'],$missed['request']],'A check without an answer lifts no suspension and starts no new request');
$future=$d->fresh()->observation;$future['records']['at']=$clock->now()->modify('+1 hour')->format(DATE_ATOM);$d->update(['observation'=>$future]);
same(null,ObservationRecords::current($d->fresh(),$clock->now()),'Future inventory grants no current authority');

// A preflight IP outside this Sync's host rotation cannot invalidate independent settings evidence.
$discovered['glue']['candidates']=array_map(fn($i)=>'ns'.$i.'.'.$d->domain,range(1,13));
ObservationRecords::save($d->fresh(),$discovered,$clock->now(),$ns15->observationCapabilities());
GlueRecords::prepared($d->fresh(),['glue'=>['host'=>'ns14.'.$d->domain,'ip'=>'10.0.0.1']],$clock->now());
$state->contacts['registrant']['FirstName']='Updated';$state->calls=[];
$observation->nameservers=$state->ns;
$clock->instant=$clock->now()->modify('+61 seconds');
(new DomainObservation($readBindings,$clock,$budget,observationReader:fn()=>$ns15))->run($d->id);
expect(in_array('GetContacts',array_column($state->calls,0),true),'Sync reaches the dedicated contacts read');
$status=ObservationProjection::recordStatus($d->fresh(),$clock->now());
same('Updated',$status['settings']['contacts']['facts']['contacts']['registrant']['first_name']??null,'Sync saves fresh contacts despite rejected glue');
same(['complete','complete','complete'],array_column($status['settings'],'state'),'Independent settings stay complete');
same(['glue','unknown',[]],[$status['failed_family'],$status['families']['glue']['state'],$status['families']['glue']['records']],'Rejected glue stays unknown and requires a fresh read');

// The confirming refresh reaches the native mail queue before the next scheduled sweep.
require __DIR__.'/Support/reminder-mail.php';
$clock->instant=$clock->now()->modify('+61 seconds');
(new DomainObservation($readBindings,$clock,$budget,observationReader:fn()=>$dated))->run($d->id);
$mail=\Illuminate\Support\Facades\Mail::queued(\Paymenter\Extensions\Servers\Domains\Mail\DomainNotice::class)->sole();
same($d->domain,$mail->data['domain'],'The affected domain is named immediately');
expect(!(new \Paymenter\Extensions\Servers\Domains\Renewal\Reminders\Reminders($clock,$readBindings))->remind($d->id,contactOnly:true),'The sweep cannot repeat the immediate notice');

$nativeSuccessful=true;echo "Versioned dedicated Enom records, partial contacts, last-good evidence and future refusal passed.\n";
