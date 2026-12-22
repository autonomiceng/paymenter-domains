<?php
// Adapted from Enom 444f31c transfer-codes; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require dirname(__DIR__).'/native-app.php';
require __DIR__.'/commerce.php';
require __DIR__.'/native-commerce.php';
require_once __DIR__.'/native-financial-snapshot.php';
require_once __DIR__.'/reserved-fixtures.php';
require_once __DIR__.'/stored-waits.php';
use App\Models\{Credit, InvoiceTransaction, Service};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{HolderPricing, PricingRule};
use Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{CheckoutEligibility, ContactSetup, InvoiceBinding};
use Paymenter\Extensions\Servers\Domains\Registration\Execution\ContactRecovery;
use Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartAdmission;
use Paymenter\Extensions\Servers\Domains\Storefront\Search\Rdap;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeDomainGuard;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck;
use Paymenter\Extensions\Servers\Domains\Tests\FakeClock;
// Every input fixture addresses only the Enom account; keep the real unrelated native cancellation.
extract(commerceFixture(true,registrars:['enom'])); $clock ??= new FakeClock($now);
Carbon\Carbon::setTestNow($now); Carbon\CarbonImmutable::setTestNow($now);
$server = App\Models\Server::find($tlds[0]->server_id);
$server->settings()->create(['key'=>'domains_transfer_endings','value'=>'com']);
$rdap = new Rdap(fn () => throw new RuntimeException('Synthetic offline lookup'));
$eligibility = activeFixtureEligibility($bindings,$clock, $offers,new TransferPrecheck($rdap));
$adapter = activeFixtureAdmission($native,$offers,$eligibility); $adapter->boot();
$invoiceBinding=new InvoiceBinding($adapter,$native,$clock);$invoiceBinding->boot();
app()->instance(InvoiceBinding::class,$invoiceBinding);
(new NativeDomainGuard(new HolderPricing(),$clock))->boot();
$user = commerceUser(); $other = commerceUser(); $product = $native->product($tlds[0],'transfer');
$refunds = new Refunds($clock); $inputs = new TransferInputs($clock,$refunds);
$new = static function (string $name, bool $paid=true) use($user,$product,$reads): Operation {
    $cart=commerceCart($user); commerceAdd($cart,$product,$name); commerceLegacyCheckout($user,$cart);
    $op=Domain::where('domain',$name)->sole()->operations()->sole();StoredWait::unpaid($op,'pending')->check('Checkout leaves '.$name.' unpaid');
    // Native payment accepts the payment, so the paid transfer waits for its code, with no registrar contact.
    if($paid){ checkedWait(StoredWait::missingCode($op),static fn()=>App\Helpers\ExtensionHelper::addPayment($op->invoice_id,null,$op->amount),static fn()=>$reads->calls,'Paid '.$name.' waits for its code'); }
    return $op->fresh();
};
$post = static function ($actor, mixed $code, string $method='POST', bool $query=false): Request {
    $r=Request::create('/internal-transfer-input'.($query?'?transfer_code=forbidden':''),$method,['transfer_code'=>$code]);
    $r->setUserResolver(fn()=>$actor); return $r;
};
$unrelated=$new(placeholderComFixtureName('transfer-unrelated-placeholder.com'),false);
App\Models\ServiceCancellation::create(['service_id'=>$unrelated->service_id,'type'=>'end_of_period','reason'=>'Unrelated service']);
