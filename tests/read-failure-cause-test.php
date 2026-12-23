<?php
// Native fixture: one table of read failure sources and the one fixed cause each saves. NameSilo reads go through the installed TEST
// reader, admitted wire and daily ledger; Enom reads through its read adapter and record reader. Staff read each cause.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;
require __DIR__.'/Support/namesilo-test-activation.php';
require_once __DIR__.'/Support/reserved-fixtures.php';
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\{
    AccountBinding, Environment, RequestBudget, RequestContext, RequestOrigin,
};
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts;
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementRequest;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadFailure;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\{ObservationReader as EnomRecords,ReadAdapter};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\{Environment as EnomWire,ReadCommand,Transport};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingReadRetry;
function curl_init(): object {return new \stdClass;}
function curl_setopt_array($h,array $options): bool {$GLOBALS['causeOptions']=array_replace($GLOBALS['causeOptions']??[],$options);return true;}
function curl_getinfo($h,int $option): int {return 200;}
function curl_close($h): void {}
function curl_exec($h): bool {
    $o=$GLOBALS['causeOptions'];$command=basename(parse_url($o[CURLOPT_URL],PHP_URL_PATH));
    $reply=static fn(array $fields)=>json_encode(['request'=>['operation'=>$command],'reply'=>['code'=>300,'detail'=>'success']+$fields]);
    $body=match($GLOBALS['causeWire']){
        // A good owner read whose nameservers are NameSilo's, so the record families read next.
        // $GLOBALS['causeRecord']: the one record command that fails, and its body.
        'records'=>match($command){'getDomainInfo'=>$reply(['created'=>'2020-01-01','expires'=>'2028-01-01','status'=>'Active','locked'=>'No','private'=>'No','auto_renew'=>'No',
            'nameservers'=>[['nameserver'=>'ns1.dnsowl.com'],['nameserver'=>'ns2.dnsowl.com']],'contact_ids'=>[]]),
            $GLOBALS['causeRecord'][0]??null=>$GLOBALS['causeRecord'][1],'dnsListRecords'=>$reply(['resource_record'=>[]]),default=>$reply([])},
        'refused'=>json_encode(['request'=>['operation'=>$command],'reply'=>['code'=>102,'detail'=>'Synthetic provider words']]),
        'garbled'=>'<html>Synthetic provider words</html>',
        default=>null,
    };
    return $body!==null&&($o[CURLOPT_WRITEFUNCTION])($h,$body)===strlen($body);
}
config(['domains.namesilo_test.daily_call_cap'=>10]);
$clock=app(Clock::class);$reader=app(AccountBindings::class)->reader($binding->serverId);
$context=static fn(AccountBinding $b)=>new RequestContext($b,RequestOrigin::Background,$clock->now()->modify('+120 seconds'),new RequestBudget(25),$clock,stopOnReadFailure:true);
// Holding reads stop on a failed read; what they save is ReadFailure::code and ReadFailure::detail of that failure.
$saved=static function(\Closure $read):array {
    try{$out=$read();}catch(\Throwable $e){return [ReadFailure::code($e),ReadFailure::detail($e)];}
    return [$out['failure_code']??null,$out['failure_detail']??null];
};
$calls=static fn(int $used)=>DB::table('domains_enom_live_calls')->update(['used'=>$used]);
$nameSilo=static function(string $wire)use($reader,$binding,$context,$saved):array {$GLOBALS['causeWire']=$wire;return $saved(fn()=>$reader->balance($context($binding)));};
$name=\placeholderComFixtureName('cause-placeholder.com');
$nameSiloRecords=static function(?string $command=null,?string $body=null)use($binding,$context,$saved,$name):array {
    $GLOBALS['causeWire']='records';$GLOBALS['causeRecord']=[$command,$body];
    return $saved(fn()=>app(RuntimePorts::class)->observationReader($binding)->discover(new ManagementRequest($binding,'cause-records',$name,'discovery',[]),$context($binding)));
};
// Enom: the primary read through its adapter, and the record families through its record reader, from one synthetic wire each.
$enom=new AccountBinding('enom',$binding->serverId,Environment::Test,'offline-test');
$envelope=static fn(string $command,string $rest,?string $code='540')=>'<?xml version="1.0"?><interface-response><Command>'.$command.'</Command><ErrCount>1</ErrCount><errors><Err1>'.$rest.'</Err1></errors>'.($code===null?'':'<RRPCode>'.$code.'</RRPCode>').'<Done>true</Done></interface-response>';
$enomPrimary=static function(ReadCommand $command,array $parameters,?string $body)use($enom,$context,$saved):array {
    $wire=new class($body) implements Transport {
        public function __construct(private ?string $body){}
        public function send(EnomWire $e,ReadCommand $c,#[\SensitiveParameter] array $p,#[\SensitiveParameter] string $uid,#[\SensitiveParameter] string $token,int $timeoutMs): string
        {return $this->body??throw new \RuntimeException('Synthetic provider words');}
    };
    return $saved(fn()=>(new ReadAdapter($enom,'offline-test','token',$wire))->read($command,$parameters,$context($enom)));
};
// $fault: the one record command that fails, and its reply; null for no reply. Every other command reads complete and empty.
$enomRecords=static function(string $fault,?string $faultBody)use($enom,$context,$saved,$name):array {
    $ok=['GetDomainInfo'=>'<GetDomainInfo><DomainName DomainNameID="1001">'.$name.'</DomainName><Status><Belongs-To>offline-test</Belongs-To></Status></GetDomainInfo>',
        'GetHosts'=>'<DomainServices><HostRecords>true</HostRecords></DomainServices>','GetDomainSRVHosts'=>'<srv-records></srv-records>',
        'GetDnsSec'=>'<success>true</success><DnsSecDataCount>0</DnsSecDataCount><DnsSecData><result><ResponseCode>200</ResponseCode></result></DnsSecData>'];
    $exchange=static function(string $origin,string $command,array $p,int $timeout)use($ok,$fault,$faultBody):string {
        if ($command===$fault) { return $faultBody??throw new \RuntimeException('Synthetic provider words'); }
        return '<interface-response><Command>'.$command.'</Command><ErrCount>0</ErrCount><Done>true</Done>'.($ok[$command]??'').'</interface-response>';
    };
    return $saved(fn()=>(new EnomRecords($enom,$exchange))->discover(new ManagementRequest($enom,'cause-records',$name,'discovery',[],'1001'),$context($enom),['ns1.'.$name=>'192.0.2.1']));
};
$rejected=static fn(string $command,string $code)=>$envelope($command,'Synthetic provider words',$code);
$causes=[
    'NameSilo primary refused'=>$nameSilo('refused'),'NameSilo primary no reply'=>$nameSilo('down'),'NameSilo primary unreadable'=>$nameSilo('garbled'),
    'Enom primary refused'=>$enomPrimary(ReadCommand::Balance,[],$envelope('GETBALANCE','Synthetic provider words')),'Enom primary no reply'=>$enomPrimary(ReadCommand::Balance,[],null),
    'Enom primary unreadable'=>$enomPrimary(ReadCommand::Balance,[],'Synthetic provider words'),
    'Enom primary not found'=>$enomPrimary(ReadCommand::Info,['SLD'=>'cause-placeholder','TLD'=>'com'],$envelope('GETDOMAININFO','Domain name not found',null)),
    'Enom DNS refused'=>$enomRecords('GetHosts',$rejected('GetHosts','540')),'Enom DNS no reply'=>$enomRecords('GetHosts',null),
    'Enom SRV unreadable'=>$enomRecords('GetDomainSRVHosts','malformed'),'Enom glue refused'=>$enomRecords('CheckNSStatus',$rejected('CheckNSStatus','541')),
];
// NameSilo record replies after a good owner read: its error code, or a reply we could not read.
$nameSiloError=static fn(string $command,int $code)=>json_encode(['request'=>['operation'=>$command],'reply'=>['code'=>$code,'detail'=>'Synthetic provider words']]);
foreach (['DNS'=>'dnsListRecords','DS'=>'dnsSecListRecords'] as $family=>$command) {
    $calls(0);$causes["NameSilo $family refused"]=$nameSiloRecords($command,$nameSiloError($command,280));
    $causes["NameSilo $family unreadable"]=$nameSiloRecords($command,'<html>Synthetic provider words</html>');
}
// The cap refuses before sending: on the primary read, and on a record family after a good owner read takes the last call.
$calls(10);$causes['NameSilo primary at the cap']=$nameSilo('capped');
$calls(9);$causes['NameSilo records at the cap']=$nameSiloRecords();
$failed=static fn(?string $cause)=>['read_failed',$cause];
same(['NameSilo primary refused'=>$failed('reply_code:102'),'NameSilo primary no reply'=>$failed('transport_unavailable'),'NameSilo primary unreadable'=>$failed('response_unavailable'),
    'Enom primary refused'=>$failed('reply_code:540'),'Enom primary no reply'=>$failed('transport_unavailable'),'Enom primary unreadable'=>$failed('response_unavailable'),
    'Enom primary not found'=>['domain_not_in_account',null],
    'Enom DNS refused'=>$failed('reply_code:540'),'Enom DNS no reply'=>$failed('transport_unavailable'),'Enom SRV unreadable'=>$failed('response_unavailable'),
    'Enom glue refused'=>$failed('reply_code:541'),'NameSilo DNS refused'=>$failed('reply_code:280'),'NameSilo DNS unreadable'=>$failed('response_unavailable'),
    'NameSilo DS refused'=>$failed('reply_code:280'),'NameSilo DS unreadable'=>$failed('response_unavailable'),
    'NameSilo primary at the cap'=>$failed('call_cap_reached:10'),'NameSilo records at the cap'=>$failed('call_cap_reached:10')],$causes,'Each failure source saves its one fixed cause');
expect(!str_contains(json_encode($causes),'Synthetic'),'No provider text is kept');
$lines=array_map(static fn(string $cause)=>HoldingReadRetry::reason($cause,'namesilo'),['reply_code:102','transport_unavailable','response_unavailable','call_cap_reached:1000']);
same(4,count(array_unique(array_filter($lines))),'Each cause has its own staff line');
expect(str_contains($lines[0],'NameSilo')&&str_contains($lines[0],'102'),'A refused read names the registrar and its reply code');
// The cap line stays true after the reset: it tells a past attempt, the cap and when it resets.
expect(str_contains($lines[3],'1,000 NameSilo')&&str_contains($lines[3],'00:00 UTC'),'A capped read names the cap and when it resets');
expect(str_contains((string)HoldingReadRetry::reason('reply_code:540','enom'),'Enom')&&str_contains((string)HoldingReadRetry::reason('reply_code:540','enom'),'540'),'An Enom reply code names Enom and its code');
same([null,null],[HoldingReadRetry::reason('LogicException at Client.php:42','namesilo'),HoldingReadRetry::reason('reply_code:abc','namesilo')],'Other saved details are no cause');
$nativeSuccessful=true;
