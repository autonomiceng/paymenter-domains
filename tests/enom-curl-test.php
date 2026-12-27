<?php
// Synthetic cURL only; adapted from paymenter-enom 444f31c Api/RegistrarClient.php.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api;
require __DIR__.'/native-app.php';
require __DIR__.'/Support/enom-test-counter.php';
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\ReadAdapter;
ini_set('zend.exception_ignore_args', '0');
function curl_init(): object { ++$GLOBALS['enomCurl']['inits']; return new \stdClass; }
function hrtime(bool $asNumber=false): mixed { return $GLOBALS['enomCurl']['nanoseconds']??0; }
function curl_setopt_array($handle, array $options): bool { $GLOBALS['enomCurl']['options'] = $options; return !$GLOBALS['enomCurl']['configFail']; }
function curl_exec($handle): bool
{
    $fake = &$GLOBALS['enomCurl']; $fake['calls']++;
    if ($fake['timeout']) { throw new \RuntimeException('private-token '.$fake['options'][CURLOPT_POSTFIELDS]); }
    foreach ($fake['chunks'] as $chunk) { if (($fake['options'][CURLOPT_WRITEFUNCTION])($handle, $chunk) !== strlen($chunk)) { return false; } }
    return true;
}
function curl_getinfo($handle, int $option): int { return $GLOBALS['enomCurl']['status']; }
function curl_close($handle): void { $GLOBALS['enomCurl']['closed']++; }
function resetCurl(array $overrides = []): void
{
    $GLOBALS['enomCurl'] = $overrides + ['calls' => 0, 'inits' => 0, 'closed' => 0, 'options' => [], 'chunks' => ['xml'], 'timeout' => false, 'configFail' => false, 'status' => 200,'nanoseconds'=>0];
}
callsAs(\Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer::Staff);
$transport = ReadAdapter::transport();
// A Live login the site's list doesn't name can only read its balance.
foreach ([[Environment::Test, ReadCommand::Info, ['SLD' => 'example', 'TLD' => 'com']], [Environment::Live, ReadCommand::Balance, []]] as [$environment, $command, $parameters]) {
    resetCurl();
    same('xml', $transport->send($environment, $command, $parameters, 'private-uid', 'private-token', 1200), 'Complete body');
    $options = $GLOBALS['enomCurl']['options'];
    same($environment === Environment::Live ? 'https://reseller.enom.com/interface.asp' : 'https://resellertest.enom.com/interface.asp', $options[CURLOPT_URL], 'Fixed endpoint');
    parse_str($options[CURLOPT_POSTFIELDS], $form);
    same(['Command' => $command->value, 'UID' => 'private-uid', 'PW' => 'private-token', 'ResponseType' => 'XML', ...$parameters], $form, 'Source POST form');
    foreach ([CURLOPT_POST => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_MAXREDIRS => 0, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*',
        CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_CONNECTTIMEOUT_MS => 1200, CURLOPT_TIMEOUT_MS => 1200, CURLOPT_VERBOSE => false, CURLOPT_HEADER => false,
        CURLOPT_FRESH_CONNECT => true, CURLOPT_FORBID_REUSE => true] as $key => $expected) { same($expected, $options[$key], 'Bounded transport options'); }
    same(1, $GLOBALS['enomCurl']['closed'], 'Handle closed');
}
foreach ([[0, 'uid', 'token'], [25001, 'uid', 'token'], [1200, '', 'token'], [1200, 'uid', '']] as [$timeout, $uid, $token]) {
    resetCurl();
    try { $transport->send(Environment::Test, ReadCommand::Balance, [], $uid, $token, $timeout); throw new \LogicException('Expected input guard refusal'); }
    catch (\RuntimeException) {}
    same([0, 0], [$GLOBALS['enomCurl']['inits'], $GLOBALS['enomCurl']['calls']], 'Invalid transport input never dispatches');
}
resetCurl();
$transport->send(Environment::Test, ReadCommand::Balance, [], 'uid', 'token', 25000);
same(8000, $GLOBALS['enomCurl']['options'][CURLOPT_CONNECTTIMEOUT_MS], 'Long request caps connect timeout');
same(25000, $GLOBALS['enomCurl']['options'][CURLOPT_TIMEOUT_MS], 'Long request preserves total timeout');
$sends=static fn():int=>\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\TestReservationPolicy::usage('uid')['day'];
resetCurl();$before=$sends();$transport->send(Environment::Test,ReadCommand::Balance,[],'uid','token',25000);
same([$before+1,1],[$sends(),$GLOBALS['enomCurl']['calls']],'One TEST transport send records exactly one attempt');
resetCurl();$before=$sends();$transport->send(Environment::Live,ReadCommand::Balance,[],'uid','token',25000);
same($before,$sends(),'LIVE transport sends are not counted by the TEST limit');
config(['domains.enom_test_sends_per_day'=>$before]);resetCurl();
try{$transport->send(Environment::Test,ReadCommand::Balance,[],'uid','token',25000);throw new \LogicException('Expected send limit refusal');}
catch(\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomSendRefused){}
same([0,$before],[$GLOBALS['enomCurl']['calls'],$sends()],'A limit refusal never reaches curl_exec and records nothing');
config(['domains.enom_test_sends_per_day'=>1000,'domains.provider_send_guard'=>static function():void{throw new \RuntimeException('deployment refusal');}]);resetCurl();
try{$transport->send(Environment::Test,ReadCommand::Balance,[],'uid','token',25000);throw new \LogicException('Expected send guard refusal');}
catch(\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomSendRefused){}
same([0,$before],[$GLOBALS['enomCurl']['calls'],$sends()],'A send guard refusal records no attempt');
config(['domains.provider_send_guard'=>null,'domains.enom_test_sends_per_day'=>$before+1]);
resetCurl(['timeout' => true]);
try { $transport->send(Environment::Test, ReadCommand::Balance, [], 'uid', 'token', 25000); throw new \LogicException('Expected physical failure'); }
catch (\RuntimeException) {}
same([$before+1,1],[$sends(),$GLOBALS['enomCurl']['calls']],'A failed exchange occupies the last TEST cap slot');
resetCurl();
try { $transport->send(Environment::Test, ReadCommand::Balance, [], 'uid', 'token', 25000); throw new \LogicException('Expected cap refusal'); }
catch (\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomSendRefused) {}
same([$before+1,0],[$sends(),$GLOBALS['enomCurl']['calls']],'The next read cannot reuse the occupied cap slot');
$before=$sends();
config(['domains.enom_test_sends_per_day'=>1000]);
$slow=false;
\Illuminate\Support\Facades\Event::listen(\Illuminate\Cache\Events\RetrievingKey::class,static function($event)use(&$slow):void {
    if(!$slow&&str_starts_with($event->key,'domains.enom_test.')){$slow=true;$GLOBALS['enomCurl']['nanoseconds']+=26000000000;}
});
resetCurl();try{$transport->send(Environment::Test,ReadCommand::Balance,[],'uid','token',25000);throw new \LogicException('Counter latency cannot extend a TEST read deadline');}catch(\RuntimeException){}
same(0,$GLOBALS['enomCurl']['calls'],'Counter delay beyond deadline refuses before curl_exec');
same($before+1,$sends(),'Deadline-expired TEST attempt stays counted');
foreach ([['status' => 302], ['status' => 500], ['configFail' => true], ['timeout' => true], ['chunks' => [str_repeat('x', 1048576), 'x']]] as $failure) {
    resetCurl($failure);
    try { $transport->send(Environment::Test, ReadCommand::Balance, [], 'private-uid', 'private-token', 25000); throw new \LogicException('Expected transport exception'); }
    catch (\RuntimeException $error) {
        $trace = (string) $error.print_r($error->getTrace(), true).json_encode($error->getTrace());
        expect(!str_contains($trace, 'private-token') && !str_contains($trace, 'private-uid'), 'Arguments-enabled direct exception redacted');
        same(null, $error->getPrevious(), 'Unsafe cause discarded');
    }
    expect($GLOBALS['enomCurl']['calls'] <= 1, 'No retries');
    same(1, $GLOBALS['enomCurl']['closed'], 'Failure handle closed');
}
foreach ([ReadCommand::Balance, ReadCommand::Tlds] as $command) {
    resetCurl(['chunks' => [str_repeat('x', $command->bodyLimit())]]);
    same($command->bodyLimit(), strlen($transport->send(Environment::Test, $command, [], 'uid', 'token', 25000)), 'Exact streaming boundary');
}
foreach (['synthetic-keylog', '0'] as $keylog) {
resetCurl(); putenv('SSLKEYLOGFILE='.$keylog);
try { $transport->send(Environment::Test, ReadCommand::Balance, [], 'uid', 'token', 25000); throw new \LogicException('Expected TLS guard'); }
catch (\RuntimeException) { same([0, 0], [$GLOBALS['enomCurl']['inits'], $GLOBALS['enomCurl']['calls']], 'TLS key logging refuses before dispatch'); }
putenv('SSLKEYLOGFILE');
}
echo "Enom transport: synthetic HTTPS, POST, deadline cap, streaming, no retries and redaction passed.\n";

foreach ([['command' => 'Purchase'], ['UID' => 'override'], ['Years' => 1]] as $unsafe) {
    resetCurl();
    try { $transport->send(Environment::Test, ReadCommand::Balance, $unsafe, 'uid', 'token', 25000); throw new \LogicException('Expected named parameter refusal'); }
    catch (\RuntimeException) { same([0, 0], [$GLOBALS['enomCurl']['inits'], $GLOBALS['enomCurl']['calls']], 'Direct transport rejects mutation/credential/unrelated parameters'); }
}
$nativeSuccessful=true;
