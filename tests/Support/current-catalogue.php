<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require dirname(__DIR__).'/native-app.php';
require_once __DIR__.'/commerce.php';
require_once __DIR__.'/native-commerce.php';
require_once __DIR__.'/catalogue-snapshot.php';

use Paymenter\Extensions\Servers\Domains\Catalogue\CallerRouting;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{NativeCatalogue, PriceCatalogue};

extract(commerceFixture(true, registrars: ['enom']));
$prices = new PriceCatalogue();
$native = new NativeCatalogue();
app()->instance(NativeCatalogue::class, $native);
app()->offsetUnset(\Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts::class);
Runtime::register();
// Fresh installation resolves the checkout adapters before this fixture binds its synthetic account reader.
foreach ([\Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartAdmission::class,
    \Paymenter\Extensions\Servers\Domains\Registration\Checkout\CheckoutEligibility::class,
    \Paymenter\Extensions\Servers\Domains\Registration\Checkout\InvoiceBinding::class] as $type) {
    app()->forgetInstance($type);
}
$clock->instant = $now = $now->modify('+1 second');
CallerRouting::reset();
