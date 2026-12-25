<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/stored-waits.php';
// Native ownership, encrypted account binding and Blade must run together to catch hidden renewal actions.
require __DIR__.'/Support/reconciliation-fixture.php';
$cataloguePorts=$ports;
require __DIR__.'/Support/owner-pages.php';
use Paymenter\Extensions\Servers\Domains\Renewal\BillingCalendar;
use App\Models\{Invoice,Role};
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedDomainController;
use Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryAccounts;

[$registration]=$prepare(placeholderComFixtureName('customer-renewal-options-placeholder.com'));
same('succeeded',$reconcile->run($registration->id)->state,'Registration has its confirmed billing anchor');
$d=$registration->domain()->firstOrFail();$server=$product->server;
storefrontViews();$session=app('request')->session();
fixtureRules($server, ['early_renewal'=>true]);
$clock->instant=new DateTimeImmutable('2027-09-27T12:00:00Z');
activeCommerceFacts($clock->now(),$clock->now()->modify('+30 days'),$cataloguePorts);
$binding=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$server->id)->sole());
$query=new Paymenter\Extensions\Servers\Domains\Catalogue\Query($binding,['com'],'renew');
$cost=new Paymenter\Extensions\Servers\Domains\Catalogue\Cost('renew',1,true,'8.0000',Paymenter\Extensions\Servers\Domains\Data\CostUnit::TermTotal,'synthetic',$clock->now(),$clock->now()->modify('+30 days'));
$cataloguePorts->apply(new Paymenter\Extensions\Servers\Domains\Catalogue\FeedObserved($binding,'com',[$cost]),$cataloguePorts->readOffers($query,Paymenter\Extensions\Servers\Domains\Catalogue\Context::Staff)[0]->revision);
$staff=commerceUser();$role=Role::create(['name'=>'Funding reviewer','permissions'=>['admin.domains.manage','admin.domains.fund']]);$staff->update(['role_id'=>$role->id]);
$request=Request::create('/domains/'.$d->id,'GET');$request->setUserResolver(fn()=>$user);$request->setLaravelSession($session);
$render=fn()=>(new OwnedDomainController($owners))->show($request,$d->id)->render();
// Renewal On and no renewal invoice yet: the page has no invoice slot, and the list says when an invoice is late. After expiry the list shows Expired.
$dates=BillingCalendar::dates($d->fresh()->provider_expires_at, ...BillingCalendar::timing());
$expires=$d->fresh()->provider_expires_at->format('Y-m-d');$at=$clock->instant;
expect($d->fresh()->provenance!=='adopted'&&$dates['issue']<$expires,'A registered domain with its renewal invoice issued before expiry');
$facts=static function(string $day)use($clock,$user,$d,$owners):array {
    $clock->instant=new DateTimeImmutable($day.'T12:00:00Z');
    $s=(new \Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainSummaries)->one($user,$d->id,$clock->now()->getTimestamp());
    return [$s,Paymenter\Extensions\Servers\Domains\Presentation\DomainListRow::renewal($s),Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::slots($owners->present($d->fresh()),$s,null)['invoice']['state']??null];
};
try{
    foreach([[$dates['issue'],'-1 day',false],[$dates['issue'],'+1 day',true],[$expires,'+1 day',false]] as [$day,$move,$late]){
        [$s,$row,$slot]=$facts((new DateTimeImmutable($day))->modify($move)->format('Y-m-d'));
        same([$late,null],[$row['invoiceMissing'],$slot],"A late invoice shows on the list, and the page has no slot without one: $day $move");
    }
    same('expired',$s->statusState,'After expiry the list shows Expired');
    // While we send no renewal invoices a late one is paused, as the page says, and nobody is sent to support for it.
    $bindings->setProcessing($server->id,false);
    [$s,$row]=$facts((new DateTimeImmutable($dates['issue']))->modify('+1 day')->format('Y-m-d'));$cells=Paymenter\Extensions\Servers\Domains\Presentation\DomainListRow::cells($s);
    same([false,null,null],[$row['invoiceMissing'],$cells['invoice'],$cells['invoiceFix']],'A paused renewal invoice is not a missing one');
    same([Paymenter\Extensions\Servers\Domains\Presentation\State::Paused,Paymenter\Extensions\Servers\Domains\Presentation\RenewalPayment::PAUSED],[$cells['renew']->state,$cells['renew']->sub],'The list says what the domain page says');
    $bindings->setProcessing($server->id,true,syntheticActivation());
}finally{$clock->instant=$at;}
foreach([false,true] as $complimentary){
    if($complimentary){ComplimentaryAccounts::set($user->id,$staff,true,'Synthetic funding authorization',$clock);}
    $before=Invoice::count();same(0,DB::transactionLevel(),'Customer page starts outside financial locks');
    $html=$render();
    expect(isset(domainPage($html)['renew']),'Eligible '.($complimentary?'complimentary':'paid').' customer sees Renew now');
    expect(str_contains($html,'<option value="1"'),'Customer renewal offers its supported annual term');
    same([1],$ownerBilling->renewalChoices($d->fresh())['terms'],'Advisory terms agree with the native page');
    $preview = $ownerBilling->renewalChoices($d->fresh());
    same($complimentary?'0.00':'10.40',$preview['lines'][1]['total'],'Customer sees the authorized renewal price');
    same($before,Invoice::count(),'Advisory page creates no invoice');
    $bindings->setProcessing($server->id,false);
    expect(!isset(domainPage($render())['renew']),'Processing off still hides customer renewal');
    commerceReject(fn()=>$ownerBilling->invoice($d->id,$user,1));
    same($before,Invoice::count(),'Processing off cannot issue debt');
    $bindings->setProcessing($server->id,true,syntheticActivation());
}
// Read-only advice never relaxes the transaction requirement of the default writer guard.
$account=Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$server->id)->sole();
try{$bindings->requireProcessingLocked($server->fresh(),$account);expect(false,'Writer guard requires a transaction');}
catch(LogicException $e){same('Locked processing requires an outer transaction.',$e->getMessage(),'Writer guard preserved');}
$invoice=$ownerBilling->invoice($d->id,$user,1);
same(['paid',0.0],[$invoice->status,(float)$invoice->total],'Authorized complimentary renewal still uses the guarded invoice writer');
// The zero informational receipt has its own issue date, not the standard unpaid-debt calendar.
$summary=(new \Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainSummaries)->one($user,$d->id,$clock->now()->getTimestamp());
expect(!$summary->renewalInvoiceMissing,'Funded complimentary renewal is not a missing invoice on the list');
$row=Paymenter\Extensions\Servers\Domains\Presentation\DomainListRow::renewal($summary);
same(Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::PAID_LABEL.' paid',$row['note'],'List and customer page agree on the issued renewal state');
same('paid',Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::slots($owners->present($d->fresh()),$summary,null)['invoice']['state'],'Detail shows the same paid receipt');
// An issued invoice is never called missing after expiry.
try{[$s,$row,$next]=$facts((new DateTimeImmutable($expires))->modify('+1 day')->format('Y-m-d'));same(['paid',false],[$next,$s->renewalInvoiceOverdue],'After expiry an issued invoice keeps its own state');}finally{$clock->instant=$at;}
// An informational receipt cannot hide a changed/nonzero line or a foreign owner.
$item=$invoice->items()->sole();$item->forceFill(['price'=>'1.00'])->saveQuietly();
$summary=(new \Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainSummaries)->one($user,$d->id,$clock->now()->getTimestamp());
expect($summary->renewalInvoiceReview && !$summary->renewalInvoicePaid,'Changed complimentary receipt remains under review');
same('review',Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::slots($owners->present($d->fresh()),$summary,null)['invoice']['state'],'Changed receipt detail stays under review');
// The customer's actual page keeps the refusal: the rendered invoice slot is under review, never paid, and moves nothing.
$money=static fn():string=>serialize([DB::table('invoices')->get(),DB::table('invoice_items')->get(),DB::table('invoice_transactions')->get(),DB::table('credits')->get(),\Paymenter\Extensions\Servers\Domains\Models\Operation::all()->map->getRawOriginal()->all()]);
$unchanged=$money();same('review',domainPage($render())['invoice']['state'],'Rendered changed receipt stays under review');
same($unchanged,$money(),'Rendering the changed receipt moves no money and changes no request');
$item->forceFill(['price'=>'0.00'])->saveQuietly();$invoice->forceFill(['user_id'=>$staff->id])->saveQuietly();
$summary=(new \Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainSummaries)->one($user,$d->id,$clock->now()->getTimestamp());
expect($summary->renewalInvoiceReview && !$summary->renewalInvoicePaid,'Foreign receipt cannot supply list payment state');
same('review',Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::slots($owners->present($d->fresh()),$summary,null)['invoice']['state'],'Foreign receipt detail stays under review');
$invoice->forceFill(['user_id'=>$user->id])->saveQuietly();
$held=\Paymenter\Extensions\Servers\Domains\Models\Operation::where('invoice_id',$invoice->id)->sole();$held->update(['state'=>'uncertain']);
$summary=(new \Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainSummaries)->one($user,$d->id,$clock->now()->getTimestamp());
expect($summary->renewalInvoiceReview&&!$summary->renewalInvoicePaid,'Held complimentary receipt remains Under review on list');
same('review',Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::slots($owners->present($d->fresh()),$summary,null)['invoice']['state'],'Held complimentary detail matches list');

// Cancellation is only a presentation verdict after complete ledger membership validation.
$held->update(StoredWait::seed('payment'));$invoice->forceFill(['status'=>'cancelled'])->saveQuietly();
$summary=(new \Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainSummaries)->one($user,$d->id,$clock->now()->getTimestamp());
// Complimentary cancelled receipts are not ordinary debt: they remain under review.
same('review',Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::slots($owners->present($d->fresh()),$summary,null)['invoice']['state'],'Cancelled complimentary receipt cannot masquerade as ordinary cancelled debt');

$nativeSuccessful=true;echo "Native paid and complimentary customer renewal options passed.\n";
