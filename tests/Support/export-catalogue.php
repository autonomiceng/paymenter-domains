<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
// The standard commerce catalogue, before any customer, cart or order.
declare(strict_types=1);
require dirname(__DIR__).'/native-app.php';
require __DIR__.'/commerce.php';
require_once __DIR__.'/core-database.php';

['tlds' => $tlds, 'reads' => $reads] = commerceFixture();
$booted = (new ReflectionProperty(Illuminate\Database\Eloquent\Model::class, 'booted'))->getValue();
exportCoreDatabase(Illuminate\Support\Facades\DB::connection()->getPdo(), (string) getenv('PAYMENTER_TEST_CATALOGUE_EXPORT'), array_keys($booted), [
    'tlds' => array_map(static fn ($tld) => $tld->getRawOriginal(), $tlds),
    'reads' => $reads->calls,
    'config' => ['domains.namesilo_account.environment' => config('domains.namesilo_account.environment')],
]);
$nativeSuccessful = true;
