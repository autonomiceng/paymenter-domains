<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
// An issued invoice stays payable at its price, at the account it was ordered at, after staff send new orders for the TLD to another account.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/commerce.php';
require __DIR__.'/Support/native-commerce.php';
require __DIR__.'/Support/staff-tlds.php';
require __DIR__.'/Support/offer-commerce.php';

use App\Models\{Invoice, Server};
use Illuminate\Support\Facades\{Auth, DB};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\PayCheck;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\{StaffSettingsReview as Review, StaffSettingsWrites};

extract(offerCommerceFixture());
staffSalesFixture();
tldPanel();
pinStaffClock($now);
$staff = staffUser(array_keys(Staff::permissions()));
$user = commerceUser();
[$here, $there] = [(int) $tlds[0]->server_id, (int) $tlds[1]->server_id];
// The other account has terms for .com too, so it can take it.
DB::table('domains_tlds')->where('server_id', $there)->update(['catalogue_facts' => DB::table('domains_tlds')->where('id', $tlds[0]->id)->value('catalogue_facts')]);
$pay = new class($bindings, $clock) extends PayCheck { use OfferCommerceRoute; };
$pay->fixtureOffers = $offers;
$write = static function (string $action, ?int $tld, array $data) use ($staff, $here): void {
    Auth::setUser($staff);
    $stamp = Review::stamp($here, $tld);
    app(StaffSettingsWrites::class)->run(new Review((int) $staff->id, $here, $tld, $action, Review::ticket((int) $staff->id, $here, $tld, $action, $stamp), 'Send new orders elsewhere.'), ['confirmed' => true, ...$data]);
};
$change = static fn (int $to) => $write('seller', (int) $tlds[0]->id, ['seller' => $to, 'register' => true, 'transfer' => true]);
$ways = ['Change registrar' => static fn () => $change($there), 'New sales off with a move' => static fn () => $write('sales', null, ['enabled' => false, 'seller' => $there])];
foreach ($ways as $way => $move) {
    Auth::setUser($user);
    $cart = commerceCart($user);
    commerceAdd($cart, $storefront->offer('com', 'register', 1)['product'], strtolower(str_replace(' ', '-', $way)).'-placeholder.com');
    commerceCheckout($user, $cart);
    $op = Operation::latest('id')->firstOrFail(); $invoice = Invoice::findOrFail($op->invoice_id); $total = $op->amount;
    same([$here, null], [(int) $op->server_id, $pay->stop($invoice)], $way.': ordered here and payable');
    $move();
    Auth::setUser($user);
    same($there, (int) DB::table('domains_sales_policies')->where('tld', 'com')->value('server_id'), $way.': new orders go to the other account');
    same([null, $here, $total], [$pay->stop($invoice), (int) $op->fresh()->server_id, $op->fresh()->amount], 'sale.moved-invoice: The invoice stays payable at its price and its account: '.$way);
    // The account it was ordered at still decides: without it nothing is collected.
    Server::whereKey($here)->update(['enabled' => false]);
    same('unavailable', $pay->stop($invoice)['why'] ?? null, $way.': an account that is off collects nothing');
    Server::whereKey($here)->update(['enabled' => true]);
    if ($way !== array_key_last($ways)) { $change($here); }
}
$nativeSuccessful = true;
echo "Moved TLD invoice checks passed.\n";
