<?php
// Native late-renewal automatic collection and consent; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/late-renewal.php';
use App\Models\{BillingAgreement,Gateway,Invoice};
use Illuminate\Support\Facades\{Cache,Mail};
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,Environment};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\DomainBilling;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\{EnomLateRenewal,EnomTestRenewal};
// Supported payment owner; a late debt must never reach its collection command.
require __DIR__.'/Support/money-receipt.php';
class LateRenewalGateway extends MoneyReceiptGateway {
    public static int $calls=0;
    public function charge(Invoice $invoice,$amount,BillingAgreement $agreement):bool {return $this->chargeDomainsRenewal($invoice);}
    public function chargeDomainsRenewal(Invoice $invoice):bool {
        same(0,\Illuminate\Support\Facades\DB::transactionLevel(),'Collection is outside locks');self::$calls++;return false;
    }
}
class_alias(LateRenewalGateway::class,'Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe');
$gateway=Gateway::create(['name'=>'Synthetic late card','extension'=>'AeStripe','type'=>'gateway','enabled'=>true]);
$agreement=BillingAgreement::create(['user_id'=>$user->id,'gateway_id'=>$gateway->id,'name'=>'Synthetic card','external_reference'=>'synthetic-only']);
$server->settings()->updateOrCreate(['key'=>'domains_billing_enabled'],['value'=>true,'type'=>'boolean']);
[$auto,$ab]=$holder('auto');$toggle(true);$auto->service->update(['billing_agreement_id'=>$agreement->id]);$state->price='12.00';Cache::flush();
$ai=$lateBilling->invoice($auto->id);$ao=Operation::where('invoice_id',$ai->id)->sole();same(0,LateRenewalGateway::$calls,'Scheduled late invoice must not debit');same('pending',$ai->fresh()->status,'Late invoice remains payable');
$lateBilling->invoice($auto->id);same(0,LateRenewalGateway::$calls,'Scheduler rerun never debits');same(null,(new \Paymenter\Extensions\Servers\Domains\Renewal\Cycle\AutoPayAuthorization($clock))->renewalAutoPayContext($ai->id),'Overdue invoice grants no gateway retry context');
$clock->instant=new DateTimeImmutable($ao->policy['renewal']['late']['deadline']);$cycles->expireUnpaid($auto->id);same('cancelled',$ai->fresh()->status,'Untouched late invoice closes at precise deadline');
commerceReject(fn()=>$lateBilling->invoice($auto->id));same(0,LateRenewalGateway::$calls,'Closed late cycle cannot debit');
[$off,$ob]=$holder('consent');$off->service->update(['billing_agreement_id'=>$agreement->id]);$off->update(['renewal_policy'=>[...$off->renewal_policy,'owner_auto_renew'=>false]]);Cache::flush();$state->calls=[];same(null,$lateBilling->invoice($off->id),'Owner Off stops scheduled late billing');same([],$state->calls,'Owner Off sends no fresh reads');same(0,LateRenewalGateway::$calls,'Owner Off never debits');$oi=$lateBilling->invoice($off->id,$user,1);$oo=Operation::where('invoice_id',$oi->id)->sole();
\App\Helpers\ExtensionHelper::addPayment($oi,null,$oo->amount);$clock->instant=new DateTimeImmutable($oo->policy['renewal']['late']['deadline']);Cache::flush();[$oe,$ow]=$compose($ob);$before=$state->writes;$oe->run($oo->id,$ow);same($before,$state->writes,'No deadline-late provider write');
// Expiry cannot turn an earlier ordinary Auto Pay decline into a new debit attempt.
config($checkout);[$ordinary,$prior,$pb]=$makeRenewal(placeholderComFixtureName('late-prior-decline-placeholder.com'),false);$cycles->retireUnpaid($ordinary->id);
$prior->service->update(['billing_agreement_id'=>$agreement->id]);$clock->instant=new DateTimeImmutable('2027-09-27T12:00:00Z');$before=LateRenewalGateway::$calls;$pi=$lateBilling->invoice($prior->id);same($before+1,LateRenewalGateway::$calls,'Ordinary cycle makes its one saved-method attempt');
$clock->instant=new DateTimeImmutable('2027-10-19T12:00:00Z');$cycles->expireUnpaid($prior->id);same('cancelled',$pi->fresh()->status,'Definite ordinary decline closes at expiry');config($on);Cache::flush();$state->calls=[];
$li=$lateBilling->invoice($prior->id);same('pending',$li->fresh()->status,'Scheduled late replacement remains payable');same($before+1,LateRenewalGateway::$calls,'Late renewal cannot retry an ordinary attempt');
same($li->id,$lateBilling->invoice($prior->id,$user,1)->id,'Owner reuses payable late debt');
// A late order shows its total on the invoice first, so account credit pays it only when the customer says so. Scheduled renewals still use credit.
\App\Models\Credit::updateOrCreate(['user_id'=>$user->id,'currency_code'=>'USD'],['amount'=>'500.00']);
$credit=static fn():int=>PricingRule::minor((string)$user->credits()->where('currency_code','USD')->value('amount'));
[$ordered]=$holder('credit-order');$state->price='12.00';Cache::flush();config(['settings.credits_auto_use'=>true]);$ci=$lateBilling->invoice($ordered->id,$user,1);same(['pending',1452,50000],[$ci->fresh()->status,PricingRule::minor($ci->fresh()->remaining),$credit()],'A late order leaves its invoice unpaid until the customer has seen the total');
\Livewire\Livewire::actingAs($user)->test(\App\Livewire\Invoices\Show::class,['invoice'=>$ci->fresh()])->set('selectedMethod','credit')->call('processPayment');
same(['paid',48548],[$ci->fresh()->status,$credit()],'The customer pays the late invoice with account credit');
[$renewing]=$holder('credit-scheduled');$state->price='12.00';Cache::flush();config(['settings.credits_auto_use'=>true]);$ri=$lateBilling->invoice($renewing->id);same(['paid',47096],[$ri->fresh()->status,$credit()],'Account credit still pays a scheduled late renewal');
$toggle(false);expect(!EnomLateRenewal::accepted($ab),'Account switch can be turned Off');
echo "Late renewal manual collection and owner consent passed\n";$nativeSuccessful=true;
