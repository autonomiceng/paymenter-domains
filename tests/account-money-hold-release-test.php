<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/operation-fixture.php';
require __DIR__.'/Support/staff-panel.php';
require __DIR__.'/Support/money-receipt.php';
use App\Models\{Audit,Gateway,Invoice,InvoiceTransaction,Setting,User};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Admin\CustomerPage\CustomerAccountHold;
use Paymenter\Extensions\Servers\Domains\Admin\Actions\AccountMoneyHoldActions;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney;
use Paymenter\Extensions\Servers\Domains\Money\Returns\AccountMoneyHolds;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ViewOperation;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{RequestFacts, StaffOperationReview};
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview;
use Paymenter\Extensions\Servers\Domains\Holding\Retention\HoldingDeparture;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperations;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\NewAccountLimits;
class LostHoldGateway extends MoneyReceiptGateway {
    public static array $accountRows=[];
    public static array $heldServices=[];
    public static int $reads=0;
    public function accountDisputes(User $user):array {self::$reads++;return self::$accountRows[(int)$user->id]??[];}
    public static bool $hostingUnread=false;
    public function heldServiceIds(User $user):array {if(self::$hostingUnread){throw new RuntimeException('Synthetic hosting read failure');}return self::$heldServices[(int)$user->id]??[];}
}
class ListedHoldGateway extends LostHoldGateway {
    public static bool $unread=false;
    public static ?int $missing=null;
    public function accountDisputesFor(iterable $users):array {self::$reads++;if(self::$unread){throw new RuntimeException('Synthetic list read failure');}
        return collect($users)->mapWithKeys(fn(User $user)=>[$user->id=>self::$accountRows[(int)$user->id]??[]])->except(self::$missing)->all();}
}
class_alias(ListedHoldGateway::class,'Paymenter\Extensions\Gateways\AeStripe\AeStripe');
$op=$new('dispute-hold-placeholder.com');
Gateway::create(['extension'=>'AeStripe','name'=>'Synthetic Stripe','type'=>'gateway','enabled'=>true]);
$invoice=Invoice::findOrFail($op->invoice_id);
$bill=Invoice::create(['user_id'=>$user->id,'currency_code'=>'USD','status'=>'pending','due_at'=>now()]);
$row=['invoice_id'=>(int)$invoice->id,'dispute'=>'stripe:dispute:synthetic_hold','amount_minor'=>100,'state'=>'lost','bill_invoice_id'=>(int)$bill->id];
LostHoldGateway::$accountRows[$user->id]=[$row];
expect(InvoiceMoney::ownerHeld((int)$user->id),'Live loss holds the account before a recovery scan');
same(HoldingDeparture::OWNER_HOLD,HoldingDeparture::preview($op->domain,$clock->now()->getTimestamp())['block']['line'],'The account hold blocks the payout when a domain leaves');
$staff=staffUser(['admin.domains.view']);
$key=hash('sha256',$row['dispute']);
commerceReject(fn()=>AccountMoneyHolds::release($staff,(int)$user->id,$key));
expect(InvoiceMoney::ownerHeld((int)$user->id),'Unauthorized release retains the account hold');
same(0,Audit::where('event','account_money_hold_released')->count(),'Unauthorized release leaves no Audit');
$staff->role->update(['permissions'=>['admin.domains.view','admin.domains.manage',StaffOperationReview::permission('release'),'admin.invoices.update','admin.users.viewAny','admin.users.view','admin.users.update']]);
$second=[...$row,'dispute'=>'stripe:dispute:synthetic_second','state'=>'open','bill_invoice_id'=>null];
LostHoldGateway::$accountRows[$user->id]=[[...$row,'state'=>'open','bill_invoice_id'=>null],$second];
$before=$nativeMoney();
AccountMoneyHolds::release($staff,(int)$user->id,$key);
same([$second],AccountMoneyHolds::open($user),'Release affects only one dispute');
$audit=Audit::where('event','account_money_hold_released')->sole();
same([(new Invoice)->getMorphClass(),(int)$invoice->id,(int)$staff->id],[$audit->auditable_type,(int)$audit->auditable_id,(int)$audit->user_id],'Native Audit identifies original invoice and actor');
same($before,$nativeMoney(),'Release changes no financial rows');
commerceReject(fn()=>AccountMoneyHolds::release($staff,(int)$user->id,$key));
same(1,Audit::where('event','account_money_hold_released')->count(),'Repeated release writes no second Audit');
LostHoldGateway::$accountRows[$user->id]=[$row];
expect(!InvoiceMoney::ownerHeld((int)$user->id),'Later lost observation does not reinstate a released hold');
DB::table('domains_obligation_alerts')->insert(['alert_key'=>hash('sha256','legacy_hold'),'domain_id'=>$op->domain_id,'generation'=>1,
    'operation_id'=>$op->id,'code'=>'account_money_hold','first_seen'=>1,'last_seen'=>1]);
expect(!InvoiceMoney::ownerHeld((int)$user->id),'Legacy alert does not reinstate a live account hold');
// A hosting-only account can have its own hold released, and the staff page names its bill.
$other=commerceUser();$original=Invoice::create(['user_id'=>$other->id,'currency_code'=>'USD','status'=>'paid','due_at'=>now()]);
$otherBill=Invoice::create(['user_id'=>$other->id,'currency_code'=>'USD','status'=>'pending','due_at'=>now()]);
LostHoldGateway::$accountRows[$other->id]=[[...$row,'invoice_id'=>(int)$original->id,'bill_invoice_id'=>(int)$otherBill->id]];
same(true,InvoiceMoney::ownerHeld((int)$other->id),'Release is per account even for the same synthetic dispute key');
// A list asks for all its customers' disputes at once. A customer missing from the answer, or all when the read fails, is asked alone.
foreach(['in one read'=>[false,null,1],'with one customer missing'=>[false,(int)$other->id,2],'one by one'=>[true,null,3]] as $how=>[ListedHoldGateway::$unread,ListedHoldGateway::$missing,$expected]){
    LostHoldGateway::$reads=0;$list=InvoiceMoney::projectBatch(Invoice::whereIn('id',[$invoice->id,$bill->id,$original->id,$otherBill->id])->get(),[],[]);
    same([[false,false,true,true],$expected],[array_map(fn($i)=>$list[$i->id]['ownerHold']??null,[$invoice,$bill,$original,$otherBill]),LostHoldGateway::$reads],'Each invoice carries its own customer\'s hold, read '.$how);
}
ListedHoldGateway::$unread=false;
staffPanel();CustomerAccountHold::boot();
$customerPage=fn($actor,int $customer)=>Livewire\Livewire::actingAs($actor)->test(App\Admin\Resources\UserResource\Pages\EditUser::class,['record'=>$customer])->assertSuccessful()->html();
$holdEntry=function(string $html):?DOMElement {$dom=new DOMDocument;@$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);
    return (new DOMXPath($dom))->query('//*[@id="'.AccountMoneyHoldActions::ANCHOR.'"]')->item(0);};
// One box per loss: the hold names the lost payment, then its bill with the bill's state and a link to it.
$box=function(string $html,string $dispute):array {$dom=new DOMDocument;@$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);$x=new DOMXPath($dom);
    $bill=$x->query('//*[contains(@id,"row-hold-bill-'.hash('sha256',$dispute).'")]')->item(0);
    return [trim((string)$x->query('//*[@id="'.AccountMoneyHoldActions::ANCHOR.'"]')->item(0)?->textContent),$bill?preg_replace('/\s+/',' ',$bill->textContent):null,
        $bill?array_map(fn($a)=>$a->getAttribute('href'),iterator_to_array($x->query('.//a[@href]',$bill))):[]];};
$named=fn(Invoice $i)=>AccountMoneyHolds::invoiceName((int)$i->id);
[$notice,$billRow,$links]=$box($customerPage($staff,$other->id),$row['dispute']);
expect(substr_count($notice,$named($original))===1&&!str_contains($notice,$named($otherBill)),'The owner page hold names the lost payment once');
expect($billRow!==null&&str_contains($billRow,'Unpaid')&&str_contains($billRow,$named($otherBill)),'The owner page hold names the bill with its state');
expect(array_filter($links,fn($h)=>str_contains($h,'/invoices/'.$otherBill->id))!==[],'The owner page hold links the bill');
// The box names the hosting this hold suspends, and only that hosting, with a link staff can follow.
$plan=commerceHosting();[$heldPlan,$running]=array_map(fn()=>App\Models\Service::create(['user_id'=>$other->id,'product_id'=>$plan->id,'plan_id'=>$plan->plans()->sole()->id,'status'=>'suspended','quantity'=>1,'price'=>'5.00','currency_code'=>'USD']),[1,2]);
$loss=LostHoldGateway::$accountRows[$other->id][0];
same(null,AccountMoneyHolds::suspensionBill($other,$loss),'No hosting is suspended, so no bill is named for it');
LostHoldGateway::$heldServices[$other->id]=[(int)$heldPlan->id];
same((int)$otherBill->id,AccountMoneyHolds::suspensionBill($other,$loss),'Suspended hosting names the bill that ends it');
LostHoldGateway::$accountRows[$other->id]=[$loss,$second];
same(null,AccountMoneyHolds::suspensionBill($other,$loss),'A second open dispute can keep hosting suspended, so no bill is named');
LostHoldGateway::$accountRows[$other->id]=[$loss];
$heldPlan->properties()->create(['name'=>'Domain','key'=>'domain','value'=>'plan-placeholder.com']);$heldPlan->refresh();
$heldName=$heldPlan->product->name.' (plan-placeholder.com)';
$staff->role->update(['permissions'=>[...$staff->role->permissions,'admin.services.viewAny','admin.services.update']]);
$suspended=function($actor)use($customerPage,$other):array {$dom=new DOMDocument;@$dom->loadHTML('<?xml encoding="utf-8"?>'.$customerPage($actor,$other->id));$x=new DOMXPath($dom);
    return array_map(fn($r)=>[trim((string)$x->query('.//*[contains(@class,"domains-panel-row-v")]',$r)->item(0)?->textContent),$x->query('.//a[@href]',$r)->length],
        iterator_to_array($x->query('//*[@data-domains-row and contains(@id,"row-hold-service-")]')));};
same([[$heldName,1]],$suspended($staff->fresh()),'The hold names each hosting plan it suspends and links it');
$noServices=staffUser(['admin.domains.view','admin.users.viewAny','admin.users.view','admin.users.update']);
same([[$heldName,0]],$suspended($noServices),'Staff who cannot edit services read the name without a link');
LostHoldGateway::$hostingUnread=true;[$notice,$billRow]=$box($customerPage($staff->fresh(),$other->id),$row['dispute']);
expect($notice!==''&&$billRow!==null,'An unreadable hosting list hides neither the hold nor its bill');LostHoldGateway::$hostingUnread=false;
LostHoldGateway::$accountRows[$user->id]=[[...$row,'dispute'=>'stripe:dispute:synthetic_domain']];
[$notice,$billRow,$links]=$box(Livewire\Livewire::actingAs($staff)->test(Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain::class,['record'=>$op->domain_id])->assertSuccessful()->html(),'stripe:dispute:synthetic_domain');
expect(str_contains($notice,$named($invoice))&&$billRow!==null&&str_contains($billRow,'billed again on '.$named($bill))
    &&array_filter($links,fn($h)=>str_contains($h,'/invoices/'.$bill->id))!==[],'The domain page shows the same one box with the bill and its link');
LostHoldGateway::$accountRows[$user->id]=[$row];
same(null,$holdEntry($customerPage($staff,$user->id)),'The released account shows no hold');
$usersOnly=staffUser(['admin.users.viewAny','admin.users.view','admin.users.update']);
same(null,$holdEntry($customerPage($usersOnly,$other->id)),'Staff without domain access see no hold');
$line=Livewire\Livewire::actingAs($staff)->test(CustomerAccountHold::class,['customer'=>$other->id]);
$line->callAction('release_money_hold_'.$key)->assertHasNoActionErrors();
expect(!InvoiceMoney::ownerHeld((int)$other->id),'Release on the owner page works without a domain');
same(null,$holdEntry($customerPage($staff,$other->id)),'Released hold no longer appears on the owner page');
// Staff create an order from the admin page. Their own cart has no part in it; the customer's hold still refuses it, with its reason.
$creator=staffUser(['admin.domains.view','admin.orders.viewAny','admin.orders.view','admin.orders.create']);
$ownCart=commerceCart($creator);
$create=function(App\Models\Product $item)use($creator,$ownCart,$other):array {
    Illuminate\Support\Once::flush();fixtureNotifications();$orders=App\Models\Order::count();
    Livewire\Livewire::actingAs($creator)->withCookies(['cart'=>$ownCart->ulid])->test(App\Admin\Resources\OrderResource\Pages\CreateOrder::class)
        ->fillForm(['user_id'=>$other->id,'currency_code'=>'USD','services'=>[['user_id'=>$other->id,'currency_code'=>'USD','product_id'=>$item->id,'plan_id'=>$item->plans()->firstOrFail()->id,'quantity'=>1,'price'=>'5.00']]])
        ->call('create')->assertHasNoFormErrors();
    return [App\Models\Order::count()-$orders,collect(fixtureNotifications())->where('status','danger')->pluck('body')->implode(' ')];
};
same([1,''],$create($plan),'Staff create an order with an empty cart');
commerceAdd($ownCart,$product,'staff-own-cart-placeholder.com');
same([1,''],$create($plan),'Staff create an order while their own cart holds a domain');
[$created,$reason]=$create($product);
expect($created===0&&$reason!=='','A domain product in a staff order is refused with a reason');
LostHoldGateway::$accountRows[$other->id]=[[...$row,'dispute'=>'stripe:dispute:synthetic_staff_order','invoice_id'=>(int)$original->id]];
[$created,$reason]=$create($plan);
expect($created===0&&str_contains($reason,$named($original)),'An account hold refuses the staff order and names the payment');
expect(!str_contains($reason,'<a '),'Staff who cannot open the customer get no link');
$grant=function(string ...$rights)use($creator):void{$creator->role->update(['permissions'=>[...$creator->role->permissions,...$rights]]);$creator->refresh();};
$grant('admin.users.update');
[,$reason]=$create($plan);
expect(!str_contains($reason,'<a '),'The customer page also needs the right to see customers');
$grant('admin.users.viewAny','admin.users.view');
[,$reason]=$create($plan);
expect(str_contains($reason,'/users/'.$other->id.'/edit'),'Staff who can open the customer get a link to the hold');
LostHoldGateway::$accountRows[$other->id]=[];
// A released dispute does not establish payment history or approve a new paid order.
$newOrder=$new('new-account-review-placeholder.com');
$limit=Setting::create(['key'=>'domains_new_account_limits','type'=>'string','value'=>json_encode(['age_days'=>60,'limit_minor'=>100])]);
$preflight->cost='1.00';
$before=$writer->calls;
$engine->execute($newOrder->id);
same(['held','new_account_review_required',$before],[$newOrder->fresh()->state,$newOrder->fresh()->safe_code,$writer->calls],
    'A new account cannot send an over-limit order before a staff confirmation');
$held=$newOrder->fresh();
$viewer=staffUser(['admin.domains.view']);
$restricted=Livewire\Livewire::actingAs($viewer)->test(ViewOperation::class,['record'=>$held->id])
    ->assertActionHidden('release')->assertActionHidden('refund');
$notice=RequestFacts::notice($held->fresh());
$handoff=$notice['fallback']??null;
expect($handoff && $handoff!==$notice['title'],'New account confirmation gives staff without either control a handoff');
$restricted->assertSeeText($handoff)->assertDontSeeText($notice['title']);
Livewire\Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$held->id])->assertActionVisible('release')->assertSeeText($notice['title'])->assertDontSeeText($handoff);
$ticket=fn()=>StaffOperationReview::ticket($staff->id,$held->domain_id,$held->id,'release',StaffOperationReview::stamp($held->fresh(),$held->domain->fresh()),$clock);
$confirm=fn()=> (new StaffOperations($clock))->run($staff,$held->domain_id,$held->id,'release',$ticket(),'Confirm order');
LostHoldGateway::$accountRows[$user->id]=[$second];
commerceReject($confirm);
same('held',$held->fresh()->state,'Dispute hold blocks order confirmation');
LostHoldGateway::$accountRows[$user->id]=[$row];
$confirm();
$engine->execute($held->id);
same($before+1,$writer->calls,'Staff confirmation allows the original funded order to send');

// Native mixed orders share the original invoice, not the native recurring service price.
$hosting=commerceHosting();
$cart=commerceCart($user);
commerceAdd($cart,$product,'limit-hosting-placeholder.com');commerceAdd($cart,$hosting,'hosting');
commerceCheckout($user,$cart)->assertHasNoErrors();
$one=Operation::latest('id')->firstOrFail();
$minor=PricingRule::minor($one->amount);
$settingsTicket=fn()=>StaffSettingsReview::ticket($staff->id,StaffSettingsReview::ALL_ACCOUNTS,null,'new_account_limits',NewAccountLimits::stamp());
$saveLimits=fn(string $key,int $amount)=>(new StaffSettingsReview($staff->id,StaffSettingsReview::ALL_ACCOUNTS,null,'new_account_limits',$key,'Review order limits'))
    ->local(fn()=>NewAccountLimits::saveLocked(60,$amount));
commerceReject(fn()=>$saveLimits($settingsTicket(),$minor));
$staff->role->update(['permissions'=>[...$staff->role->permissions,'admin.domains.manage-policy',StaffSettingsReview::permission('new_account_limits'),StaffOperationReview::permission('refund')]]);
$key=$settingsTicket();$saveLimits($key,$minor);
same(['age_days'=>60,'limit_minor'=>$minor],NewAccountLimits::read(),'Authorized reviewed settings save both values');
commerceReject(fn()=>$saveLimits($key,1));
$pay=static function(Operation $op):void {
    $bill=Invoice::findOrFail($op->invoice_id);
    DB::table('invoices')->where('id',$bill->id)->update(['status'=>'paid']);
    InvoiceTransaction::create(['invoice_id'=>$bill->id,'amount'=>$bill->fresh()->total,'fee'=>'0.00','status'=>'succeeded']);
};
expect(PricingRule::minor(Invoice::find($one->invoice_id)->total)>$minor,'Hosting makes the invoice exceed the domain limit');
$pay($one);$engine->execute($one->id);
same($before+2,$writer->calls,'At-limit domain sends even when hosting makes the invoice larger');

fixtureTestTransfers($tlds[0]->server_id);
$cart=commerceCart($user);
commerceAdd($cart,$product,'batch-register-placeholder.com');
commerceAdd($cart,$native->product($tlds[0],'transfer'),'batch-transfer-placeholder.com');
commerceCheckout($user,$cart)->assertHasNoErrors();
$batch=Operation::where('invoice_id',Invoice::latest('id')->value('id'))->get();
$register=$batch->firstWhere('action','register');$transfer=$batch->firstWhere('action','transfer');
$total=PricingRule::minor($register->amount)+PricingRule::minor($transfer->amount);
$saveLimits($settingsTicket(),$total-1);
$pay($register);$transfers->paymentAccepted($transfer->id);
$engine->execute($register->id);
same('held',$register->fresh()->state,'Combined domain total holds the registration');
$saveLimits($settingsTicket(),$total);
$claims->reviewPaid($transfer->id);
$heldTransfer=$transfer->fresh();
same(['held',NewAccountLimits::CODE,$total,$total-1],[$heldTransfer->state,$heldTransfer->safe_code,$heldTransfer->policy['new_account_review']['total_minor'],$heldTransfer->policy['new_account_review']['limit_minor']],
    'The transfer without a code shares the original review and changing the setting does not clear it');
$request=Illuminate\Http\Request::create('/internal-transfer-input','POST',['transfer_code'=>'SyntheticOnly']);
$request->setUserResolver(static fn()=>$user);
$transfers->submitCode($request,$transfer->id);
same('held',$transfer->fresh()->state,'Saving the auth code does not confirm a held paid order');
same($before+2,$writer->calls,'Neither domain in the over-limit order was sent');
$refundKey=StaffOperationReview::ticket($staff->id,$register->domain_id,$register->id,'refund',StaffOperationReview::stamp($register->fresh(),$register->domain->fresh()),$clock);
(new StaffOperations($clock))->run($staff,$register->domain_id,$register->id,'refund',$refundKey,'Cancel reviewed order line');
same(['rejected','held',$before+2],[$register->fresh()->state,$transfer->fresh()->state,$writer->calls],'Cancelling one held line leaves its peer held and sends nothing');

$saveLimits($settingsTicket(),1);
$old=$clock->now()->modify('-61 days');
$payment=InvoiceTransaction::where('invoice_id',$invoice->id)->sole();
$age=fn()=>NewAccountLimits::established($user,60,$clock->now());
DB::table('invoice_transactions')->where('id',$payment->id)->update(['created_at'=>$old,'updated_at'=>$old]);
expect(!$age(),'Released disputed invoice does not establish account');

same('account_credit',$register->fresh()->return_to,'Cancelling the held registration returned its share as account credit');
$returnedPayment=InvoiceTransaction::where('invoice_id',$register->invoice_id)->where('amount','>',0)->sole();
DB::table('invoice_transactions')->where('id',$returnedPayment->id)->update(['created_at'=>$old,'updated_at'=>$old]);
expect(!$age(),'Old payment partially returned as account credit does not establish account');

$ordinary=$new('established-account-placeholder.com');
$payment=InvoiceTransaction::where('invoice_id',$ordinary->invoice_id)->sole();
DB::table('invoice_transactions')->where('id',$payment->id)->update(['created_at'=>$old,'updated_at'=>$old,'is_credit_transaction'=>true]);
expect(!$age(),'Old credit-funded payment does not establish account');
DB::table('invoice_transactions')->where('id',$payment->id)->update(['is_credit_transaction'=>false,'refunded_amount'=>'0.01']);
expect(!$age(),'Old partly refunded payment does not establish account');
DB::table('invoice_transactions')->where('id',$payment->id)->update(['refunded_amount'=>0,'updated_at'=>$clock->now()]);
expect(!$age(),'Recently updated payment does not establish account');
DB::table('invoice_transactions')->where('id',$payment->id)->update(['updated_at'=>$clock->now()->modify('-60 days')]);
expect(!$age(),'A payment exactly at the cutoff does not establish account');
DB::table('invoice_transactions')->where('id',$payment->id)->update(['updated_at'=>$old]);
expect($age(),'Old successful non-credit unrefunded payment establishes account');
$engine->execute($ordinary->id);
same($before+3,$writer->calls,'Established account sends above the limit');
$limit->refresh()->update(['value'=>'unreadable']);
$unknown=$new('unreadable-limit-placeholder.com');
$engine->execute($unknown->id);
same(['held',NewAccountLimits::CODE,null,$before+3],[$unknown->fresh()->state,$unknown->fresh()->safe_code,$unknown->fresh()->policy['new_account_review']['limit_minor'],$writer->calls],
    'Unreadable settings hold rather than silently allowing even an old account to send');
$unknownKey=fn()=>StaffOperationReview::ticket($staff->id,$unknown->domain_id,$unknown->id,'release',StaffOperationReview::stamp($unknown->fresh(),$unknown->domain->fresh()),$clock);
$confirmUnknown=fn()=>(new StaffOperations($clock))->run($staff,$unknown->domain_id,$unknown->id,'release',$unknownKey(),'Confirm order');
commerceReject($confirmUnknown);
$saveLimits($settingsTicket(),2000);
$confirmUnknown();
same('queued',$unknown->fresh()->state,'Repairing settings lets staff confirm the held order');
$nativeSuccessful=true;
