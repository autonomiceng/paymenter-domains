<?php
// Native fixture: a failed read through the installed NameSilo TEST reader, admitted wire and daily ledger, or the Enom read adapter,
// keeps one fixed cause, and staff read it.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;
require __DIR__.'/Support/namesilo-test-activation.php';
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,Environment,RequestBudget,RequestContext,RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\ReadAdapter;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\{Environment as EnomWire,ReadCommand,Transport};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingReadRetry;
use Paymenter\Extensions\Servers\Domains\Services\{AccountBindings,ReadFailure};
function curl_init(): object {return new \stdClass;}
function curl_setopt_array($h,array $options): bool {$GLOBALS['causeOptions']=array_replace($GLOBALS['causeOptions']??[],$options);return true;}
function curl_getinfo($h,int $option): int {return 200;}
function curl_close($h): void {}
function curl_exec($h): bool {
    $o=$GLOBALS['causeOptions'];$command=basename(parse_url($o[CURLOPT_URL],PHP_URL_PATH));
    $body=match($GLOBALS['causeWire']){
        'refused'=>json_encode(['request'=>['operation'=>$command],'reply'=>['code'=>110,'detail'=>'Synthetic provider words']]),
        'garbled'=>'<html>Synthetic provider words</html>',
        default=>null,
    };
    return $body!==null&&($o[CURLOPT_WRITEFUNCTION])($h,$body)===strlen($body);
}
config(['domains.namesilo_test.daily_call_cap'=>10]);
$clock=app(Clock::class);$reader=app(AccountBindings::class)->reader($binding->serverId);
// Holding reads stop on a failed read; what they save is ReadFailure::detail of that failure.
$failure=static function(string $wire)use($reader,$binding,$clock):?string {
    $GLOBALS['causeWire']=$wire;
    try{$reader->balance(new RequestContext($binding,RequestOrigin::Background,$clock->now()->modify('+120 seconds'),new RequestBudget(5),$clock,stopOnReadFailure:true));}
    catch(\Throwable $e){same('read_failed',ReadFailure::code($e),'A '.$wire.' read is a failed read');return ReadFailure::detail($e);}
    throw new \LogicException('Expected a failed read.');
};
$causes=['refused'=>$failure('refused'),'down'=>$failure('down'),'garbled'=>$failure('garbled')];
DB::table('domains_enom_live_calls')->update(['used'=>10]);
$causes['capped']=$failure('capped');
same(['refused'=>'reply_code:110','down'=>'transport_unavailable','garbled'=>'response_unavailable','capped'=>'call_cap_reached:10'],$causes,'Each failed read keeps its one fixed cause');
expect(!str_contains(json_encode($causes),'Synthetic'),'No provider text is kept');
$lines=array_map(static fn(string $cause)=>HoldingReadRetry::reason($cause,'namesilo'),$causes);
same(4,count(array_unique(array_filter($lines))),'Each cause has its own staff line');
expect(str_contains($lines['refused'],'NameSilo')&&str_contains($lines['refused'],'110'),'A refused read names the registrar and its reply code');
expect(str_contains($lines['capped'],'10 ')&&str_contains($lines['capped'],'00:00 UTC'),'A capped read names the cap and when it resets');
// Enom primary reads keep the same causes from its own adapter; a not-found reply keeps its own reason.
$enom=new AccountBinding('enom',$binding->serverId,Environment::Test,'offline-test');
$enomFailure=static function(ReadCommand $command,array $parameters,?string $body)use($enom,$clock):array {
    $wire=new class($body) implements Transport {
        public function __construct(private ?string $body){}
        public function send(EnomWire $e,ReadCommand $c,#[\SensitiveParameter] array $p,#[\SensitiveParameter] string $uid,#[\SensitiveParameter] string $token,int $timeoutMs): string
        {return $this->body??throw new \RuntimeException('Synthetic provider words');}
    };
    try{(new ReadAdapter($enom,'offline-test','token',$wire))->read($command,$parameters,new RequestContext($enom,RequestOrigin::Background,$clock->now()->modify('+120 seconds'),new RequestBudget(5),$clock,stopOnReadFailure:true));}
    catch(\Throwable $e){return [ReadFailure::code($e),ReadFailure::detail($e)];}
    throw new \LogicException('Expected a failed read.');
};
$envelope=static fn(string $command,string $rest)=>'<?xml version="1.0"?><interface-response><Command>'.$command.'</Command><ErrCount>1</ErrCount><errors><Err1>'.$rest.'</Err1></errors>'.($rest==='Domain name not found'?'':'<RRPCode>540</RRPCode>').'<Done>true</Done></interface-response>';
same([['read_failed','reply_code:540'],['read_failed','transport_unavailable'],['read_failed','response_unavailable'],['domain_not_in_account',null]],
    [$enomFailure(ReadCommand::Balance,[],$envelope('GETBALANCE','Synthetic provider words')),$enomFailure(ReadCommand::Balance,[],null),
        $enomFailure(ReadCommand::Balance,[],'Synthetic provider words'),$enomFailure(ReadCommand::Info,['SLD'=>'cause-placeholder','TLD'=>'com'],$envelope('GETDOMAININFO','Domain name not found'))],
    'An Enom read keeps its reply code, no reply or an unusable reply; not found stays its own reason');
expect(str_contains((string)HoldingReadRetry::reason('reply_code:540','enom'),'Enom')&&str_contains((string)HoldingReadRetry::reason('reply_code:540','enom'),'540'),'An Enom reply code names Enom and its code');
same([null,null],[HoldingReadRetry::reason('LogicException at Client.php:42','namesilo'),HoldingReadRetry::reason('reply_code:abc','namesilo')],'Other saved details are no cause');
$nativeSuccessful=true;
