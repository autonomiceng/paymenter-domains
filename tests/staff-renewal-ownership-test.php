<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Registrar and payment transports are synthetic.
declare(strict_types=1);
require __DIR__.'/Support/departure-fixture.php';
$invoice=$issueDepartureRenewal();
require __DIR__.'/Support/staff-panel.php';
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\{ListDomains,ViewDomain};
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\{DomainDecisions, StaffDomainInputs};
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalOwnership;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalAutoPay;

$nativeSuccessful=false;
staffPanel();$viewer=staffUser([Staff::VIEW]);Illuminate\Support\Facades\Auth::setUser($viewer);
$money=$nativeMoney();$policy=$d->fresh()->renewal_policy;
same(false,RenewalAutoPay::ready($d->fresh()->service),'Unsupported agreement cannot collect domain debt');
$facts=DomainDecisions::for($d->fresh());
same(['Renewal','warning'],DomainDecisions::ALERTS[RenewalOwnership::REVIEW]??null,'Departure review has its registered billing row and tone');
same(true,$facts['Renewal']['alert']??false,'The fenced holding presents a registered Renewal alert');
same(false,in_array(ObligationAlerts::LABELS[RenewalOwnership::REVIEW],$facts['Open alerts']['value']??[],true),'Departure review needs no Open alerts fallback');
$live=static fn()=>array_column(StaffDomainInputs::for([$d->fresh()])[$d->id]['alerts'],'code');
same(true,in_array(RenewalOwnership::REVIEW,$live(),true),'Current ownership absence keeps the review live');
$list=Livewire::actingAs($viewer)->test(ListDomains::class)->searchTable($d->domain)->assertCanSeeTableRecords([$d]);
same(DomainResource::getUrl('view',['record'=>$d->id]),$list->instance()->getTable()->getRecordUrl($d->fresh()),'The registered alert opens its staff domain page');
$fenced=Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$d->id])->assertSuccessful();
$fenced->assertActionHidden('sync_now');
same('paused',domainPage($fenced->html())['due']['state'],'The invoice schedule stays visible as paused during departure review');
same('Paused',DomainDecisions::for($d->fresh())['Renewal']['value'],'Billing sends no invoice while the domain may have left, so Auto-renew is not On');
$listed=static fn():string=>(static fn($page)=>$page->getTable()->getColumn('auto_renew')->record($page->getTableRecords()->firstWhere('id',$d->id))->getState())(Livewire::actingAs($viewer)->test(ListDomains::class)->searchTable($d->domain)->instance());
$kept=$d->fresh()->renewal_policy;$states=[$listed()];$d->fresh()->update(['renewal_policy'=>[...$kept??[],'owner_auto_renew'=>false]]);$states[]=$listed();$d->fresh()->update(['renewal_policy'=>$kept]);
$late=Illuminate\Support\Facades\DB::table('domains_domains')->where('id',$d->id);$until=$late->value('provider_expires_at');$late->update(['provider_expires_at'=>app(Paymenter\Extensions\Servers\Domains\Contracts\Clock::class)->now()->modify('+2 days')->format('Y-m-d H:i:s')]);
same(['Paused','Paused'],[$listed(),DomainDecisions::for($d->fresh())['Renewal']['value']],'Too late for an invoice, a suspected departure still pauses Auto-renew');$late->update(['provider_expires_at'=>$until]);
same(['Paused','Off'],$states,'A suspected departure pauses Auto-renew in the list and leaves Off as it is');
same($money,$nativeMoney(),'The preceding staff list and detail preserve all native money records');
// Pausing collection keeps the issued invoice's name and exact total, listed once, and staff who may open it get its link.
$shown=domainPage($fenced->html());$line=$shown['due']['text'];
expect(str_contains($line,\Paymenter\Extensions\Servers\Domains\Admin\Support\Facts::invoiceName((int)$invoice->id))&&str_contains($line,(string)$invoice->fresh()->formattedTotal),'Paused renewal shows the native invoice identity and total');
same(false,isset($shown['invoice']),'The paused renewal invoice is listed once, in Next invoice');
$day=Paymenter\Extensions\Servers\Domains\Presentation\StaffTime::day($invoice->fresh()->due_at);
Illuminate\Support\Facades\DB::beginTransaction();App\Helpers\ExtensionHelper::addProcessingPayment($invoice,null,$invoice->total,'0.00','paused-renewal-processing');
$paying=domainPage(Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$d->id])->html())['due']['text'];Illuminate\Support\Facades\DB::rollBack();
same([true,true,false],[str_contains($line,$day),str_contains($paying,'Payment processing'),str_contains($paying,$day)],'A paused renewal names its due day only until a payment is on its way');
$billing=staffUser([Staff::VIEW,'admin.invoices.update']);Illuminate\Support\Facades\Auth::setUser($billing);
same([\Paymenter\Extensions\Servers\Domains\Admin\Support\Facts::invoiceUrl((int)$invoice->id)],domainPage(Livewire::actingAs($billing)->test(ViewDomain::class,['record'=>$d->id])->assertSuccessful()->html())['due']['links'],'The paused Next invoice links the renewal invoice');
Illuminate\Support\Facades\Auth::setUser($viewer);
$money=$nativeMoney();

// A positive read for a foreign provider reference cannot contradict the retained ownership fence.
$absentMembership=DomainDecisions::for($d->fresh())['In registrar account'];
expect($absentMembership['value']!==null,'Definite absence has a known membership value');
$review=App\Models\Notification::create(['user_id'=>$viewer->id,'title'=>'Domain under review','body'=>$d->domain,'url'=>DomainResource::getUrl('view',['record'=>$d->id])]);
$observation->domainId='457';
same('refreshed',$read(),'A foreign provider reference still saves diagnostic facts');
same(null,$review->fresh()->read_at,'Retained absence keeps Domain under review unread');
same(true,$d->fresh()->observation['facts']['owned'],'The foreign read contains a newer positive diagnostic');
same(true,\Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingReadRetry::absent($d->fresh()),'Foreign provider facts cannot clear the retained identity-scoped absence');
same(true,RenewalOwnership::blocked($d->fresh()),'Identity-scoped absence still blocks renewal');
same($absentMembership,DomainDecisions::for($d->fresh())['In registrar account'],'Staff membership retains the same absence answer after foreign-provider recovery');
same(true,DomainDecisions::for($d->fresh())['Renewal']['alert']??false,'Foreign-provider recovery retains the billing review');
$observation->domainId='456';
same('refreshed',$read(),'Positive ownership restores the billing display');
expect($review->fresh()->read_at!==null,'Resolving the departure review marks Domain under review read');
expect(DomainDecisions::for($d->fresh())['In registrar account']['value']!==$absentMembership['value'],'Same-provider recovery restores membership');
$restored=Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$d->id])->assertSuccessful();
same($invoice->fresh()->due_at->format('Y-m-d'),DomainDecisions::for($d->fresh())['Next invoice']['due']??null,'Positive ownership restores the invoice schedule');
// A stale saved row must not revive an alert whose current-state predicate has cleared.
ObligationAlerts::record($d->fresh(),RenewalOwnership::REVIEW,$clock->now()->getTimestamp());
same(false,in_array(RenewalOwnership::REVIEW,$live(),true),'Positive current ownership hides even an unresolved stale review');
same(false,DomainDecisions::for($d->fresh())['Renewal']['alert']??false,'The registered Renewal alert clears after positive ownership');
Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$d->id])->assertActionHidden('check_departure');
same($money,$nativeMoney(),'Viewing the fence and recovery does not change existing debt or payments');
same($policy,$d->fresh()->renewal_policy,'Viewing the fence and recovery does not change the saved renewal preference');
echo "Staff renewal display follows ownership proof.\n";
$nativeSuccessful=true;
