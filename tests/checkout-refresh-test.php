<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Full native checkout refresh contracts.
declare(strict_types=1);
require __DIR__.'/Support/checkout-refresh.php';
use Illuminate\Support\Facades\{DB, Event};
use Paymenter\Extensions\Servers\Domains\Contracts\{AccountVerifier, Clock, ReadLimiter};
use Paymenter\Extensions\Servers\Domains\Data\{Environment, RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\{Client, Driver};
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\{DeadlineTransport, RegistrarRequest, TransportResponse};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationSchema;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, AccountReadBudget};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\CheckoutEligibility;
use Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartAdmission;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
$cart = commerceCart($user);
for ($i = 0; $i < 3; $i++) { commerceAdd($cart, $product, placeholderComFixtureName('paced-'.$i.'-placeholder.com')); $clock->advance(1); }
$page = $mount($cart); $before = count($wire->calls); $clock->advance(301); $click($page);
same(1, App\Models\Order::count(), 'One checkout click automatically refreshes all expired NameSilo lines');
same($before + 3, count($wire->calls), 'One guarded physical read per expired line');
for ($i = $before + 1; $i < count($wire->calls); $i++) { expect($wire->calls[$i] - $wire->calls[$i - 1] >= 1000000, 'One-second pacing remains enforced between real reservations'); }
same(3, (int)DB::table('domains_read_budgets')->value('used'), 'Real limiter charges every refresh');
$nativeSuccessful = true; echo "Real-limiter checkout refresh passed.\n";
