<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. A registration or transfer the registrar rejected: the customer page promises no expiry.
declare(strict_types=1);
require __DIR__.'/native-app.php';require __DIR__.'/Support/storefront.php';
use Paymenter\Extensions\Servers\Domains\Presentation\{DomainPage, Missing, OwnedDomain};

storefrontViews();
// Tags become spaces: a heading, a label and a value piece sit next to each other with no whitespace between them.
$norm=static fn(string $html)=>trim(preg_replace('/\s+/',' ',html_entity_decode(strip_tags(preg_replace('/<[^>]+>/',' $0 ',$html)),ENT_QUOTES|ENT_HTML5)));
$owned=static fn(string $reason,string $renewal)=>new OwnedDomain(...['rejected.example','Failed','bad',null,$renewal,null,['show'=>'/domains/1'],[],[],[],[],false,'statusReason'=>$reason]);
foreach(['Registration did not finish'=>['Not registered',''],'Transfer did not finish'=>['Not transferred','The domain stays at your current registrar. ']] as $reason=>[$value,$note]){
    $note=trim($note);
    same(['missing'=>false,'tone'=>null,'value'=>$value,'note'=>$note],DomainPage::expires($owned($reason,''),null,'/tickets/create'),$reason.': Expires says what happened');
    $card=$norm(view('domains::partials.owner-renew',['domain'=>$owned($reason,''),'support'=>'/tickets/create'])->render());
    $want=trim($value.' '.$note).(Missing::supportUrl()!==null?' Contact support':'');
    expect(str_starts_with($card,'Renewal Expires '.$want)&&!str_contains($card,Missing::FILLS)&&!str_contains($card,Missing::LABEL),$reason.': the Renewal card reads '.$want.', got '.$card);
    same(null,DomainPage::nextInvoice($owned($reason,'On'),null,'/tickets/create'),$reason.': no next invoice is promised');
}
// A domain still waiting for its first expiry keeps the existing Missing line.
same(true,DomainPage::expires(new OwnedDomain('waiting.example','Active','ok',null,'',null,['show'=>'/domains/1'],[],[],[],[],false),null,'/tickets/create')['missing'],'Other missing expiries are unchanged');

\Paymenter\Extensions\Servers\Domains\Services\FoundationSchema::install();\Paymenter\Extensions\Servers\Domains\Services\ReminderSchema::install();
class RejectedPageGateway extends \App\Classes\Extension\Gateway {
    public function pay(\App\Models\Invoice $invoice,$total){return '';}
    public function receiptLedger(\App\Models\Invoice $invoice):array {return [];}
}
class_alias(RejectedPageGateway::class,'Paymenter\Extensions\Gateways\RejectedPage\RejectedPage');
$gateway=\App\Models\Gateway::create(['extension'=>'RejectedPage','name'=>'Synthetic page receipt','type'=>'gateway','enabled'=>true]);
$user=\App\Models\User::create(['first_name'=>'Synthetic','last_name'=>'Owner','email'=>'rejected@example.test','password'=>'synthetic-password']);
$invoice=new \App\Models\Invoice(['user_id'=>$user->id,'currency_code'=>'USD','status'=>'paid']);$invoice->send_create_email=false;$invoice->save();
$id=\Illuminate\Support\Facades\DB::table('invoice_transactions')->insertGetId(['invoice_id'=>$invoice->id,'amount'=>'1.00','fee'=>'0.00','status'=>'succeeded','gateway_id'=>$gateway->id,'transaction_id'=>'synthetic_rejected']);
$op=(new \Paymenter\Extensions\Servers\Domains\Models\Operation)->forceFill(['state'=>'rejected','action'=>'register','safe_code'=>'refund_approved','invoice_id'=>$invoice->id,'funding'=>['refund'=>['to'=>'account_credit','amount'=>'1.00','payments'=>[['id'=>$id,'amount_minor'=>100]]]]]);
same(\Paymenter\Extensions\Servers\Domains\Money\Returns\ReceiptReturns::REVIEW[1],\Paymenter\Extensions\Servers\Domains\Services\OwnedDomains::order(new \Paymenter\Extensions\Servers\Domains\Models\Domain(['status'=>'registration_rejected']),$op,null)['return']??null,'Missing plain ledger read leaves the refund under review');
$nativeSuccessful=true;echo "Rejected registration page checked.\n";
