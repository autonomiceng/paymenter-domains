<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Registrar and payment transports are synthetic.
declare(strict_types=1);
require_once __DIR__.'/Support/stored-waits.php';
require __DIR__.'/Support/departure-fixture.php';
$invoice=$issueDepartureRenewal();
require_once __DIR__.'/Support/staff-panel.php';
require __DIR__.'/Support/money-receipt.php';
require_once __DIR__.'/Support/fixture-cases.php';
use App\Enums\InvoiceTransactionStatus;
use App\Models\{Credit,Gateway,InvoiceTransaction,Service,User};
use Illuminate\Support\Facades\{DB,Mail,URL};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Mail\DomainNotice;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Money\{InvoiceMoney, MoneyDecisions};
use Paymenter\Extensions\Servers\Domains\Money\Allocations\FundsWaits;
use Paymenter\Extensions\Servers\Domains\Money\Native\{MoneyOutcome, MoneyRequest};
use Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Holding\Retention\{DepartureProof, HoldingDeparture};
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\{Reminders};
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalOwnership;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffHoldingReview;
use Paymenter\Extensions\Servers\Domains\Money\{MoneyDisplay, Returns\ReceiptReturns, Returns\RefundPayment, StripeGateway};
// Every case starts from the same issued renewal followed by the registrar's definite absence. Each case adds its own
// payment history, then runs the real staff departure decision or refund sweep against it.
$nativeSuccessful=false;
staffPanel();
class_alias(MoneyReceiptGateway::class,'Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe');
$renewal=$d->operations()->where('action','renew')->where('invoice_id',$invoice->id)->sole();
$cash=static fn(int $owner)=>PricingRule::minor((string)(Credit::where('user_id',$owner)->where('currency_code','USD')->value('amount')??'0.00'));
$owner=(int)$d->user_id;$amount=PricingRule::minor((string)$renewal->amount);
$staff=staffUser([Staff::VIEW,'admin.domains.manage',HoldingDeparture::PERMISSION]);
$confirm=static function(string $reason='other_registrar')use($staff,$d,$clock){
    $ticket=StaffHoldingReview::ticket((int)$staff->id,(int)$d->id,HoldingDeparture::ACTION,StaffHoldingReview::stamp(HoldingLocks::take($d->fresh(),advisory:true)),$clock);
    return (new HoldingDeparture($clock))->confirm($staff,(int)$d->id,$ticket,$reason,'Checked the registrar account.');
};
// Pin each case to the prepared read and Carbon clocks explicitly, whatever a reset restores.
$pinned=[$clock->now(),Carbon\Carbon::getTestNow(),Carbon\CarbonImmutable::getTestNow()];
$pin=static function()use($clock,$pinned):void{[$clock->instant,$native,$immutable]=$pinned;Carbon\Carbon::setTestNow($native);Carbon\CarbonImmutable::setTestNow($immutable);};
$fixed=compact('d','invoice','renewal','cash','owner','amount','confirm','clock','pin','bindings');

// A paid unsent renewal goes back where each payment came from: the card share to its card, the rest to the old owner's
// account credit, inside the departure decision.
// The amounts in the refund emails sent so far.
$creditMails=static fn()=>Mail::queued(DomainNotice::class,static fn($mail)=>$mail->emailTemplate->key==='domains_domain_order_refunded')->map(static fn($mail)=>$mail->data['amount'])->values()->all();
$cases['card-return']=static function()use($fixed,$fixture,$creditMails):void {extract($fixed);
    $pin();
    require __DIR__.'/Support/reminder-mail.php';restore_exception_handler();
    Gateway::create(['extension'=>'AeStripe','name'=>'Synthetic card receipt','type'=>'gateway','enabled'=>true]);
    MoneyReceiptGateway::$outcome='pending';MoneyReceiptGateway::$lost=false;
    // Another customer's credit must not move.
    $stranger=User::create(['first_name'=>'Other','last_name'=>'Customer','email'=>'other-customer@example.test','password'=>'synthetic-password']);Credit::create(['user_id'=>$stranger->id,'currency_code'=>'USD','amount'=>'3.00']);
    $before=$cash($owner);$bank=200;$card=$amount-$bank;
    // The renewal is paid in full while the holding is under review, so it is never sent.
    App\Helpers\ExtensionHelper::addPayment($invoice->fresh(),null,'2.00','0.00','departure-bank-part');
    checkedWait(StoredWait::paidUnclaimed($renewal),fn()=>App\Helpers\ExtensionHelper::addPayment($invoice->fresh(),'AeStripe',PricingRule::decimal($card),'0.00','departure-card-part'),
        fn()=>MoneyReceiptGateway::$sends,'The renewal is paid and never sent');
    $preview=HoldingDeparture::preview($d->fresh(),$clock->now()->getTimestamp());
    same([null,[$invoice->id=>$card],[$invoice->id=>$bank]],[$preview['block'],$preview['card_minor']??null,$preview['credit_minor']],'The preview splits the payment by where it goes');
    $result=$confirm();
    same([MoneyOutcome::Applied,null],[$result->outcome,$result->error?->getMessage()],'Confirmation closes the paid unsent renewal');
    same([$before+$bank,300],[$cash($owner),$cash((int)$stranger->id)],"Only the bank share becomes the old owner's account credit");
    same([$card],array_column(MoneyReceiptGateway::$returns,'amount_minor'),'The card share goes back to its card once');
    $held=$d->fresh();$op=$renewal->fresh();
    same(['departed','rejected','renewal_funds_expired','cancelled'],[$held->status,$op->state,$op->safe_code,$invoice->fresh()->status],'The request closes unsent and its invoice is cancelled');
    same([['operation_id'=>(int)$op->id,'invoice_id'=>(int)$invoice->id,'outcome'=>'credited','card_minor'=>$card,'credit_minor'=>$bank]],$held->renewal_policy['departure']['invoices'],'The record names both shares');
    $email=Mail::queued(DomainNotice::class)->sole()->data['renewals'][0];
    same(['$'.PricingRule::decimal($amount),'$'.PricingRule::decimal($card),'$2.00'],[$email['amount'],$email['card'],$email['credit']],'email.left: The email names what was paid and both shares');
    $reminders=new Reminders($clock,$bindings);
    $reminders->remind((int)$d->id);same([],$creditMails(),'The credit the departure email named gets no second email');
    $refunds=new Refunds($clock);$refunds->creditRejected((int)$op->id);
    same([$before+$bank,1],[$cash($owner),MoneyReceiptGateway::$sends],'A pending card return adds no credit and no second return');
    // The card refund fails before it was sent: the same share becomes account credit once.
    $key=array_key_first(MoneyReceiptGateway::$returns);MoneyReceiptGateway::$returns[$key]=[...MoneyReceiptGateway::$returns[$key],'state'=>'void','refund_id'=>null];
    $refunds->creditRejected((int)$op->id);$refunds->creditRejected((int)$op->id);
    same($before+$amount,$cash($owner),'A cancelled card return falls back to account credit once');
    $reminders->remind((int)$d->id);$reminders->remind((int)$d->id);
    same([MoneyDisplay::notice(PricingRule::decimal($card))],$creditMails(),'The card share credited later gets its own email once');
    same(true,InvoiceMoney::settled(InvoiceMoney::project((int)$invoice->id)),'Nothing is left on the closed invoice');
};

// Departure never converts a card return: any reservation at the gateway blocks it.
$cases['card-reservation']=static function()use($fixed):void {extract($fixed);
    $pin();
    $card=Gateway::create(['extension'=>'AeStripe','name'=>'Synthetic card receipt','type'=>'gateway','enabled'=>true]);
    App\Helpers\ExtensionHelper::addPayment($invoice->fresh(),'AeStripe',$renewal->amount,'0.00','departure-local-return');
    MoneyReceiptGateway::$outcome='pending';MoneyReceiptGateway::$lost=false;$gateway=new MoneyReceiptGateway;$prepared=['departure-local-return'=>StripeGateway::checked($card)];
    $closed=MoneyDecisions::run(new MoneyRequest($d->fresh()),function(array $l)use($renewal,$clock,$prepared):bool{
        $op=$l['operations']->firstWhere('id',$renewal->id);
        FundsWaits::closeRenewal($op,$l,$clock->now(),$l['transactions']->where('invoice_id',$op->invoice_id)->pluck('id')->all());
        $money=InvoiceMoney::load($l,(int)$op->invoice_id);
        return ReceiptReturns::reserve($op,$l,RefundPayment::requireCurrent($op,$l),$money,$prepared);
    },static fn(\Closure $work)=>$gateway->withReceiptScope($owner,$work));
    same(MoneyOutcome::Applied,$closed->outcome,'The closed renewal has a reserved card return: '.($closed->error?->getMessage()??''));
    $op=$renewal->fresh();$before=$cash($owner);$minor=PricingRule::minor($op->amount);
    same([0,$minor],[InvoiceMoney::held(InvoiceMoney::project((int)$invoice->id)),\Paymenter\Extensions\Servers\Domains\Money\Returns\ReturnOutcome::of($op)->pending()],'The reservation has no unreserved pool');
    same(HoldingDeparture::RETURN_SENDING,HoldingDeparture::preview($d->fresh(),$clock->now()->getTimestamp())['block']['line'],'A reserved card return blocks preview');
    $blocked=$confirm();same([MoneyOutcome::Failed,$before,1],[$blocked->outcome,$cash($owner),MoneyReceiptGateway::$sends],'A reserved card return cannot be converted and only the gateway returns it');
};

// A closed renewal with free money returns it as credit inside the departure decision.
$cases['closed-credit']=static function()use($fixed):void {extract($fixed);
    $pin();
    $before=$cash($owner);
    // The renewal was paid, then the funds closure closed it unsent; the refund sweep has not credited the money yet.
    App\Helpers\ExtensionHelper::addPayment($invoice->fresh(),null,$renewal->amount,'0.00','departure-closed-paid');
    DB::transaction(function()use($d,$renewal,$clock):void{
        $l=HoldingLocks::take($d->fresh());$op=$l['operations']->firstWhere('id',$renewal->id);
        FundsWaits::closeRenewal($op,$l,$clock->now(),$l['transactions']->where('invoice_id',$op->invoice_id)->where('status',InvoiceTransactionStatus::Succeeded)->pluck('id')->map(fn($id)=>(int)$id)->values()->all());
    });
    same(['rejected',FundsWaits::RENEWAL_CLOSED,'cancelled',$before],[$renewal->fresh()->state,$renewal->fresh()->safe_code,$invoice->fresh()->status,$cash($owner)],'The renewal is closed unsent with its money still on the invoice');
    $preview=HoldingDeparture::preview($d->fresh(),$clock->now()->getTimestamp());
    same(null,$preview['block'],'A closed renewal with free money does not block confirmation');
    same([(int)$renewal->id],$preview['credit'],'The preview returns the closed renewal money as credit');
    $result=$confirm();
    same([MoneyOutcome::Applied,null],[$result->outcome,$result->error?->getMessage()],'Confirmation credits the closed renewal');
    same($before+$amount,$cash($owner),"The free money returns once as the old owner's account credit");
    $held=$d->fresh();
    same(['departed',$amount],[$held->status,$held->renewal_policy['departure']['credit_minor']],'The frozen record carries the new credit');
    same([['operation_id'=>(int)$renewal->id,'invoice_id'=>(int)$invoice->id,'outcome'=>'credited','card_minor'=>0,'credit_minor'=>$amount]],$held->renewal_policy['departure']['invoices'],'The record names the credited invoice');
    same(true,InvoiceMoney::settled(InvoiceMoney::project((int)$invoice->id)),'Nothing is left on the closed invoice');
};

// No departure email names the credit, because it can't be built or only the in-app notice is on, so the refund email tells it.
foreach(['email-broken'=>['body'=>'{{ departure_email_missing_helper() }}'],'app-only'=>['mail_enabled'=>'never','in_app_enabled'=>'force']] as $case=>$template){
$cases[$case]=static function()use($fixed,$fixture,$creditMails,$case,$template):void {extract($fixed);
    $pin();
    require __DIR__.'/Support/reminder-mail.php';restore_exception_handler();
    App\Models\NotificationTemplate::where('key','domains_domain_departed')->update($template);
    checkedWait(StoredWait::paidUnclaimed($renewal),fn()=>App\Helpers\ExtensionHelper::addPayment($invoice->fresh(),null,$renewal->amount,'0.00','departure-'.$case),
        fn()=>$cash($owner),'The renewal is paid and never sent: '.$case);
    same(MoneyOutcome::Applied,$confirm()->outcome,'Confirmation credits the renewal without its email: '.$case);
    (new Reminders($clock,$bindings))->remind((int)$d->id);
    same([MoneyDisplay::notice($renewal->amount)],$creditMails(),'The refund email tells the customer about the credit: '.$case);
};
}

// A late card receipt on a departed holding goes back to the old owner's card and never touches the new holding.
$cases['late-card']=static function()use($fixed):void {extract($fixed);
    $pin();
    Gateway::create(['extension'=>'AeStripe','name'=>'Synthetic card receipt','type'=>'gateway','enabled'=>true]);MoneyReceiptGateway::$lost=false;
    $result=$confirm();
    same([MoneyOutcome::Applied,'cancelled'],[$result->outcome,$invoice->fresh()->status],'The departure closes the unpaid renewal invoice');
    $departed=$d->fresh()->getAttributes();
    // Another customer now holds the same name on a new row.
    $stranger=User::create(['first_name'=>'New','last_name'=>'Holder','email'=>'new-holder@example.test','password'=>'synthetic-password']);
    Credit::create(['user_id'=>$stranger->id,'currency_code'=>'USD','amount'=>'2.00']);
    $old=$d->service;
    $service=Service::withoutEvents(fn()=>Service::create(['user_id'=>$stranger->id,'order_id'=>$old->order_id,'product_id'=>$old->product_id,'plan_id'=>$old->plan_id,'status'=>'active','quantity'=>1,'price'=>$old->price,'currency_code'=>'USD']));
    $row=DB::table('domains_domains')->where('id',$d->id)->first();$row=(array)$row;unset($row['id']);
    $newId=(int)DB::table('domains_domains')->insertGetId([...$row,'user_id'=>$stranger->id,'service_id'=>$service->id,'reservation_name'=>$d->domain,'status'=>'active','renewal_policy'=>null]);
    $newRow=(array)DB::table('domains_domains')->where('id',$newId)->first();
    $before=$cash($owner);
    // A stale pay form pays the old cancelled renewal invoice after the departure.
    App\Helpers\ExtensionHelper::addPayment($invoice->fresh(),'AeStripe',$renewal->amount,'0.00','departed-late-receipt');
    same(1,InvoiceTransaction::where('invoice_id',$invoice->id)->where('transaction_id','departed-late-receipt')->count(),'The late receipt is kept on the old invoice');
    $refunds=new Refunds($clock);$refunds->creditRejected((int)$renewal->id);$refunds->creditRejected((int)$renewal->id);
    same([$before,1,[$amount]],[$cash($owner),MoneyReceiptGateway::$sends,array_column(MoneyReceiptGateway::$returns,'amount_minor')],"The late receipt goes back once to the old owner's card");
    same(['refunded',$amount,0],ReceiptReturns::status($renewal->fresh()),'The old request shows the refund');
    same(200,$cash((int)$stranger->id),"The new holder's credit is unchanged");
    same($newRow,(array)DB::table('domains_domains')->where('id',$newId)->first(),'The new holding is untouched');
    same(0,DB::table('domains_operations')->where('domain_id',$newId)->count(),'The new holding gets no renewal or refund work');
    $held=$d->fresh();
    same(['departed',null,true,'cancelled'],[$held->status,$held->reservation_name,DepartureProof::verified($held),$held->service->status],'The departed row restores no name, service or renewal');
    same(['rejected','renewal_cancelled_unpaid'],[$renewal->fresh()->state,$renewal->fresh()->safe_code],'The closed renewal stays closed');
    same($departed['renewal_policy'],$held->getAttributes()['renewal_policy'],'The frozen record is unchanged');
};

// A receipt after departure is recorded and returned once as account credit.
$cases['receipt-status']=static function()use($fixed):void {extract($fixed);
    $pin();
    $result=$confirm();
    same(MoneyOutcome::Applied,$result->outcome,'The renewal invoice was cancelled by departure');
    app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,$clock);
    $before=$cash($owner);
    // A late receipt on the departed holding is recorded. Departure closed the renewal before it, so the return sweep credits
    // it to the owner once, on the native late path.
    App\Helpers\ExtensionHelper::addPayment($invoice->fresh(),null,'1.20','0.00','departed-after-confirm');
    same(['succeeded','cancelled'],[$invoice->transactions()->sole()->status->value,$invoice->fresh()->status],'The departed receipt is recorded and the partly paid invoice stays cancelled');
    (new Refunds($clock))->creditRejected((int)$renewal->id);
    same($before+120,$cash($owner),'The departed receipt returns to the owner once');
    (new Refunds($clock))->creditRejected((int)$renewal->id);
    same($before+120,$cash($owner),'A second pass credits nothing more');
    same(['departed',null,true],[$d->fresh()->status,$d->fresh()->reservation_name,DepartureProof::verified($d->fresh())],'Receipt admission restores no holding authority');
};

// The email asks for DNS at the new provider only when the domain has one.
foreach(['other_registrar'=>'registrar','deleted'=>null] as $reason=>$dns){
$cases['dns-'.$reason]=static function()use($fixed,$fixture,$reason,$dns):void {extract($fixed);
    $pin();
    require __DIR__.'/Support/reminder-mail.php';restore_exception_handler();
    $p=$d->fresh()->observation;$hosts=['dns1.name-services.com','dns2.name-services.com'];
    if(isset($p['sections']['nameservers'])){$p['sections']['nameservers']['facts']['nameservers']=$hosts;}else{$p['nameservers']['nameservers']=$hosts;}
    $d->fresh()->forceFill(['observation'=>$p])->saveQuietly();
    same(MoneyOutcome::Applied,$confirm($reason)->outcome,'Confirmation applies: '.$reason);
    same(['registrar',$dns],[$d->fresh()->renewal_policy['departure']['dns_case'],Mail::queued(DomainNotice::class)->sole()->data['dns']],'The DNS advice follows the reason: '.$reason);
};
}
// An expired review has no authority to cancel the customer's payment.
$cases['expired-review']=static function()use($fixed,$staff):void {extract($fixed);
    $pin();
    Gateway::create(['extension'=>'AeStripe','name'=>'Synthetic open payment','type'=>'gateway','enabled'=>true]);
    $ticket=StaffHoldingReview::ticket((int)$staff->id,(int)$d->id,HoldingDeparture::ACTION,StaffHoldingReview::stamp(HoldingLocks::take($d->fresh(),advisory:true)),$clock);
    $clock->instant=$clock->now()->modify('+16 minutes');
    MoneyReceiptGateway::$openPayments=[(int)$invoice->id=>'cancellable'];MoneyReceiptGateway::$cancelledInvoices=[];
    $result=(new HoldingDeparture($clock))->confirm($staff,(int)$d->id,$ticket,'other_registrar','Checked the registrar account.');
    same(MoneyOutcome::Failed,$result->outcome,'Expired confirmation refuses');
    same([[],[(int)$invoice->id=>'cancellable'],'pending'],[MoneyReceiptGateway::$cancelledInvoices,MoneyReceiptGateway::$openPayments,$invoice->fresh()->status],'A refused review cancels nothing');
};
// AE can hold a payment with no native row yet: confirmation waits until AE cancels it, then closes the unpaid renewal.
$cases['open-payment']=static function()use($fixed):void {extract($fixed);
    $pin();
    Gateway::create(['extension'=>'AeStripe','name'=>'Synthetic open payment','type'=>'gateway','enabled'=>true]);
    MoneyReceiptGateway::$openPayments=[(int)$invoice->id=>'kept'];MoneyReceiptGateway::$cancelledInvoices=[];MoneyReceiptGateway::$openChecks=[];
    $seen=static fn()=>serialize([$renewal->fresh()->getRawOriginal(),$invoice->fresh()->status,$d->fresh()->status]);$before=$seen();
    $result=$confirm();
    same([MoneyOutcome::Failed,HoldingDeparture::PAYMENT_PROCESSING,$before],[$result->outcome,$result->error?->block['line']??null,$seen()],'An open AE payment blocks confirmation and changes nothing');
    MoneyReceiptGateway::$openPayments[(int)$invoice->id]='cancellable';
    same(MoneyOutcome::Applied,$confirm()->outcome,'Once AE cancels it the departure confirms');
    same(['cancelled','rejected','departed'],[$invoice->fresh()->status,$renewal->fresh()->state,$d->fresh()->status],'The unpaid renewal closes with the departure');
    same([[(int)$invoice->id,(int)$invoice->id],array_fill(0,4,[(int)$invoice->id,1,$owner])],[MoneyReceiptGateway::$cancelledInvoices,MoneyReceiptGateway::$openChecks],
        'AE cancels only the closing invoice outside the decision, and the decision rechecks it under the owner scope');
    MoneyReceiptGateway::$openPayments=[];
};
// A departure can close a pending invoice and credit an older unsent renewal in one decision.
$cases['batch-open-payment']=static function()use($fixed):void {extract($fixed);
    $pin();
    // Retain an older paid-unsent obligation, as in the closed-credit case, alongside the pending renewal.
    $older=$invoice->replicate(['number']);$older->send_create_email=false;$older->save();
    $line=$invoice->items()->sole()->replicate();$line->invoice_id=$older->id;$line->save();
    $row=$renewal->getRawOriginal();unset($row['id']);
    $id=DB::table('domains_operations')->insertGetId([...$row,'invoice_id'=>$older->id,'invoice_item_id'=>$line->id,'operation_key'=>$renewal->operation_key.':replacement:1']);
    // Both commands started while their invoices were still payable; retain them across the legacy close.
    MoneyReceiptGateway::$openPayments=[(int)$invoice->id=>'kept',(int)$older->id=>'cancellable'];
    App\Helpers\ExtensionHelper::addPayment($older,null,$renewal->amount,'0.00','departure-older-paid');
    DB::transaction(function()use($d,$id,$clock):void{
        $l=HoldingLocks::take($d->fresh());$op=$l['operations']->firstWhere('id',$id);
        FundsWaits::closeRenewal($op,$l,$clock->now(),$l['transactions']->where('invoice_id',$op->invoice_id)->pluck('id')->all());
    });
    // Legacy closure retained an open payment from before the offline receipt (pre-clearance history).
    Gateway::create(['extension'=>'AeStripe','name'=>'Synthetic open payment','type'=>'gateway','enabled'=>true]);
    MoneyReceiptGateway::$cancelledInvoices=[];
    $before=$cash($owner);$result=$confirm();
    same([MoneyOutcome::Failed,HoldingDeparture::PAYMENT_PROCESSING],[$result->outcome,$result->error?->block['line']??null],'One remaining payment blocks the whole departure');
    same([(int)$invoice->id,(int)$older->id],MoneyReceiptGateway::$cancelledInvoices,'All open invoices in the locked close and credit set are cancelled');
    StoredWait::unpaid($renewal,'pending')->check('Neither renewal closes or credits before full clearance');same(['pending',$before],[$invoice->fresh()->status,$cash($owner)],'Neither renewal closes or credits before full clearance');
    MoneyReceiptGateway::$openPayments[(int)$invoice->id]='cancellable';
    same(MoneyOutcome::Applied,$confirm()->outcome,'The entire departure replays once the remaining payment clears');
    same(['cancelled','rejected',$before+$amount],[$invoice->fresh()->status,$renewal->fresh()->state,$cash($owner)],'Both debts settle in the replayed departure');
};
// A paid renewal refunded outside Domains departs with a zero credit and its email.
$cases['zero-credit']=static function()use($fixed,$fixture,$staff):void {extract($fixed);
    $pin();
    // The mail shell and fakes belong to this case only; the reset restores the container, config and schema after it.
    require __DIR__.'/Support/reminder-mail.php';
    // Keep the prepared exception handler: the mail shell's own handler is for whole files, not one case.
    restore_exception_handler();
    $before=$cash($owner);
    // The renewal was paid while under review, then the payment was refunded in full outside Domains: nothing is left to credit.
    App\Helpers\ExtensionHelper::addPayment($invoice->fresh(),null,$renewal->amount,'0.00','departure-zero-paid');
    DB::table('invoice_transactions')->insert(['invoice_id'=>$invoice->id,'amount'=>'-'.$renewal->amount,'fee'=>'0.00','transaction_id'=>'departure-zero-refund',
        'status'=>InvoiceTransactionStatus::Succeeded->value,'created_at'=>now(),'updated_at'=>now()]);
    $preview=HoldingDeparture::preview($d->fresh(),$clock->now()->getTimestamp());
    same([null,[(int)$renewal->id],[(int)$invoice->id=>0]],[$preview['block'],$preview['credit'],$preview['credit_minor']??null],'A refunded paid renewal closes with a zero credit');
    $result=$confirm();
    same([MoneyOutcome::Applied,null],[$result->outcome,$result->error?->getMessage()],'A zero-credit departure confirms');
    $held=$d->fresh();
    same(['departed',0,$before],[$held->status,$held->renewal_policy['departure']['credit_minor'],$cash($owner)],'No account credit is added');
    same([['operation_id'=>(int)$renewal->id,'invoice_id'=>(int)$invoice->id,'outcome'=>'credited','card_minor'=>0,'credit_minor'=>0]],$held->renewal_policy['departure']['invoices'],'The record names the zero credit');
    same(1,count(array_filter($held->renewal_policy['staff_holdings'],fn($h)=>($h['action']??null)===HoldingDeparture::ACTION)),'The departure is recorded once');
    same(true,InvoiceMoney::settled(InvoiceMoney::project((int)$invoice->id)),'Nothing is left on the closed invoice');
    same(0,DB::table('domains_obligation_alerts')->where('domain_id',$d->id)->where('code','template_failed')->count(),'The email data builds');
    same(1,Mail::queued(DomainNotice::class)->count(),'The departure email is sent once');
    $mail=Mail::queued(DomainNotice::class)->first();
    same([true,false],[$mail->hasTo(User::findOrFail($owner)->email),$mail->hasTo($staff->email)],'The departure email goes to the owner, not the staff member who confirmed');
    same([['invoice'=>(string)($invoice->fresh()->number??$invoice->id),'credited'=>true,'amount'=>'$0.00','card'=>null,'credit'=>null]],array_map(static fn($row)=>array_diff_key($row,['name'=>1]),$mail->data['renewals']),'The email data holds the zero credit');
    expect(!str_contains($mail->render(),'$0.00'),'The email says nothing about a payment that already went back');
    same([],domainHistory($held,kind:'refund'),'History has no entry for a credit that was not made');
};
// Building the email data fails: the departure still commits once and closes its review, and staff get the email alert.
// The template, subject, disabled mail and delivery log failures run nightly in departure-email-failure-test.php.
$cases['email-data-failure']=static function()use($fixed):void {extract($fixed);
    $pin();
    URL::formatHostUsing(static fn()=>throw new RuntimeException('Email data unavailable.'));
    try{$result=$confirm();}finally{URL::formatHostUsing(static fn(string $root)=>$root);}
    $held=$d->fresh();
    same([MoneyOutcome::Applied,null,'departed'],[$result->outcome,$result->error?->getMessage(),$held->status],'The email failure does not block the departure');
    same(1,count(array_filter($held->renewal_policy['staff_holdings'],fn($h)=>($h['action']??null)===HoldingDeparture::ACTION)),'The departure is recorded once');
    expect(isset($held->renewal_policy['departure']['confirmed_at']),'The frozen departure record is saved');
    $open=static fn(string $code)=>DB::table('domains_obligation_alerts')->where('domain_id',$d->id)->where('code',$code)->whereNull('resolved_at')->count();
    same([0,1],[$open(RenewalOwnership::REVIEW),$open('template_failed')],'The departure review closes and staff get one email alert');
};
nativeFixtureCases($cases,compact('clock','observation','state','observer','billing','d','user','invoice','renewal','staff'));
echo "Departure credit actions keep the staff decision, refund sweep and each payment history.\n";
$nativeSuccessful=true;
