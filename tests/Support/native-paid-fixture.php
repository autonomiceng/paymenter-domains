<?php
// Offline native payment matrix composition. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
$fixtureActivation=static fn()=>null;
require_once dirname(__DIR__).'/native-app.php';
// Baseline retains the lifecycle guard; other focused cases can restore the
// runner's verified installed snapshot before any redundant installer mutates it.
$entry=new Paymenter\Extensions\Servers\Domains\Domains;
if(defined('NATIVE_PAID_LIFECYCLE')){
    (new \Paymenter\Extensions\Servers\Domains\Installation\Installation)->install();
    $entry->installed();
}
require __DIR__.'/operation-fixture.php';require __DIR__.'/installed.php';require_once __DIR__.'/staff-panel.php';
require_once __DIR__.'/offline-acquisition.php';
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\{Runtime, RuntimePorts};
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, WriteFeatures};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\InvoiceBinding;
use Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartAdmission;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{NativeCatalogue, PriceCatalogue};
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAuthority;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalAcceptance;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationReconciliation;
use Paymenter\Extensions\Servers\Domains\Management\Changes\DomainManagement;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RenewalWriter;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\{RenewalAdmission, RenewalCompletion, RenewalExecution};
// Initialize the complete installed holding route before module-only checkout adapters replace their fixtures.
Paymenter\Extensions\Servers\Domains\Catalogue\Capabilities::routed();
foreach([Paymenter\Extensions\Servers\Domains\Contracts\Clock::class=>$clock,AccountBindings::class=>$bindings,
    NativeCatalogue::class=>$native,PriceCatalogue::class=>$prices,CartAdmission::class=>$admission,InvoiceBinding::class=>$invoiceBinding]as$class=>$object){app()->instance($class,$object);}
app()->offsetUnset(RuntimePorts::class);
// The previous fixture resolved its worker before this new runtime-port generation.
app()->forgetInstance(RuntimeWork::class);app()->forgetInstance(\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeDispatch::class);
$entry->boot();installedPanel();
expect(!app()->bound(App\Services\Invoice\ProcessPaidInvoiceService::class),'Native paid processor has no extension binding');
same(App\Services\Invoice\ProcessPaidInvoiceService::class,get_class(app(App\Services\Invoice\ProcessPaidInvoiceService::class)),'Resolve the native paid processor');
$runtimePorts=app(RuntimePorts::class);$work=app(RuntimeWork::class);
expect((new ReflectionProperty($work,'ports'))->getValue($work)===$runtimePorts,'Native paid worker owns the registered runtime-port generation');
same([],Paymenter\Extensions\Servers\Domains\Money\Native\NativePaidHooks::serviceMissing(),'Native paid fixture has every actual Service guard');$preflight->cost='6.00';
$a=Account::where('server_id',$tlds[0]->server_id)->sole();$b=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding($a);
$features=new WriteFeatures(true,true,true,true);$authority=new RenewalAuthority($bindings,$clock,offers: $GLOBALS['caps']??null);$accept=new RenewalAcceptance($b,true,true,25);
$renewal=new RenewalExecution($bindings,$authority,new RenewalAdmission($authority,$bindings,$accept,$clock),$accept,$features,$clock);
require __DIR__.'/native-paid-acquisition.php';
$composition=['acquisition'=>offlineAcquisition($b,$paidBindings,$clock,$features,$paidExchange,$paidPrecheck),'reconciliation'=>new OperationReconciliation($claims,$bindings,$clock),
    'renewal'=>$renewal,'renewal_writer'=>new RenewalWriter($b,$features,$accept,fn()=>$renewal,static fn()=>throw new LogicException('No renewal wire in payment matrix')),
    'renewal_completion'=>new RenewalCompletion($bindings,$clock),'management'=>new DomainManagement($bindings,$clock,$features,true),
    'management_protocol'=>new Paymenter\Extensions\Servers\Domains\Registrars\Enom\Management($b,static fn()=>throw new LogicException('No management wire in payment matrix'))];
$runtimeCompositionWitness??=static fn()=>null;
$runtimePorts->register($b->fingerprint,static function()use($composition,$runtimeCompositionWitness):array {$runtimeCompositionWitness();return $composition;});expect($runtimePorts->accepted($a),'Complete offline composition accepted');
$paid=static function($op)use($clock):void {
    $clock->instant=$clock->now()->modify('+61 seconds');Illuminate\Support\Facades\Cache::flush();
    $invoice=App\Models\Invoice::findOrFail($op->invoice_id);
    App\Helpers\ExtensionHelper::addPayment($invoice,null,$invoice->total,'0.00');
};
$manual=static function($op)use($clock):void {$clock->instant=$clock->now()->modify('+61 seconds');Illuminate\Support\Facades\Cache::flush();(new App\Jobs\Server\CreateJob(App\Models\Service::findOrFail($op->service_id),false))->handle();};
$alerts=static fn($op)=>Illuminate\Support\Facades\DB::table('domains_obligation_alerts')->where('domain_id',$op->domain_id)->where('code','acquisition_late_money')->whereNull('resolved_at');
