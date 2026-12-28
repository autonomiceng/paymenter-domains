<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// Native fixture: a change to TLD defaults never takes a TLD off sale while the account republishes.
require __DIR__.'/native-app.php';
require __DIR__.'/Support/commerce.php';
require __DIR__.'/Support/native-commerce.php';
require __DIR__.'/Support/offer-commerce.php';
use Paymenter\Extensions\Servers\Domains\Catalogue\{Context, Cost, Edit, FeedObserved, Intent, Query};
use Paymenter\Extensions\Servers\Domains\Catalogue\Feed\OfferWork;
use Paymenter\Extensions\Servers\Domains\Data\CostUnit;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
extract(offerCommerceFixture());
$q = new Query($binding, ['com'], 'register');
$rev = static fn () => offerCommerceAsStaff(static fn () => $ports->readOffers($q, Context::Staff)[0]->revision);
$onSale = static function () use ($storefront): bool {
    try { return $storefront->offer('com', 'register', 1) !== null; } catch (DomainException|LogicException) { return false; }
};
expect($onSale(), '.com is for sale before the default changes');
// A discovered ending without a seller and a sold one with explicit choices need no new prices for this edit.
$net = new Query($binding, ['net'], 'register');
$netRev = static fn () => offerCommerceAsStaff(static fn () => $ports->readOffers($net, Context::Staff)[0]->revision);
$ports->apply(new FeedObserved($binding, 'net', [
    new Cost('register', 1, true, '5.0000', CostUnit::TermTotal, 'synthetic', $now, $now->modify('+1 day')),
    new Cost('renew', 1, true, '8.0000', CostUnit::TermTotal, 'synthetic', $now, $now->modify('+1 day')),
]), $netRev());
$worker = new OfferWork($ports->writer(), $clock, new AccountReadBudget($clock),
    static fn () => throw new RuntimeException('Local publication needs no feed'), static fn () => 0);
$unchanged = [$rev()->offer, $netRev()->offer];
// A wider default keeps every published offer for sale before the account republishes.
$ports->apply(Edit::defaults($binding, 'com', new Intent(defaultLongest: 3, defaultTransfers: true)), $rev());
expect($onSale(), 'A wider default keeps .com for sale before it republishes');
$worker->accountTurn($binding->serverId);
same($unchanged, [$rev()->offer, $netRev()->offer], 'The override and the unselected ending keep their existing publication');
$ports->apply(Edit::defaults($binding, 'com', new Intent(defaultLongest: 2, defaultTransfers: true)), $rev());
expect($onSale(), 'A second default change before republishing keeps .com for sale');
$ports->apply(Edit::republish($binding, 'com'), $rev());
expect($onSale(), '.com stays for sale once it republishes');
// A narrower default applies at once, and putting it back restores sales at once.
$ports->apply(Edit::defaults($binding, 'com', new Intent(defaultLongest: 2, defaultTransfers: true, maxAnnualCost: PricingRule::wholesale('0.01'))), $rev());
commerceReject(static fn () => $storefront->offer('com', 'register', 1));
$ports->apply(Edit::defaults($binding, 'com', new Intent(defaultLongest: 2, defaultTransfers: true)), $rev());
expect($onSale(), 'Putting the default back sells .com again without waiting to republish');
// A TLD the old default did not sell waits for its republish before it goes on sale.
$ports->apply(Edit::defaults($binding, 'com', new Intent(defaultSell: false, defaultLongest: 2, defaultTransfers: true)), $rev());
$ports->apply(Edit::override($binding, 'com', new Intent(longest: 2, transfers: true)), $rev());
expect(!$onSale(), '.com follows a default that does not sell it');
$ports->apply(Edit::defaults($binding, 'com', new Intent(defaultSell: true, defaultLongest: 2, defaultTransfers: true)), $rev());
expect(!$onSale(), 'A TLD the old default did not sell waits for its republish');
same('publication_pending', offerCommerceAsStaff(static fn () => $ports->readOffers($q, Context::Staff)[0]->reason), 'Staff see it waiting to publish');
$before = $rev()->offer;
$worker->accountTurn($binding->serverId);
same([$before + 1, $unchanged[1]], [$rev()->offer, $netRev()->offer], 'Only the ending newly put on sale publishes');
expect($onSale(), 'Once republished, the wider default sells it');
// A transfer-only seller still checks the annual cost of every allowed registration term.
$ports->apply(Edit::seller($binding, 'com', ['transfer']), $rev());
$ports->apply(Edit::override($binding, 'com', new Intent(sell: true, transfers: true)), $rev());
$clock->instant = $now = $now->modify('+1 second');
$ports->apply(new FeedObserved($binding, 'com', [
    new Cost('register', 3, true, '60.0000', CostUnit::TermTotal, 'synthetic', $now, $now->modify('+1 day')),
]), $rev());
$limit = static fn (int $years) => new Intent(defaultLongest: $years, defaultTransfers: true, maxAnnualCost: PricingRule::wholesale('10'));
$ports->apply(Edit::defaults($binding, 'com', $limit(3)), $rev());
$worker->accountTurn($binding->serverId);
commerceReject(static fn () => $storefront->offer('com', 'transfer', 1));
$ports->apply(Edit::defaults($binding, 'com', $limit(1)), $rev());
$worker->accountTurn($binding->serverId);
expect($storefront->offer('com', 'transfer', 1) !== null, 'Removing the costly three-year term reopens the transfer');
$nativeSuccessful = true;
