<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Money facts read exactly as stored: no rounding, a currency code where a list mixes currencies.
declare(strict_types=1);
require __DIR__.'/native-app.php';
use Paymenter\Extensions\Servers\Domains\Presentation\Fact;

same(['$12.3456', '-$5.50', null, null], [Fact::money('12.3456')?->text, Fact::money('-5.5')?->text, Fact::money('12,00'), Fact::money('5', 'usd')], 'Money reads $120.00, never rounds and refuses non-decimals');
same(['$14.99 USD', "\u{20AC}14.99 EUR", '14.99 CHF'], [Fact::money('14.99', 'USD', true)?->text, Fact::money('14.99', 'EUR', true)?->text, Fact::money('14.99', 'CHF')?->text], 'A mixed-currency list shows the code on every amount; a currency without a symbol always does');
$nativeSuccessful = true; echo "Panel money facts passed.\n";
