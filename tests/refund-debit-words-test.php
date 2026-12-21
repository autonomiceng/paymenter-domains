<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
$fixtureReadyRegistration = true;
require __DIR__.'/Support/renewal-execution.php';
use App\Models\{Credit,Invoice,Role};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts;
use Paymenter\Extensions\Servers\Domains\Catalogue\{Context,Cost,FeedObserved,Query};
use Paymenter\Extensions\Servers\Domains\Data\CostUnit;
use Paymenter\Extensions\Servers\Domains\Models\Account;

$binding=AccountBindings::binding(Account::where('server_id',$tlds[0]->server_id)->sole());
$query=new Query($binding,[$tlds[0]->tld],'register');
$clock->instant=$clock->now()->modify('+1 second');
$ports->apply(new FeedObserved($binding,$tlds[0]->tld,[new Cost('register',1,true,'7.6923',CostUnit::TermTotal,'synthetic',$clock->now(),$clock->now()->modify('+1 day'))]),
    $ports->readOffers($query,Context::Staff)[0]->revision);
$role=Role::create(['name'=>'Refund staff','permissions'=>['admin.domains.manage','admin.invoices.update']]);
$staff=commerceUser();$staff->update(['role_id'=>$role->id]);
$op=$new('refund-debit-words-placeholder.com');$op->update(['state'=>'held','safe_code'=>'staff_review']);
same(1000,PricingRule::minor($op->amount),'Ten-dollar paid line');
$bill=Invoice::findOrFail($op->invoice_id);
DB::transaction(fn()=>$bill->adjustmentNotes()->create(['type'=>'debit','amount'=>'1.00','status'=>'active','description'=>'Additional charge']));
same(['amount'=>'10.00','currency'=>'USD'],(new Refunds($clock))->refundHeld($staff,$op->id,'customer_cancelled'),'Only the payment is returned');
same(1100,MoneyFacts::waiver($op->fresh())['minor'],'The unpaid debit increases debt, not payment');
$limit=RequestFacts::refundLimit($op->fresh(),false);
expect($limit!==null&&!str_contains(strtolower($limit),'dispute')&&!str_contains(strtolower($limit),'already returned'),'An unpaid debit does not imply a dispute or earlier return');
$nativeSuccessful=true;
