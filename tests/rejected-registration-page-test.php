<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. A registration or transfer the registrar rejected: the customer page promises no expiry.
declare(strict_types=1);
require __DIR__.'/native-app.php';require __DIR__.'/Support/storefront.php';
use Paymenter\Extensions\Servers\Domains\Presentation\{DomainPage, Missing, OwnedDomain};

storefrontViews();
$owned=static fn(string $reason,string $renewal)=>new OwnedDomain(...['rejected.example','Failed','bad',null,$renewal,null,['show'=>'/domains/1'],[],[],[],[],false,'statusReason'=>$reason]);
foreach(['Registration did not finish'=>false,'Transfer did not finish'=>true] as $reason=>$stays){
    $slots=domainPage(view('domains::management.owner-slots',['domain'=>$owned($reason,'On'),'support'=>'/tickets/create'])->render());
    same([],array_keys($slots),$reason.': no expiry, no invoice and nothing to fill in');
    $notice=DomainPage::notice($owned($reason,''),'/tickets/create');
    same(['failed','/tickets/create',$stays],[$notice['state']->value,$notice['action']['url'],DomainPage::stays($owned($reason,''))!==null],$reason.': the way on, and a transfer says what it leaves');
}
// A domain still waiting for its first expiry keeps the existing Missing line.
same(true,DomainPage::expires(new OwnedDomain('waiting.example','Active','ok',null,'',null,['show'=>'/domains/1'],[],[],[],[],false),null,'/tickets/create')['missing'],'Other missing expiries are unchanged');

\Paymenter\Extensions\Servers\Domains\Installation\FoundationSchema::install();\Paymenter\Extensions\Servers\Domains\Renewal\Reminders\ReminderSchema::install();
class RejectedPageGateway extends \App\Classes\Extension\Gateway {
    public function pay(\App\Models\Invoice $invoice,$total){return '';}
    public function receiptLedger(\App\Models\Invoice $invoice):array {return [];}
}
class_alias(RejectedPageGateway::class,'Paymenter\Extensions\Gateways\AeStripe\AeStripe');
$gateway=\App\Models\Gateway::create(['extension'=>'AeStripe','name'=>'Synthetic page receipt','type'=>'gateway','enabled'=>true]);
$user=\App\Models\User::create(['first_name'=>'Synthetic','last_name'=>'Owner','email'=>'rejected@example.test','password'=>'synthetic-password']);
$invoice=new \App\Models\Invoice(['user_id'=>$user->id,'currency_code'=>'USD','status'=>'paid']);$invoice->send_create_email=false;$invoice->save();
$id=\Illuminate\Support\Facades\DB::table('invoice_transactions')->insertGetId(['invoice_id'=>$invoice->id,'amount'=>'1.00','fee'=>'0.00','status'=>'succeeded','gateway_id'=>$gateway->id,'transaction_id'=>'synthetic_rejected']);
$op=(new \Paymenter\Extensions\Servers\Domains\Models\Operation)->forceFill(['state'=>'rejected','action'=>'register','safe_code'=>'refund_approved','invoice_id'=>$invoice->id,...MoneyFacts::returned(MoneyFacts::credit(null,[$id=>100]))]);
same('review',\Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains::order(new \Paymenter\Extensions\Servers\Domains\Models\Domain(['status'=>'registration_rejected']),$op,null)['money'][0]??null,'Missing plain ledger read leaves the refund under review');
$nativeSuccessful=true;echo "Rejected registration page checked.\n";
