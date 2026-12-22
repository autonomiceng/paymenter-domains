<?php
// Local read limits at the contact step stay on the three spaced automatic tries, never a balance retry, and then end
// on the staff hold with Release hold and Cancel and refund.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use Paymenter\Extensions\Servers\Domains\Staff\Release\HeldRelease;
require __DIR__.'/Support/namesilo-registration-fixture.php';
require_once __DIR__.'/Support/staff-panel.php';
use Illuminate\Support\Facades\{Auth,Cache};
use Paymenter\Extensions\Servers\Domains\Admin\Actions\OperationActions;
use Paymenter\Extensions\Servers\Domains\Operations\Work\BalanceRetries;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{WriteAcceptance, WriteFeatures};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\{
    ContactStepRetries, DomainOperations, ProfileContactOperations, RegistrationProfiles,
};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionResult, OperationClaims};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,Money};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{RequestFacts, StaffOperationReview};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationWrites;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\RegistrationPreflight;
staffPanel();
app()->instance(Clock::class,$clock);
$all=[Staff::VIEW,'admin.domains.manage','admin.domains.fund','admin.invoices.update'];
foreach(array_keys(StaffOperationReview::ACTIONS) as $action){$all[]=StaffOperationReview::permission($action);}
$staff=staffUser($all);Auth::login($staff);

// The order's own contact grant, as the installed runtime gives it: a local cap refusal stops before any send.
$grants=new OfflineProfileReservation($binding);
$sent=(object)['contactAdd'=>0,'registerDomain'=>0,'readFails'=>false];
$wire=static function($origin,$command,$parameters,$timeout)use($exchange,$sent,$grants):string {
    if($command==='contactAdd'){$grants->consumed=true;$sent->contactAdd++;}
    if($command==='registerDomain'){$sent->registerDomain++;}
    if($command==='contactList'&&$parameters!==[]&&$sent->readFails){throw new RuntimeException('Synthetic readback loss');}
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
// A new paid order with saved nameservers, ready for its contact step.
$order=static function(string $name)use($nsNew):Operation {
    $op=$nsNew(placeholderComFixtureName($name));
    $op->update(['payload'=>$op->payload+['nameservers'=>['ns1.provider.example','ns2.provider.example'],'privacy'=>false]]);return $op;
};
$op=$order('held-contact-deferred-placeholder.com');$before=[$sent->contactAdd,$sent->registerDomain];
// Every try refuses on a local read limit: each holds on the bounded contact retries, never a balance retry, then staff decide.
$grants->fail=static fn()=>throw new ReadDeferred('Synthetic read limit');$held=$execute($op);
same(['held','write_rate_limited'],[$held->state,$held->safe_code],'A read limit at the contact step holds for the bounded contact retries');
same(false,array_key_exists('balance_retry',$held->fresh()->policy??[]),'A contact read limit starts no balance retry');
$clock->instant=$clock->now()->modify('+60 seconds');Auth::login($staff);
foreach(ContactStepRetries::WAITS as $i=>$wait){
    $clock->instant=$clock->now()->modify('+'.$wait.' seconds');
    expect(ContactStepRetries::readmit($op->id,$clock),'Read limit try '.($i+1).' starts');
    $held=$execute($op->fresh());Auth::login($staff);
    same(['held','write_rate_limited'],[$held->state,$held->safe_code],'Read limit try '.($i+1).' holds again');
    same(false,array_key_exists('balance_retry',$held->fresh()->policy??[]),'Read limit try '.($i+1).' starts no balance retry');
}
$grants->fail=null;$clock->instant=$clock->now()->modify('+1 hour');
expect(!ContactStepRetries::readmit($op->id,$clock),'Read limit retries stop after the last try');
expect(HeldRelease::offered($op->fresh(),$clock->now())&&OperationActions::relevant('refund',$op->fresh()),'Staff get Release hold and Cancel and refund');
same($before,[$sent->contactAdd,$sent->registerDomain],'Read limit tries sent nothing');
// A contact read that keeps failing retries on the read schedule, then daily, and sends once a read succeeds, with no staff action.
activeCommerceFacts($clock->now(),$clock->now()->modify('+30 days'),$fixturePorts);activeCommerceCostObservations($clock->now(),$clock->now()->modify('+30 days'),$fixturePorts);
$op=$order('contact-read-daily-placeholder.com');$before=$sent->registerDomain;$sent->readFails=true;
$held=$execute($op);$first=$clock->now()->getTimestamp();
same(['held','registrar_read_failed','contact'],[$held->state,$held->safe_code,$held->policy['read_failure']['step']??null],'A contact read with no reply holds as a failed check');
$due=static fn()=>AcquisitionResult::continuation($op->fresh())?->dueAt;$daily=false;
for($i=1;$i<=BalanceRetries::READ_RECOVERY_LIMIT&&!$daily;$i++){
    $clock->instant=$clock->now()->setTimestamp($due());
    expect($claims->readmitBalance($op->id),'Contact read retry '.$i.' goes back by itself');
    $held=$execute($op->fresh());
    same(['held','registrar_read_failed'],[$held->state,$held->safe_code],'Contact read retry '.$i.' still fails');
    expect(BalanceRetries::pending($held),'Contact read retry '.$i.' keeps an automatic retry');
    $daily=$due()-$clock->now()->getTimestamp()===86400;
}
expect($daily,'Past the quick retries the contact read retries daily');
// Staff see the failed step, the tries, when it first failed and the next try.
Auth::login($staff);$held=$op->fresh();$notice=RequestFacts::notice($held);
same([$due(),(int)$held->policy['read_retries'],$first],[$notice['next_try']??null,$notice['read_tries']??null,$notice['failing_since']??null],
    'The request shows the next try, the tries and when the contact read first failed');
same('contact',RequestFacts::for($held)['read_failure']['step']??null,'The request names the failed contact read');
// The list says the same next try, and the page renders the tries and their start as data.
$next=Paymenter\Extensions\Servers\Domains\Presentation\StaffTime::at($due());$list=new DOMDocument;
@$list->loadHTML('<?xml encoding="utf-8"?>'.Livewire\Livewire::actingAs($staff)->test(Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ListOperations::class)->html());
$cells=array_filter(iterator_to_array((new DOMXPath($list))->query('//*[@title]')),static fn($cell)=>str_contains($cell->getAttribute('title'),$next));
expect($cells!==[]&&array_filter($cells,static fn($cell)=>str_contains($cell->textContent,$next))!==[],'The request list cell shows the next try, not only its tooltip');
$page=Livewire\Livewire::actingAs($staff)->test(Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ViewOperation::class,['record'=>$held->id])->assertSuccessful()->html();
$dom=new DOMDocument;@$dom->loadHTML('<?xml encoding="utf-8"?>'.$page);$rows=[];
foreach((new DOMXPath($dom))->query('//*[@data-piece="row"][.//*[@data-domains-fact="count"]]') as $row){
    $count=(new DOMXPath($dom))->query('.//*[@data-domains-fact="count"]',$row)->item(0)->textContent;$time=(new DOMXPath($dom))->query('.//time[@datetime]',$row)->item(0);
    $rows[]=[(int)str_replace(',','',$count),$time?(new DateTimeImmutable($time->getAttribute('datetime')))->getTimestamp():null];
}
expect(in_array([(int)$held->policy['read_retries'],$first],$rows,true),'The page renders the tries and when the reads started failing');
$sent->readFails=false;$clock->instant=$clock->now()->setTimestamp($due());
expect($claims->readmitBalance($op->id),'The daily retry goes back by itself');
$done=$execute($op->fresh());
same($before+1,$sent->registerDomain,'A healed contact read sends the registration once');
expect(!isset($done->policy['staff_actions']),'No staff action was needed');
echo "Contact read limits stay on the bounded retries and end with staff.\n";
$nativeSuccessful=true;
