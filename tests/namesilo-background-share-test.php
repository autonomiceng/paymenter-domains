<?php
// Native fixture: the installed TEST reader, admitted wire, daily ledger and holding scheduler decide what background reads may send.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;
require __DIR__.'/Support/namesilo-test-activation.php';
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\{Environment,RequestBudget,RequestContext,RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingObservationWork;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\BackgroundReads;
use Paymenter\Extensions\Servers\Domains\Services\{AccountBindings,LiveReservations};
function curl_init(): object {return new \stdClass;}
function curl_setopt_array($h,array $options): bool {$GLOBALS['shareOptions']=array_replace($GLOBALS['shareOptions']??[],$options);return true;}
function curl_getinfo($h,int $option): int {return 200;}
function curl_close($h): void {}
function curl_exec($h): bool {
    $o=$GLOBALS['shareOptions'];$GLOBALS['shareSent'][]=basename(parse_url($o[CURLOPT_URL],PHP_URL_PATH));
    $body=json_encode(['request'=>['operation'=>'getAccountBalance'],'reply'=>['code'=>300,'detail'=>'success','balance'=>'123.45']]);
    return ($o[CURLOPT_WRITEFUNCTION])($h,$body)===strlen($body);
}
// A cap of 10 leaves background reads 5 calls of each UTC day.
config(['domains.namesilo_test.daily_call_cap'=>10]);
$clock=app(Clock::class);$ledger=new LiveReservations(new TestReservationPolicy,Environment::Test);$GLOBALS['shareSent']=[];
$reader=app(AccountBindings::class)->reader($binding->serverId);
$balance=static fn()=>$reader->balance(new RequestContext($binding,RequestOrigin::Background,$clock->now()->modify('+120 seconds'),new RequestBudget(5),$clock));
$d=Domain::create(['server_id'=>$server->id,'registrar_key'=>'namesilo','account_fingerprint'=>$binding->fingerprint,'user_id'=>$staff->id,
    'service_id'=>9101,'domain'=>'reserve-share.com','sld'=>'reserve-share','tld'=>'com','status'=>'active','provider_expires_at'=>'2027-12-17']);
$turn=static fn()=>app(HoldingObservationWork::class)->turn((object)['server_id'=>$server->id,'account_fingerprint'=>$binding->fingerprint],static fn()=>null);
for($i=0;$i<5;$i++){$ledger->reserve($binding);}
same('read_deferred',$turn(),'A due refresh waits once background reads used their share');
same(0,(int)HoldingObservationWork::current($d->fresh())->sole()->tries,'Waiting is not a failed read');
// The same scope holds every send inside a refresh, so one that starts below the share stops at it.
DB::table('domains_enom_live_calls')->update(['used'=>4]);
BackgroundReads::run($binding,static function()use($balance):void {$balance();$balance();});
same(['getAccountBalance'],$GLOBALS['shareSent'],'A background read group stops sending at the share');
same(5,$ledger->usage($binding)['used'],'The refused read reserves nothing');
// Checkout, staff Sync now and renewals read outside the background scope and keep the rest of the cap.
$balance();
same(['getAccountBalance','getAccountBalance'],$GLOBALS['shareSent'],'A read outside the background scope still sends');
same(6,$ledger->usage($binding)['used'],'Other work spends the half background reads left');
$nativeSuccessful=true;
