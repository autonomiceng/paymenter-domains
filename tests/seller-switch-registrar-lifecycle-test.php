<?php
// Seller switch lifecycle: Enom registration and NameSilo transfer; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/seller-switch-lifecycle.php';
require_once __DIR__.'/Support/fixture-cases.php';
$cases = [];
$cases['enom-register'] = static function () use (&$sellerLifecycle): void {
    $sellerLifecycle(0, 'register');
    echo "Enom register seller-switch lifecycle passed\n";
};
$cases['namesilo-transfer'] = static function () use (&$sellerLifecycle): void {
    $sellerLifecycle(1, 'transfer');
    echo "Namesilo transfer seller-switch lifecycle passed\n";
};
nativeFixtureCases($cases);
$nativeSuccessful = true;
