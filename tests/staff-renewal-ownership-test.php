<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Registrar and payment transports are synthetic.
declare(strict_types=1);
require __DIR__.'/Support/departure-fixture.php';
$invoice=$issueDepartureRenewal();
require __DIR__.'/Support/staff-panel.php';
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\{ListDomains,ViewDomain};
use Paymenter\Extensions\Servers\Domains\Admin\Support\StaffDomainInputs;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions;
use Paymenter\Extensions\Servers\Domains\Services\ObligationAlerts;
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
expect(str_contains(panelRowText($fenced->html(),'Next invoice')??'','Paused'),'The invoice schedule stays visible as paused during departure review');
same('On',DomainDecisions::for($d->fresh())['Renewal']['value'],'The saved Auto-renew preference stays visible');
// Pausing collection keeps the existing debt's identity and amount visible, with or without a due date.
same($money,$nativeMoney(),'The preceding staff list and detail preserve all native money records');
$invoice->update(['number'=>'INV-142']);
foreach ([$invoice->due_at,null] as $due) {
    // Synthetic retained-data variant; the normal invoice writer keeps its immutable calendar guard.
    Illuminate\Support\Facades\DB::table('invoices')->where('id',$invoice->id)->update(['due_at'=>$due]);$unchanged=$nativeMoney();
    $paused=Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$d->id])->assertSuccessful();
    $line=panelRowText($paused->html(),'Next invoice')??'';
    expect(str_contains($line,\Paymenter\Extensions\Servers\Domains\Admin\Support\Facts::invoiceName((int)$invoice->id))&&str_contains($line,(string)$invoice->fresh()->formattedTotal),'Paused renewal shows the native invoice identity and total');
    same($unchanged,$nativeMoney(),'Viewing paused invoice details preserves all money records');
    same(null,panelRowText($paused->html(),'Open invoice'),'The paused renewal invoice is listed once, in Next invoice');
}
// Staff who may open the invoice reach it from the Next invoice line.
$billing=staffUser([Staff::VIEW,'admin.invoices.update']);Illuminate\Support\Facades\Auth::setUser($billing);
$linked=new DOMXPath((static function(string $html){$dom=new DOMDocument;@$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);return $dom;})(Livewire::actingAs($billing)->test(ViewDomain::class,['record'=>$d->id])->assertSuccessful()->html()));
same(1,$linked->query('//div[@data-domains-row][starts-with(normalize-space(div[contains(concat(" ",@class," ")," domains-panel-row-k ")]),"Next invoice")]//a[@href="'.\Paymenter\Extensions\Servers\Domains\Admin\Support\Facts::invoiceUrl((int)$invoice->id).'"]')->length,'The paused Next invoice links the renewal invoice');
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
expect(($schedule=panelRowText($restored->html(),'Next invoice'))!==null&&!str_contains($schedule,'Paused'),'Positive ownership restores the invoice schedule');
// A stale saved row must not revive an alert whose current-state predicate has cleared.
ObligationAlerts::record($d->fresh(),RenewalOwnership::REVIEW,$clock->now()->getTimestamp());
same(false,in_array(RenewalOwnership::REVIEW,$live(),true),'Positive current ownership hides even an unresolved stale review');
same(false,DomainDecisions::for($d->fresh())['Renewal']['alert']??false,'The registered Renewal alert clears after positive ownership');
Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$d->id])->assertActionHidden('check_departure');
same($money,$nativeMoney(),'Viewing the fence and recovery does not change existing debt or payments');
same($policy,$d->fresh()->renewal_policy,'Viewing the fence and recovery does not change the saved renewal preference');
echo "Staff renewal display follows ownership proof.\n";
$nativeSuccessful=true;
