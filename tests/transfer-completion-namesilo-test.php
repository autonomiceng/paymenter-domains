<?php
// Synthetic NameSilo transfer evidence; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/acquisition-evidence-fixture.php';
require __DIR__.'/Support/transfer-completion-namesilo-fixture.php';
use Illuminate\Support\Facades\{Cache, DB};
use Paymenter\Extensions\Servers\Domains\Renewal\{RenewalCode, RenewalRequest};
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAuthority;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\{DomainBilling, RenewalAcceptance};
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAdmission;
$op=$prepare('full'); $r=$reconcile->run($op->id); $completed=$r;
same('succeeded',$r->state,'Exact status, Active, flags, unique charge and full added year complete');
same(true, $r->acquisitionAttemptFacts()->purchaseEvidence->transferSeenCompleted,
    'NameSilo completion is retained without inventing a transfer reference');
same('7.00',$r->cost['actual']['amount'],'Original transfer charge committed'); same('9001',$r->provider_order_id,'History ID retained without invented original ID');
same('2028-01-01',$r->domain->provider_expires_at->format('Y-m-d'),'Full year from immutable baseline'); same(1,$r->domain->confirmed_revision,'Revision committed');
same('active',App\Models\Service::find($r->service_id)->status,'Native service activated'); same(null,App\Models\Service::find($r->service_id)->expires_at,'Native expiry remains null');
same(['ns1.provider.example','ns2.provider.example'],$r->domain->fresh()->observation['nameservers']['nameservers']??null,'NameSilo domain-info values are saved on completed transfer');
same('observed',$r->domain->fresh()->observation['nameservers']['state']??null,'NameSilo transfer nameservers retain observed provenance');
expect(RenewalAuthority::completed($r,$r->domain,$binding),'Transfer anchor accepted');
$calls=$observe->calls; $reconcile->run($r->id); same($calls,$observe->calls,'Repeated completed reconciliation performs no I/O');
$op=$prepare('no-status-expiry'); $observe->expiration=[]; same('succeeded',$reconcile->run($op->id)->state,'Optional expiration absent uses proven domain expiry');
// A registry that publishes no expiry date: the registrar's own date counts with our exact charge and a full year.
$op=$prepare('no-old-expiry'); changeAcquisitionEvidence($op,'admission',static fn(array $facts):array=>array_replace_recursive($facts,['transfer_admission'=>['base_expiry'=>null]]));
$observe->fault='short'; $observe->expiration=[]; same('uncertain',$reconcile->run($op->id)->state,'Less than a year after the order adds no year');
expect(in_array('orderDetails',$observe->calls,true),'The status check read the order');
$observe->fault=''; $clock->instant=$clock->now()->modify('+2 minutes'); $reconcile->resume($op->id,'provider_facts_updated'); $r=$reconcile->run($op->id);
same(['succeeded','2028-01-01',null],[$r->state,$r->domain->fresh()->provider_expires_at?->format('Y-m-d'),$r->acquisitionAttempt()->reconciliation()['base_expiry']??null],'NameSilo completes without the old expiry');
expect(RenewalAuthority::completed($r,$r->domain->fresh(),$binding),'The domain can renew from the registrar\'s date');
$op = $prepare('mismatched-status-expiry');
$observe->expiration = ['expiration' => '2027-01-01'];
$r = $reconcile->run($op->id);
same(['uncertain', null, null], [$r->state, $r->confirmed_expires_at, $r->cost['actual'] ?? null],
    'A stale status expiry prevents fulfillment despite the matching ownership and charge');
$op=$prepare('missing-nameservers'); $observe->fault='missing_nameservers'; $r=$reconcile->run($op->id);
same('succeeded',$r->state,'Missing nameserver readback does not block transfer completion');
same(['ns1.provider.example','ns2.provider.example'],$r->domain->fresh()->observation['nameservers']['nameservers']??null,'Submitted nameservers remain visible without readback');
same('requested',$r->domain->fresh()->observation['nameservers']['state']??null,'NameSilo transfer fallback stays unconfirmed');
// Renewal admission accepts the no-ID anchor and still requires immutable ordinary acquisition proof.
$observe->name=$completed->domain->domain; $observe->fault=''; $authority=new RenewalAuthority($readBindings,$clock,offers: $GLOBALS['caps']??null);
$request=new RenewalRequest($completed->domain_id,$completed->authority_generation,$completed->domain->confirmed_revision,'2028-01-01',null);
$admit=new RenewalAdmission($authority,$readBindings,new RenewalAcceptance($binding,true,true,25),$clock);
Cache::flush(); same(RenewalCode::Admitted,$admit->check($request)->code,'NameSilo transfer anchor admits ordinary renewal');
$restore = changeAcquisitionEvidence($completed, 'admission', static function (array $facts): array {
    unset($facts['transfer_admission']['premium']);
    return $facts;
});
try {
    Cache::flush(); same(RenewalCode::Cost,$admit->check($request)->code,'No ordinary proof means Cost, never inferred from Active');
} finally { $restore(); }
foreach(['domains_billing_enabled','domains_manual_renewals_enabled'] as $key){App\Models\Server::find($completed->server_id)->settings()->updateOrCreate(['key'=>$key],['value'=>true,'type'=>'boolean']);}
$billing=new DomainBilling($bindings,$guard,$clock,catalogue: $GLOBALS['caps']??null); $invoice=$billing->invoice($completed->domain_id,$user);
$renew=Paymenter\Extensions\Servers\Domains\Models\Operation::where('invoice_id',$invoice->id)->sole();
same('2028-01-01',$renew->base_expires_at->format('Y-m-d'),'Renewal bills from NameSilo transfer anchor'); same('2029-01-01',$renew->expected_expires_at->format('Y-m-d'),'Fixed full renewal term');
same($invoice->id,$billing->invoice($completed->domain_id,$user)->id,'Renewal invoice idempotent'); same(null,$invoice->items->sole()->reference_id,'No native renewal dispatch');
echo "NameSilo transfer completion, financial gates and billing anchors passed.\n"; $nativeSuccessful=true;
