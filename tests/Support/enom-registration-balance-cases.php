<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use App\Models\Currency;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer;
use Paymenter\Extensions\Servers\Domains\Data\RequestOrigin;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\TestReservationPolicy;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomSendRefused;
use function Paymenter\Extensions\Servers\Domains\Registrars\Enom\resetWire;
require __DIR__.'/enom-test-sales-fixture.php';
$reader=$bindings->reader($server->id,true);$generalReader=$bindings->reader($server->id);
$unpaidOp=Domain::where('domain','unpaid-test-placeholder.com')->sole()->operations()->sole();
$op=Domain::where('domain','paid-test-placeholder.com')->first()?->operations()->sole();
config(['domains.enom_test_sends_per_day'=>0]);same('Our Enom test call limit is 0, so no test requests are sent. Raise it with Edit on API calls.',TestReservationPolicy::facts('test-uid'),'Zero limit wording is accurate');$beforeCalls=count($GLOBALS['enomWire']['forms']);$beforeUsed=enomTestSendCount();
$balanceBeforeRefusal=fixtureBalance((int) $server->id);
$capRead=static fn()=>requestContext($binding, CallConsumer::Registration, $clock, 25, 1, origin: RequestOrigin::Interactive, limiter: Runtime::limiter());
try{\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\BalanceReads::read($reader,$capRead(),'manual');throw new LogicException('Zero cap must refuse');}catch(EnomSendRefused){}
same((array)$balanceBeforeRefusal,(array)fixtureBalance((int) $server->id),'A local cap refusal preserves reviewed USD balance evidence');
same($beforeUsed,enomTestSendCount(),'Zero cap does not increment');same($beforeCalls,count($GLOBALS['enomWire']['forms']),'Zero cap refuses before transport send');
$clock->at=$clock->at->modify('+61 seconds');Carbon\Carbon::setTestNow($clock->now());Carbon\CarbonImmutable::setTestNow($clock->now());Cache::flush();
$beforeCalls=count($GLOBALS['enomWire']['forms']);$evidenceBefore=array_intersect_key((array)$balanceBeforeRefusal,array_flip(['amount','currency','source','attempted_at','read_at','last_error_code']));
Livewire::actingAs($staff)->test(Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount::class,['account'=>$server->id])
    ->callAction('checkBalance')->assertNotified(\Filament\Notifications\Notification::make()->danger()->title(\Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount::BALANCE_UNCHECKED)->body('Our Enom test call limit is 0, so no test requests are sent. Raise it with Edit on API calls.'));
same($beforeCalls,count($GLOBALS['enomWire']['forms']),'Staff Refresh now honors the exhausted cap before transport');
$evidenceAfter=fixtureBalance((int) $server->id);
same($evidenceBefore,array_intersect_key((array)$evidenceAfter,array_flip(['amount','currency','source','attempted_at','read_at','last_error_code'])),'Staff cap refusal preserves the prior successful USD evidence');
config(['domains.enom_test_sends_per_day'=>'50']);same('Our Enom test call limits aren’t valid, so no test requests are sent. Set them with Edit on API calls.',TestReservationPolicy::facts('test-uid'),'Non-integer limit wording says who fixes it');
$beforeCalls=count($GLOBALS['enomWire']['forms']);$beforeUsed=enomTestSendCount();
try{\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\BalanceReads::read($reader,$capRead(),'manual');throw new LogicException('Non-integer cap must refuse');}catch(EnomSendRefused){}
same($beforeUsed,enomTestSendCount(),'Non-integer cap refuses without increment');same($beforeCalls,count($GLOBALS['enomWire']['forms']),'Non-integer cap refuses before transport send');
config(['domains.enom_test_sends_per_day'=>500]);
$clock->at=$clock->at->modify('+61 seconds');Carbon\Carbon::setTestNow($clock->now());Carbon\CarbonImmutable::setTestNow($clock->now());Cache::flush();
$beforeCalls=count($GLOBALS['enomWire']['forms']);$beforeUsed=enomTestSendCount();$faultFacts=TestReservationPolicy::facts('test-uid');$counterFault=true;
$real=\Illuminate\Support\Facades\RateLimiter::getFacadeRoot();$mock=Mockery::mock($real);
$mock->shouldReceive('hit')->once()->andReturnUsing(static function()use(&$counterFault){$counterFault=false;throw new RuntimeException('Synthetic counter error');});
\Illuminate\Support\Facades\RateLimiter::swap($mock);
Livewire::actingAs($staff)->test(Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount::class,['account'=>$server->id])
    ->callAction('checkBalance')->assertNotified(\Filament\Notifications\Notification::make()->danger()->title(\Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount::BALANCE_UNCHECKED)->body($faultFacts));
\Illuminate\Support\Facades\RateLimiter::swap($real);expect(!$counterFault,'Synthetic counter error reached the send limit');same($beforeUsed,enomTestSendCount(),'Counter write error admits no attempt');same($beforeCalls,count($GLOBALS['enomWire']['forms']),'Counter error refuses before transport');

$nativeSuccessful=true;
