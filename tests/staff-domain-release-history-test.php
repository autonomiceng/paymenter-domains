<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Native staff domain page and action boundaries.
declare(strict_types=1);
require __DIR__.'/Support/staff-domain-edits.php';
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\{Auth,DB};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ViewOperation;
use Paymenter\Extensions\Servers\Domains\Admin\Actions\DomainEditActions;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{DomainObservation, ObservationSchema};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{DomainManagement, OwnerPorts};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperations;
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementForms;
use Paymenter\Extensions\Servers\Domains\Presentation\Reader;
$viewer=staffUser([Staff::VIEW]);
// Real paid requests and Livewire Release, as the domain page reads them.
$releaseStaff=staffUser([Staff::VIEW,'admin.domains.manage',StaffOperationReview::permission('hold'),StaffOperationReview::permission('release')]);
$releaseStaff->update(['first_name'=>'Alex','last_name'=>'Admin']);
$releaseOps=[$new(placeholderComFixtureName('rail-release-placeholder.com'),action:'transfer'),$new(placeholderComFixtureName('rail-held-placeholder.com'),action:'transfer')];
$reviews=new StaffOperations($clock);
foreach ($releaseOps as $request) {
    $key=StaffOperationReview::ticket($releaseStaff->id,$request->domain_id,$request->id,'hold',StaffOperationReview::stamp($request,$request->domain),$clock);
    $reviews->run($releaseStaff,$request->domain_id,$request->id,'hold',$key,'Put on hold');
}
$clock->instant=$clock->now()->modify('+5 minutes');
DB::table('domains_accounts')->where('server_id',$releaseOps[0]->server_id)->update(['processing_enabled'=>false]);
$before=$nativeMoney();
Livewire::actingAs($releaseStaff)->test(ViewOperation::class,['record'=>$releaseOps[0]->id])->assertActionEnabled('release')
    ->callAction('release')->assertHasNoActionErrors()->assertNotified('Hold released');
same('queued',$releaseOps[0]->fresh()->state,'The real Release queues the request while Orders is off');
same($before,$nativeMoney(),'Paused release preserves money');
$reason=\Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts::NOT_SENT;$released=$releaseOps[0];
foreach ($releaseOps as $i=>$request) {
    $html=Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$request->domain_id])->assertSuccessful()->html();
    $rail=storefrontDom($html)->query('//*[@data-piece="trace"]/li');
    same([1,'transfer'],[$rail->length,$rail->item(0)->getAttribute('data-domains-state')],'One entry for the transfer, held or released');
    same([OperationResource::getUrl('view',['record'=>$request->id])],array_map(fn($a)=>$a->getAttribute('href'),iterator_to_array(storefrontDom($html)->query('//*[@data-piece="trace"]//a'))),'Its title opens the request');
    // Nothing was sent, so no reader waits for a registrar. Staff read the queue's own reason, the same as in the head.
    $told=array_map(static fn($reader)=>domainHistory($request->domain,$reader)[0],[Reader::Staff,Reader::Customer]);
    same([['held',$i===0?'queued':'held'],false],[array_column($told,'outcome'),isset($told[1]['facts']['reason'])],'An unsent transfer waits for us');
    if ($i===0) { same($reason,$told[0]['facts']['reason'],'The released request keeps its Orders-off reason'); }
}
// With Orders off in the head, a Registrar alert keeps its whole cause and the row drops only the paused words.
\Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts::record($released->domain->fresh(),'renewal_funds',time());
$cause=DomainDecisions::alertCause('renewal_funds');
$shown=domainPage(Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$released->domain_id])->assertSuccessful()->html());$registrarText=$shown['registrar']['text'];
same(1,substr_count($registrarText,$cause),'The Registrar row says the whole alert cause once: '.$registrarText);
expect(!str_contains(strtolower($registrarText),strtolower(\Paymenter\Extensions\Servers\Domains\Presentation\State::OrdersPaused->label())),'The Registrar row leaves Orders off to the head: '.$registrarText);
expect(str_contains(implode(' ',array_column($shown['notices']??[],'text')),$reason),'The head still says Orders are off');
DB::table('domains_obligation_alerts')->where('domain_id',$released->domain_id)->delete();
echo "Staff release history passed.\n";$nativeSuccessful=true;
