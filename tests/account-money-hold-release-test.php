<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/operation-fixture.php';
require __DIR__.'/Support/staff-panel.php';
require __DIR__.'/Support/money-receipt.php';
use App\Models\{Audit,Gateway,Invoice,User};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Admin\CustomerPage\CustomerAccountHold;
use Paymenter\Extensions\Servers\Domains\Admin\Support\AccountMoneyHoldActions;
use Paymenter\Extensions\Servers\Domains\Services\{AccountMoneyHolds,HoldingDeparture,InvoiceMoney,StaffOperationReview};
class LostHoldGateway extends MoneyReceiptGateway {
    public static array $accountRows=[];
    public function accountDisputes(User $user):array {return self::$accountRows[(int)$user->id]??[];}
}
class_alias(LostHoldGateway::class,'Paymenter\Extensions\Gateways\AeStripe\AeStripe');
$op=$new('dispute-hold-placeholder.com');
Gateway::create(['extension'=>'AeStripe','name'=>'Synthetic Stripe','type'=>'gateway','enabled'=>true]);
$invoice=Invoice::findOrFail($op->invoice_id);
$bill=Invoice::create(['user_id'=>$user->id,'currency_code'=>'USD','status'=>'pending','due_at'=>now()]);
$row=['invoice_id'=>(int)$invoice->id,'dispute'=>'stripe:dispute:synthetic_hold','amount_minor'=>100,'state'=>'lost','bill_invoice_id'=>(int)$bill->id];
LostHoldGateway::$accountRows[$user->id]=[$row];
expect(InvoiceMoney::ownerHeld((int)$user->id),'Live loss holds the account before a recovery scan');
same(HoldingDeparture::OWNER_HOLD,HoldingDeparture::preview($op->domain,$clock->now()->getTimestamp())['block']['line'],'Transfer out is blocked by the account hold');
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
staffPanel();CustomerAccountHold::boot();
$customerPage=fn($actor,int $customer)=>Livewire\Livewire::actingAs($actor)->test(App\Admin\Resources\UserResource\Pages\EditUser::class,['record'=>$customer])->assertSuccessful()->html();
$holdEntry=function(string $html):?DOMElement {$dom=new DOMDocument;@$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);
    return (new DOMXPath($dom))->query('//*[@id="'.AccountMoneyHoldActions::ANCHOR.'"]')->item(0);};
$shown=$holdEntry($customerPage($staff,$other->id));
expect($shown!==null&&str_contains($shown->textContent,(string)($otherBill->number?:$otherBill->id)),'Staff see the unpaid bill on the owner page');
same(null,$holdEntry($customerPage($staff,$user->id)),'The released account shows no hold');
$usersOnly=staffUser(['admin.users.viewAny','admin.users.view','admin.users.update']);
same(null,$holdEntry($customerPage($usersOnly,$other->id)),'Staff without domain access see no hold');
$line=Livewire\Livewire::actingAs($staff)->test(CustomerAccountHold::class,['customer'=>$other->id]);
$line->callAction('release_money_hold_'.$key)->assertHasNoActionErrors();
expect(!InvoiceMoney::ownerHeld((int)$other->id),'Release on the owner page works without a domain');
same(null,$holdEntry($customerPage($staff,$other->id)),'Released hold no longer appears on the owner page');
$nativeSuccessful=true;
