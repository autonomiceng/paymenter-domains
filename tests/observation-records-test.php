<?php
// Full native observation matrix; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
$fixtureRegistrars=['enom'];
require __DIR__.'/Support/observation-records-ready.php';
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Management\Records\OwnerRecords;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;
// Run the queued worker through the real observer and fake wire, then revoke its staff permission.
require_once __DIR__.'/Support/staff-panel.php';
$syncActor=staffUser([\Paymenter\Extensions\Servers\Domains\Staff\Access\Staff::VIEW,'admin.domains.manage']);
$syncJob=new \Paymenter\Extensions\Servers\Domains\Jobs\SyncDomainRecords($syncActor->id,$d->id,$d->authority_generation,$d->account_fingerprint);
$clock->instant=$clock->now()->modify('+61 seconds');$syncJob->handle($observer);
same($clock->now()->format(DATE_ATOM),$d->fresh()->observation['records']['at'],'Queued worker saves record inventory through the observer');
same('Domain synced',\Paymenter\Extensions\Servers\Domains\Jobs\SyncDomainRecords::result($d->fresh())['title'],'Queued worker reports completion on the domain page');
same(0,App\Models\Notification::where('user_id',$syncActor->id)->count(),'Queued worker keeps unchanged records out of the staff inbox');
staffPanel();
$syncActor->update(['role_id'=>null]);$syncIo=[count($state->calls),count($observation->calls)];$syncJob->handle($observer);
same($syncIo,[count($state->calls),count($observation->calls)],'Revoked staff job sends no registrar reads');
// Refresh replaces stale records, keeps complete empty apart from unknown, and one unread family leaves the others.
$state->dns=[];$state->srv=[];$state->ds=[];$clock->instant=$clock->now()->modify('+61 seconds');
same('refreshed',$observer->run($d->id,readRecords:true),'Positive empty record containers are complete');
foreach(['dns','srv','ds']as$k){same([],OwnerRecords::forDomain($d->fresh())[$k],'Proven empty '.$k);}
$state->fault='GetDomainSRVHosts';$state->calls=[];
same('refreshed',$observer->run($d->id,readRecords:true),'Record failure preserves successful domain refresh');expect(ObservationRecords::held($d->fresh()),'Record stage is durably held');
same('read_failed',$d->fresh()->observation['record_hold']['code']??null,'Partial Enom discovery retains its safe failure cause');
$r=$d->fresh()->observation['records'];same('complete',$r['families']['dns']['state'],'Independent completed family remains proven');
same('unknown',$r['families']['srv']['state'],'Failed family unknown');same('complete',$r['families']['ds']['state'],'Another family is still read');
$html=$page();
same(0,storefrontDom($html)->query('//form[contains(@action,"/manage/srv")]')->length,'Failed refresh cannot retain old edit form');
expect(isset(OwnerRecords::forDomain($d->fresh())['dns']),'Healthy primary retains independently complete DNS under partial-record hold');
$state->fault='';$clearRecords();$clock->instant=$clock->now()->modify('+61 seconds');$observer->run($d->id,readRecords:true);
// A changed provider ID/account/generation cannot reuse the saved inventory, even offline.
foreach(['provider_domain_id'=>'999','account_fingerprint'=>str_repeat('f',64)]as$field=>$value){
 $copy=clone $d->fresh();$copy->$field=$value;same(null,ObservationRecords::current($copy),'Reject saved stale '.$field);expect(!isset(OwnerRecords::forDomain($copy)['dns']),'Stale identity never unlocks DNS');
}
// Fresh owned discovery requires the exact provider domain ID, never only a domain name.
DB::table('domains_domains')->where('id',$d->id)->update(['provider_domain_id'=>'999']);
same('refreshed',$observer->run($d->id,readRecords:true),'Foreign record provider ID preserves independent domain read');same('unknown',$d->fresh()->observation['records']['families']['dns']['state'],'Identity failure is unknown');
DB::table('domains_domains')->where('id',$d->id)->update(['provider_domain_id'=>'456']);$clock->instant=$clock->now()->modify('+61 seconds');$observer->run($d->id,readRecords:true);
// A successful ownership/drift read survives record rejection and quota deferral.
$observation->fault='owner';$state->calls=[];$clock->instant=$clock->now()->modify('+61 seconds');
same('domain_not_in_account',$observer->run($d->id,readRecords:true),'Proven ownership loss has a distinct stopped-read result');
same(false,$d->fresh()->observation['facts']['owned'],'Ownership loss persists despite unavailable records');expect($d->fresh()->observation['drift'],'Ownership drift retained');same([],$state->calls,'No private record discovery after ownership loss');
$observation->fault='';$clearRecords();$clock->instant=$clock->now()->modify('+61 seconds');$observer->run($d->id,readRecords:true);
// An exact not-found read outranks older ownership facts until a strictly newer read of the same identity proves ownership.
$readJob=\Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingObservationWork::current($d)->sole();
$staffViewer=staffUser([\Paymenter\Extensions\Servers\Domains\Staff\Access\Staff::VIEW]);\Illuminate\Support\Facades\Auth::login($staffViewer);
$membership=static fn()=>\Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions::for($d->fresh())['In registrar account']['value'];
same(true,$d->fresh()->observation['facts']['owned'],'Absence premise: saved facts prove ownership');same('Yes',$membership(),'Owned holding shows membership');
$observation->fault='absent';$clock->instant=$clock->now()->modify('+61 seconds');
same('domain_not_in_account',$observer->run($d->id,readRecords:true),'Exact Enom not-found read stops as absence');
DB::table('domains_observation_work')->where('id',$readJob->id)->update(['safe_code'=>'domain_not_in_account','tries'=>1,'claim'=>null,'lease_until'=>0]);
same(true,$d->fresh()->observation['facts']['owned'],'The failed read keeps the older ownership facts');
same('No',$membership(),'Membership follows the current not-found read, not older facts');
same('Domain is not in the registrar account.',\Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainNotices::notice($d->fresh())['title'],'Staff see the absence notice');
expect(\Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingReadRetry::absent($d->fresh()),'The not-found read is current absence');
// A generic failure cannot erase the preceding definite absence.
$observation->fault='transport';$clock->instant=$clock->now()->modify('+61 seconds');
same('read_failed',$observer->run($d->id,readRecords:true),'Transport failure stays a read failure');
expect(\Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingReadRetry::absent($d->fresh()),'A read failure retains the earlier definite absence');same('No',$membership(),'A read failure keeps the retained absence, matching the renewal fence');
$observation->fault='absent';$clock->instant=$clock->now()->modify('+61 seconds');$observer->run($d->id,readRecords:true);same('No',$membership(),'Absence is current again');
// A newer owned read with an incomplete record family clears absence and keeps the family diagnostic.
$observation->fault='';$state->fault='GetDomainSRVHosts';$clock->instant=$clock->now()->modify('+61 seconds');
same('refreshed',$observer->run($d->id,readRecords:true),'Newer owned read with an incomplete family');
same('domain_not_in_account',$d->fresh()->observation['record_failure']['code'],'Incomplete families keep the saved read failure');
expect(ObservationRecords::held($d->fresh()),'The incomplete family keeps its record hold');
same('Yes',$membership(),'Membership follows the newer ownership read');
expect(!\Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingReadRetry::absent($d->fresh()),'Newer ownership proof ends absence');
// A complete read clears the failure.
$state->fault='';$clock->instant=$clock->now()->modify('+61 seconds');$observer->run($d->id,readRecords:true);
expect(!isset($d->fresh()->observation['record_failure']),'A complete read clears the saved failure');same('Yes',$membership(),'Recovered membership');
// Record checks off: a newer ownership-only read of the same identity answers membership, while the ownership hold stays for the next record read.
$observation->fault='owner';$clock->instant=$clock->now()->modify('+61 seconds');
same('domain_not_in_account',$observer->run($d->id,readRecords:true),'Ownership loss stops the read');
$drift=$d->fresh()->observation['record_hold'];same('ownership_drift',$drift['reason'],'Ownership loss holds the records');same('No',$membership(),'The ownership hold answers membership');
$observation->fault='';$state->calls=[];$clock->instant=$clock->now()->modify('+61 seconds');$observer->run($d->id,readRecords:false);
same([true,$clock->now()->format(DATE_ATOM)],[$d->fresh()->observation['facts']['owned'],$d->fresh()->observation['facts']['at']],'The ownership-only read saves newer ownership');
same([],$state->calls,'Record checks off read no records');same($drift,$d->fresh()->observation['record_hold'],'Record checks off keep the ownership hold');
same('Yes',$membership(),'A newer ownership-only read answers membership');
$state->fault='';$clock->instant=$clock->now()->modify('+61 seconds');$observer->run($d->id,readRecords:true);
expect(!ObservationRecords::held($d->fresh()),'A complete record read clears the ownership hold');same('Yes',$membership(),'Membership after the record read');
DB::table('domains_observation_work')->where('id',$readJob->id)->update(array_diff_key((array)$readJob,['id'=>true]));\Illuminate\Support\Facades\Auth::login($user);
$nativeSuccessful=true;echo "Initial inventory, sync jobs, sequences, partial failure and authority passed.\n";
