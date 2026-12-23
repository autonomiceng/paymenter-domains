<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Native fixture composition only.
declare(strict_types=1);
require_once __DIR__.'/storefront.php';
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\HolderPricing;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\DomainBilling;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeDomainGuard;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{DomainManagement, OwnerPorts};
$ports=new OwnerPorts(static function($b) {
    $class='Paymenter\\Extensions\\Servers\\Domains\\Registrars\\'.($b->registrarKey==='enom'?'Enom':'NameSilo').'\\Management';
    return new $class($b,static fn()=>throw new RuntimeException('No owner page may perform I/O.'));
});
$ownerBilling=new DomainBilling($bindings,new NativeDomainGuard(new HolderPricing(),$clock),$clock,catalogue: $GLOBALS['caps']??null);
// Keep the installed Storefront binding: contract inspection must reach its routed adapter.
app()->instance(\Paymenter\Extensions\Servers\Domains\Storefront\Storefront::class,new \Paymenter\Extensions\Servers\Domains\Storefront\Storefront($native,$bindings,new \Paymenter\Extensions\Servers\Domains\Registration\Checkout\CheckoutEligibility($bindings,$clock),$clock));
$owners=new OwnedDomains($clock,$ports,new DomainManagement($bindings,$clock),$ownerBilling);
require dirname(__DIR__,2).'/Domains/routes/web.php';
require dirname(__DIR__,2).'/Domains/routes/owned.php';
storefrontViews();

foreach(['Audit\\EventSchema','Management\\Records\\DnsTemplatesSchema','Storefront\\Search\\PublicQuotaSchema','Holding\\Identity\\NativeIntentSchema'] as $schema){('Paymenter\\Extensions\\Servers\\Domains\\'.$schema)::install();}

/** The renewal invoice slot on the customer's page in redemption on that day: its text, or null without one. */
$redemptionInvoice=static function(\Paymenter\Extensions\Servers\Domains\Models\Domain $d,string $day)use($owners,$clock):?string{
    app('view')->share('keys',array_fill_keys(['setup','recovery','code','renew','auto-renew',...\Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnerActionController::ACTIONS],str_repeat('a',64)));
    app('view')->share('errors',new Illuminate\Support\ViewErrorBag);
    $at=$clock->instant;$clock->instant=new DateTimeImmutable($day.'T12:00:00Z');$d=$d->fresh();$page=$owners->present($d);
    $summary=(new \Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainSummaries)->one($d->service->user,(int)$d->id,$clock->now()->getTimestamp());
    $dom=storefrontDom(view('domains::show',['domain'=>$page,'summary'=>$summary])->render());$clock->instant=$at;
    same(true,$page->redemption,'The page is in redemption');
    // Whatever the invoice's state, redemption offers no way to pay it and no change to the domain: only the ticket.
    same([],array_map(static fn($n)=>trim($n->textContent),iterator_to_array($dom->query('//a[starts-with(@href,"/invoices") or contains(@href,"/invoices/")][not(ancestor::section[@id="history"])]|//form[contains(@action,"/domains/")]|//a[@data-dialog-open]'))),'Redemption offers no payment and no change');
    return ($slot=$dom->query('//div[dt="Invoice"]/dd')->item(0))===null?null:trim(preg_replace('/\s+/',' ',$slot->textContent));
};
/** The registrar's saved answer that this domain is in redemption. */
$inRedemption=static fn(\Paymenter\Extensions\Servers\Domains\Models\Domain $d)=>$d->forceFill(['observation'=>[...$d->observation??[],'redemption'=>[
    'identity'=>\Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords::identity($d),'expiry'=>$d->provider_expires_at->format('Y-m-d'),'at'=>$d->provider_expires_at->format('Y-m-d')]]])->saveQuietly();
