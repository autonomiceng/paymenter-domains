<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/stored-waits.php';
// Persist native Invoice and Operation models, then render the real staff facts and Filament page.
require __DIR__.'/native-app.php';
require __DIR__.'/Support/staff-panel.php';
use App\Models\Invoice;
use Illuminate\Support\Facades\{Auth,DB};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain;
staffPanel();[, $d]=staffData(true);staffRenewalsOn($d);$actor=staffUser([Staff::VIEW]);Auth::setUser($actor);
$owner=App\Models\User::create(['first_name'=>'Invoice','last_name'=>'Owner','email'=>'staff-renewal-owner@example.test','password'=>'synthetic-password']);
DB::table('domains_domains')->where('id',$d->id)->update(['user_id'=>$owner->id]);$d=$d->fresh();
$planned=today()->addDays(120-21)->format('M j, Y');$due=today()->addDays(100);
same($planned,DomainDecisions::for($d->fresh())['Next invoice']['value'],'Without an issued invoice staff see the planned issue date');
$invoice=Invoice::withoutEvents(fn()=>Invoice::create(['user_id'=>$d->user_id,'currency_code'=>'USD','status'=>'pending','due_at'=>$due]));
$renewal=Operation::create(['domain_id'=>$d->id,'service_id'=>$d->service_id,'server_id'=>$d->server_id,'registrar_key'=>$d->registrar_key,
    'account_fingerprint'=>$d->account_fingerprint,'authority_generation'=>$d->authority_generation,'operation_key'=>'staff-open-renewal',
    'invoice_id'=>$invoice->id,'action'=>'renew','term'=>1,...StoredWait::seed('payment'),
    'base_expires_at'=>$d->provider_expires_at,'policy'=>['calendar'=>['due'=>$due->format('Y-m-d')]]]);
// A later privacy bill must not replace the outstanding domain renewal facts.
$privacy=Invoice::withoutEvents(fn()=>Invoice::create(['user_id'=>$d->user_id,'currency_code'=>'USD','status'=>'pending','due_at'=>$due->copy()->addDay()]));
$privacyOp=$renewal->replicate();$privacyOp->fill(['operation_key'=>'staff-open-privacy','invoice_id'=>$privacy->id,'action'=>'privacy_renew']);$privacyOp->save();
$line='Due '.$due->format('M j, Y');$facts=DomainDecisions::for($d->fresh());
same([$line,'Proforma #'.$invoice->id],[$facts['Next invoice']['value'],$facts['Open invoice']['value']],'An issued renewal invoice takes precedence over the future issue date');
Livewire\Livewire::actingAs($actor)->test(ViewDomain::class,['record'=>$d->id])->assertSee($line)->assertDontSee($planned);
$policy=$d->renewal_policy??[];$d->update(['renewal_policy'=>[...$policy,'owner_auto_renew'=>false]]);
same($line,DomainDecisions::for($d->fresh())['Next invoice']['value'],'Turning off future renewals does not hide an already-issued invoice');
// Payment owns this cycle until the registrar confirms a later expiry.
DB::table('invoices')->where('id',$invoice->id)->update(['status'=>'paid']);$d->update(['renewal_policy'=>$policy]);
foreach(['queued','succeeded'] as $state){
    $renewal->update(['state'=>$state]);
    expect(!array_key_exists('Next invoice',DomainDecisions::for($d->fresh())),'A paid '.$state.' renewal cannot forecast another invoice for the same cycle');
}
$expiry=$d->provider_expires_at;
$nextExpiry=$expiry->copy()->addYearNoOverflow();
$renewal->update(['confirmed_expires_at'=>$nextExpiry]);$d->update(['provider_expires_at'=>$nextExpiry]);
$nextInvoice=DomainDecisions::for($d->fresh())['Next invoice']['value'];
same($nextExpiry->copy()->subDays(21)->format('Y-m-d'),gmdate('Y-m-d',strtotime($nextInvoice.' UTC')),'A confirmed later expiry forecasts the next cycle invoice');
// Reopening native debt does not restore the closed operation's renewal authority.
$d->update(['provider_expires_at'=>$expiry]);
$renewal->update(['state'=>'rejected','safe_code'=>'renewal_cancelled_unpaid']);
$invoice->update(['status'=>'cancelled']);$invoice->update(['status'=>'pending']);
$facts=DomainDecisions::for($d->fresh());
same($planned,$facts['Next invoice']['value'],'Reopened debt for a closed renewal cannot replace the future schedule');
same('Proforma #'.$privacy->id,$facts['Open invoice']['value'],'Closed renewal debt cannot displace another open invoice');
$nativeSuccessful=true;echo "Staff Next invoice reflects the open renewal invoice.\n";
