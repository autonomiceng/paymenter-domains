<?php
// Native rows, guarded historical corruption and SQL growth need the installed catalogue fixture.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/reserved-fixtures.php';
require __DIR__.'/native-app.php';require __DIR__.'/Support/commerce.php';require __DIR__.'/Support/native-commerce.php';
require __DIR__.'/Support/storefront.php';require __DIR__.'/Support/storefront-reader.php';
require __DIR__.'/Support/storefront-catalogue.php';require __DIR__.'/Support/storefront-queries.php';
use Illuminate\Http\Request;
use Paymenter\Extensions\Servers\Domains\Http\Controllers\{OwnedTransferController,StorefrontController};
use Paymenter\Extensions\Servers\Domains\Http\FormKeys;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SettingsInventory;
use Paymenter\Extensions\Servers\Domains\Storefront\Search\Rdap;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck;
// The corruption matrix arranges its own second Enom account; no assertion uses NameSilo.
extract(commerceFixture(true,registrars:['enom']));
$eligibility=activeFixtureEligibility($bindings,$clock, $offers,new TransferPrecheck(new Rdap(static fn()=>['status'=>503,'body'=>''])));
$store=activeFixtureStorefront($offers, $native,$bindings,$eligibility,$clock);
// A failed price read is not an empty shop: it shows nothing to buy, is logged once and is read again at the next visit.
$shop=array_column($store->endings(),'tld');expect($shop!==[],'Fixture sells TLDs');
$fails=null;$logs=[];Illuminate\Support\Facades\DB::connection()->beforeExecuting(static function(string $sql,array $values=[])use(&$fails):void{if($fails!==null&&(str_contains($sql,$fails)||in_array($fails,$values,true))){throw new PDOException('Synthetic private failure');}});
Illuminate\Support\Facades\Log::listen(static function($entry)use(&$logs):void{if($entry->message==='Domains price list unavailable.'){$logs[]=$entry->context;}});
// Nor is it a TLD we don't take: neither page, nor a check from a page opened earlier, says so.
require dirname(__DIR__).'/Domains/routes/web.php';require dirname(__DIR__).'/Domains/routes/owned.php';storefrontViews();$session=app('request')->session();
$visit=static function(string $method,array $input=[])use($session):Request{$request=Request::create('/domains',$method,$input);$request->setLaravelSession($session);return $request;};
$typed=$visit('GET',['name'=>'example.com']);$search=new StorefrontController($store);
// The prices themselves, then the saved key every sale checks.
foreach(['from "domains_prices"',SettingsInventory::CREDENTIALS] as $fails){Illuminate\Support\Facades\Cache::flush();
    foreach(range(1,2) as $again){same([],$store->endings(),'A failed read offers nothing');}
    same([null,null],[$search->search($typed)->getData()['notice'],(new OwnedTransferController($store))->show($typed)->getData()['error']],'The pages name no TLD as refused');
    foreach(['transfer','register'] as $mode){same('error',$search->check($visit('POST',['domain'=>'example.com','mode'=>$mode,'_request_key'=>FormKeys::issue($typed,'search')]))->getData(true)['status'],'A '.$mode.' check says it could not check');}
    $fails=null;same($shop,array_column($store->endings(),'tld'),'The next visit reads the prices again');
}
same([PDOException::class,PDOException::class],array_column($logs,'exception_class'),'One log line a failure names the cause');expect(!str_contains(json_encode($logs),'Synthetic private'),'The error message stays out of the log');
storefrontCorruptionChecks(compact('bindings', 'prices', 'native', 'now', 'reads', 'fixturePorts', 'fixtureClock', 'offers'), $store);
echo "Native storefront catalogue corruption checks passed.\n";$nativeSuccessful=true;
