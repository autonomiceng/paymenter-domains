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
