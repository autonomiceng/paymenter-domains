<?php
// Native rows, guarded historical corruption and SQL growth need the installed catalogue fixture.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/reserved-fixtures.php';
require __DIR__.'/native-app.php';require __DIR__.'/Support/commerce.php';require __DIR__.'/Support/native-commerce.php';
require __DIR__.'/Support/storefront.php';require __DIR__.'/Support/storefront-reader.php';
require __DIR__.'/Support/storefront-catalogue.php';require __DIR__.'/Support/storefront-queries.php';
use Paymenter\Extensions\Servers\Domains\Storefront\Search\Rdap;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck;
// The corruption matrix arranges its own second Enom account; no assertion uses NameSilo.
extract(commerceFixture(true,registrars:['enom']));
$eligibility=activeFixtureEligibility($bindings,$clock, $offers,new TransferPrecheck(new Rdap(static fn()=>['status'=>503,'body'=>''])));
$store=activeFixtureStorefront($offers, $native,$bindings,$eligibility,$clock);
// A failed price read is not an empty shop: it shows nothing to buy, is logged once and is read again at the next visit.
$shop=array_column($store->endings(),'tld');expect($shop!==[],'Fixture sells TLDs');Illuminate\Support\Facades\Cache::flush();
$pricesFail=true;$logs=[];Illuminate\Support\Facades\DB::connection()->beforeExecuting(static function(string $sql)use(&$pricesFail):void{if($pricesFail&&str_contains($sql,'from "domains_tlds"')){throw new RuntimeException('Synthetic private failure');}});
Illuminate\Support\Facades\Log::listen(static function($entry)use(&$logs):void{if($entry->message==='Domains price list unavailable.'){$logs[]=$entry->context;}});
foreach(range(1,2) as $visit){same([],$store->endings(),'A failed read offers nothing');}
$pricesFail=false;same($shop,array_column($store->endings(),'tld'),'The next visit reads the prices again');
same([RuntimeException::class],array_column($logs,'exception_class'),'One log line names the cause');expect(!str_contains(json_encode($logs),'Synthetic private'),'The error message stays out of the log');
storefrontCorruptionChecks(compact('bindings', 'prices', 'native', 'now', 'reads', 'fixturePorts', 'fixtureClock', 'offers'), $store);
echo "Native storefront catalogue corruption checks passed.\n";$nativeSuccessful=true;
