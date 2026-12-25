<?php
// Native producer gates and customer order/copy pairs. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/runtime-records-ready.php';
use Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains;
use Illuminate\Support\Facades\{DB,Queue};
use Paymenter\Extensions\Servers\Domains\Models\{Account,Operation};
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementPayload;
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork;
use Paymenter\Extensions\Servers\Domains\Presentation\State;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred;
use Paymenter\Extensions\Servers\Domains\Management\Records\OwnerRecords;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{DomainObservation, ObservationRecords, ObservationWork};
// Current holds suppress automatic retries, and the note states the manual-resume prerequisite.
$state->fault='GetHosts';DB::table('domains_observation_work')->where('id',$job->id)->update(['tries'=>4]);$dueRecords();$runtimePorts->initialManagedRecordObservations();expect(ObservationRecords::held($d->fresh()),'Failed native discovery creates current hold');
$html=$page();same(1,storefrontDom($html)->query('//*[@data-piece="notice"]//a')->length,'One customer recovery action');
$io=count($state->calls);$clock->instant=$clock->now()->modify('+1 day');$runtimePorts->initialManagedRecordObservations();
// A read changes nothing at the registrar, so the stopped family read tries again once a day; the hold stays until a read succeeds.
same(1,count(array_filter(array_slice($state->calls,$io),fn($call)=>$call[0]==='GetHosts')),'A held family read retries a day later on its own');expect(ObservationRecords::held($d->fresh()),'A failed daily retry keeps the hold');
$state->fault='';app(ObservationWork::class)->resume($job->id,'staff_records_resume');$runtimePorts->initialManagedRecordObservations();expect(!ObservationRecords::held($d->fresh())&&!ObservationRecords::stopped($d->fresh()),'Explicit scheduled resume recovers native producer');
$p=$d->fresh()->observation;unset($p['records']);$d->fresh()->update(['observation'=>$p]);$html=$page();$row=domainPage($html)['dns'];same([1,[]],[substr_count($row['text'],State::Checking->label()),$row['counts']],'Records never read say Checking once and give no count');expect(!str_contains($html,'our team resumes'),'Unheld note has no false manual hold');
$neutral=storefrontDom($html);
$registrarLines=$neutral->query('//dialog[@id="edit-nameservers"]/form/p[normalize-space()="Registrar: Enom."]|//dialog[@id="confirm-nameservers"]/p[normalize-space()="Registrar: Enom."]');
same(0,$registrarLines->length,'While the first read is pending the nameserver editor is closed');
$sender=OwnedDomains::authCodeSender($d);$recipient=OwnedDomains::authCodeRecipient($d->fresh());
$confirm=$neutral->evaluate('string(//dialog[@id="confirm-auth_code_email"])');
same([1,1],[substr_count($confirm,$sender),substr_count($confirm,$recipient)],'The auth code confirm names the sender and the recipient');
same($sender,trim($neutral->evaluate('string(//*[@data-domains-key="registrar"]/*[2])')),'The registration row identifies the registrar');
$outside=$neutral->query('//text()[not(ancestor::style or ancestor::script or ancestor::dialog[@id="confirm-auth_code_email"] or ancestor::*[@data-domains-key="registrar"] or ancestor::*[@data-domains-place="registrar"])]');
$visible=implode(' ',array_map(fn($node)=>$node->nodeValue,iterator_to_array($outside)));
foreach(['enom','namesilo']as$name){expect(!str_contains(strtolower($visible),$name),'Only Registration, its place in the DNS list and the auth code confirmation name the registrar');}
// A failed ordinary read while processing is off stops scheduled work without a record hold.
$bindings->setProcessing($d->server_id,false);$observation->fault='info_missing';$dueRecords();$runtimePorts->initialManagedRecordObservations();
same('read_no_evidence',DB::table('domains_observation_work')->where('id',$job->id)->value('safe_code'),'Paused ordinary read failure stops its job');
expect(!ObservationRecords::held($d->fresh()),'Stopped ordinary read has no fabricated record hold');
$bindings->setProcessing($d->server_id,true,static fn()=>null);$html=$page();same(1,storefrontDom($html)->query('//*[@data-piece="notice"]//a')->length,'Stopped scheduled work has one recovery action');
$io=count($observation->calls);$clock->instant=$clock->now()->modify('+1 day');$runtimePorts->initialManagedRecordObservations();same($io,count($observation->calls),'Stopped job never retries automatically after re-enabling');
$observation->fault='';app(ObservationWork::class)->resume($job->id,'staff_scheduled_resume');$runtimePorts->initialManagedRecordObservations();expect(!ObservationRecords::stopped($d->fresh()),'Explicit resume clears stopped scheduled work');
$p=$d->fresh()->observation;unset($p['records']);$d->fresh()->update(['observation'=>$p]);
// Acceptance can disappear without changing locked rows; it is checked again before publication.
$state->during=static function()use(&$compositionReady):void{$compositionReady=false;};$dueRecords();
try{app(DomainObservation::class)->run($d->id);expect(false,'Mid-flight acceptance loss must defer publication');}catch(ReadDeferred){}
same(null,ObservationRecords::current($d->fresh()),'No inventory committed after acceptance loss');$compositionReady=true;
// Pausing mid-flight discards record publication; independent snapshots continue on later paused ticks.
$state->during=fn()=>$bindings->setProcessing($d->server_id,false);$dueRecords();
try{app(DomainObservation::class)->run($d->id);expect(false,'Mid-flight pause must defer publication');}catch(ReadDeferred){}
same(null,ObservationRecords::current($d->fresh()),'No inventory committed after processing pause');$state->calls=[];$observation->years=2;$dueRecords();$runtimePorts->initialManagedRecordObservations();
same([],$state->calls,'Paused refresh never calls record transport');same('2028-10-18',$d->fresh()->observation['facts']['expiry'],'Paused records do not freeze independent expiry observations');
same($finance,[$original->fresh()->getAttributes(),$d->fresh()->provider_expires_at->format(DATE_ATOM),$d->fresh()->confirmed_revision,$d->fresh()->renewal_policy],'Record producer never changes financial authority');
echo "Native record manual recovery, stopped work and competing authority gates passed.\n";$nativeSuccessful=true;
