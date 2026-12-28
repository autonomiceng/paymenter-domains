<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Full native checkout refresh contracts.
declare(strict_types=1);
require __DIR__.'/Support/checkout-refresh-time.php';
require __DIR__.'/Support/checkout-refresh.php';
use Illuminate\Support\Facades\DB;
$initialOrders=App\Models\Order::count();$initialInvoices=App\Models\Invoice::count();same([0,0],[$initialOrders,$initialInvoices],'Batch fixture starts without native obligations');
// Advance the budget and registrar clocks together; no host scheduling window determines success.
$clock->advance(61); $cart = commerceCart($user);
for ($i = 0; $i < 3; $i++) { commerceAdd($cart, $product, placeholderComFixtureName('slow-batch-'.$i.'-placeholder.com')); $clock->advance(1); }
$lines = $cart->items()->orderBy('id')->get(); $page = $mount($cart); $clock->advance(301);
// The account's own pacing takes nine of the fifteen seconds before the names can be asked.
DB::table('domains_read_budgets')->update(['next_api_at' => (int)$clock->now()->format('U') * 1000000 + (int)$clock->now()->format('u') + 9000000]);
$wire->delayMs = 7000; $started = $GLOBALS['checkout_fake_tick']; $click($page); $elapsed = ($GLOBALS['checkout_fake_tick'] - $started) / 1000000000;
expect($elapsed <= 15, 'Pacing and the read consume at most the shared 15-second simulated budget');
same($initialOrders, App\Models\Order::count(), 'Batch deadline leaves payment and orders untouched');
same(3, $cart->items()->count(), 'Batch deadline keeps all cart lines');
foreach ($lines as $line) { same($line->checkout_config['domains_check'], $line->fresh()->checkout_config['domains_check'], 'A timed-out line keeps its previous receipt for retry'); }
expect(end($wire->timeouts) <= 6000, 'The physical read receives only the remaining batch timeout');
$notice = \Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartNotice::get($page->instance());
same([3, true], [count($notice['names'] ?? []), \Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartNotice::priceMissing($page->instance())], 'The notice names every line, and the totals stay hidden without a price');
$page->assertDispatched('notify', static fn($event, $params) => $params[0]['message'] === $notice['toast']);
// Removing one name leaves the others without a price, so the totals stay hidden.
$page->call('removeProduct', $lines[0]->id);
$notice = \Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartNotice::get($page->instance());
same([[$lines[1]->checkout_config['domain'], $lines[2]->checkout_config['domain']], true], [$notice['names'] ?? [], \Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartNotice::priceMissing($page->instance())], 'An edit keeps the mark for the names left without a price');
$wire->delayMs = 0; $clock->advance(1); $before = count($wire->calls); $click($page);
same([$initialOrders,$initialInvoices], [App\Models\Order::count(),App\Models\Invoice::count()], 'A recovered retry presents prices before checkout');
same($before + 1, count($wire->calls), 'Retry asks for every line in one read');
$click($page);
same($initialInvoices+1, App\Models\Invoice::count(), 'Only completed checkouts create invoices');
$nativeSuccessful = true; echo "Native checkout simulated batch deadline, retained receipts and exact retry passed.\n";
