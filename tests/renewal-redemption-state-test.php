<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/renewal-execution.php';
use Illuminate\Support\Facades\Cache;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Presentation\{DomainPage, DomainStatus};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\{EnomLateRenewal, EnomTestRenewal};
use Paymenter\Extensions\Servers\Domains\Holding\Customer\{DomainStateInputs, DomainStates, DomainSummaries};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\DomainObservation;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget;
use Paymenter\Extensions\Servers\Domains\Renewal\RenewalCode;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\DomainBilling;
use Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{Labels, StaffOperationReview, StaffOperations};
use Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnerRenewalController;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalRefused;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions;
// An active row past expiry whose late renewal reads say the domain is in redemption.
[$old,$d,$b]=$makeRenewal(placeholderComFixtureName('renew-redemption-placeholder.com'),false);
$clock->instant=new DateTimeImmutable('2027-10-18T12:00:01Z');
$cycles->expireUnpaid($d->id);
app()->instance(Clock::class,$clock);
config(['domains.enom_identity.environment'=>'test','domains.enom_catalogue.enabled'=>true,'domains.enom_writes.renewal'=>true]);
$product->server->settings()->create(['key'=>EnomTestRenewal::KEY,'type'=>'string','encrypted'=>true,'value'=>json_encode(['fingerprint'=>$b->fingerprint,...EnomTestRenewal::protocol($b)])]);
$product->server->settings()->create(['key'=>EnomLateRenewal::KEY,'type'=>'string','encrypted'=>true,'value'=>json_encode(['fingerprint'=>$b->fingerprint,'contract'=>EnomLateRenewal::CONTRACT])]);
// What the customer's Domains list and domain page (one shared projection) and the staff page show, read days after expiry.
$seen=static function()use($d,$clock):array{
    $at=$clock->instant;$clock->instant=new DateTimeImmutable('2027-10-25T12:00:00Z');$f=$d->fresh();
    $s=DomainStates::project($f,DomainStateInputs::load([$f->id=>$f],[$f->service_id=>$f->service]),$clock->now())->status;$staff=DomainDecisions::status($f);
    $clock->instant=$at;return [$s[0],DomainStatus::for(...$s)['reason'],$staff['key'],$staff['act']];
};
require __DIR__.'/Support/owner-pages.php';
// Staff get the restore step that the redemption key selects, as a job for them.
$restore=['redemption',DomainStatus::RESTORE,'redemption',true];
$billing=new DomainBilling($renewBindings,$guard,$clock,catalogue: $GLOBALS['caps']??null);
// The customer opens Renew now while Enom reports redemption.
$state->expired='RGP';Cache::flush();
try{$billing->invoice($d->id,$user,1);$refused=null;}catch(RenewalRefused $refused){}
same(RenewalCode::Restore,$refused?->reason,'Renew now issues no invoice and refuses with the restore code');
same(DomainStatus::RESTORE.'.',OwnerRenewalController::refusal($refused),'Renew now gives the restore step, not the expiry-date refusal');
same($restore,$seen(),'The quote read shows the restore step to the customer and staff');
same(null,$redemptionInvoice($d,'2027-10-25'),'Redemption shows no upcoming renewal invoice');
// A renewable quote clears it and still issues the late renewal invoice.
$state->expired='Expired';Cache::flush();$invoice=$billing->invoice($d->id,$user,1);
same(['expired',DomainStatus::LATE,'expired'],array_slice($seen(),0,3),'A renewable read returns the domain to late renewal');
$op=Operation::where('invoice_id',$invoice->id)->sole();
$renewable=$d->fresh()->observation;$inRedemption($d->fresh());
same(null,$redemptionInvoice($d,'2027-10-25'),'Nor an unpaid one');
same('review',DomainStates::cycle($d->fresh(),DomainStateInputs::one($d->fresh()),new DateTimeImmutable('2027-11-25'))['current']['status']??null,'Past its deadline an unpaid invoice is under review too');
same(null,$redemptionInvoice($d,'2027-11-25'),'Which redemption also hides');
$d->fresh()->forceFill(['observation'=>$renewable])->saveQuietly();
\App\Helpers\ExtensionHelper::addPayment($invoice,null,$op->amount,isCreditTransaction:true);Cache::flush();[$engine,$writer]=$compose($b);
$writes=$state->writes;$state->expired='RGP';
same('held',$engine->run($op->id,$writer)->state,'A redemption read holds the paid late renewal');
same(['renewal_restore_refused',$writes,'active'],[$op->fresh()->safe_code,$state->writes,$d->fresh()->status],'Nothing is sent and the domain stays active for later reads');
same($restore,$seen(),'The paid renewal read shows the restore step');
expect(str_contains((string)$redemptionInvoice($d,'2027-10-25'),DomainPage::INVOICE['review']),'A held payment stays visible in redemption');
// Staff cancel and refund it: the account credit that paid goes back, and every page gives that amount. Reissue then keeps it.
require_once __DIR__.'/Support/staff-panel.php';
$staff=staffUser(['admin.domains.view','admin.domains.manage','admin.domains.operations.refund','admin.domains.operations.credit','admin.domains.operations.replacement','admin.invoices.update']);
$act=static fn(string $action)=>(new StaffOperations($clock))->run($staff,(int)$d->id,(int)$op->id,$action,
    StaffOperationReview::ticket((int)$staff->id,(int)$d->id,(int)$op->id,$action,StaffOperationReview::stamp($op->fresh(),$d->fresh()),$clock),'Registrar reports redemption.');
$listed=static fn():bool=>(new DomainSummaries)->one($user,(int)$d->id,(new DateTimeImmutable('2027-10-25T12:00:00Z'))->getTimestamp())->renewalInvoiceReview;
same(true,$listed(),'The Domains list shows the held renewal as under review');
$amount=MoneyDisplay::charge((string)$op->amount);
foreach(['refund','replacement'] as $action){
    $act($action);same('account_credit',$op->fresh()->return_to,'The payment went back to account credit');
    $row=(string)$redemptionInvoice($d,'2027-10-25');
    expect(str_contains($row,DomainPage::INVOICE['returned'])&&str_contains($row,$amount),'After '.$action.' the page shows the renewal cancelled and the amount returned: '.$row);
    $note=Labels::requestStatus($op->fresh())['reason'];
    expect(str_contains($row,$note)&&str_contains($note,$amount),'Staff read the same words');
    same(1,count(array_filter($owners->present($d->fresh())->progress,static fn($entry)=>($entry['note']??null)===$note)),'So does History');
    same(false,$listed(),'The Domains list no longer says under review');
}
// Support restores it at the registrar: the next domain read shows a later expiry.
$observation->name=$d->domain;$observation->expiryYears=2;
(new DomainObservation($readBindings,$clock,new AccountReadBudget($clock)))->run($d->id);
same(['expired',DomainStatus::LATE,'expired'],array_slice($seen(),0,3),'A restored domain returns to its normal state');
echo "Redemption reads show the restore step until a renewable read or a restore\n";$nativeSuccessful=true;
