<?php
// Synthetic port exchanges only. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\{
    AccountBinding, Environment, RequestOrigin, Support,
};
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementRequest;
use Paymenter\Extensions\Servers\Domains\Management\Records\OwnerRecordInput;
use Paymenter\Extensions\Servers\Domains\Presentation\DsState;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Management;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\{ManagementInput, ManagementRead};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\{ReadCommand, ResponseParser};
$clock = new class implements Clock {
    public DateTimeImmutable $instant;
    public function __construct() { $this->instant=new DateTimeImmutable('2026-11-04T12:00:00+00:00'); }
    public function now(): DateTimeImmutable { return $this->instant; }
};
$binding = new AccountBinding('namesilo', 1, Environment::Test, 'synthetic-account');
$foreign = new AccountBinding('namesilo', 2, Environment::Test, 'synthetic-other');
$row=['key_tag'=>123, 'algorithm'=>13, 'digest_type'=>2, 'digest'=>str_repeat('AB',32)];
$sibling=array_replace($row, ['key_tag'=>456]);
$state=(object)['rows'=>[$sibling], 'fault'=>'', 'calls'=>[], 'during'=>null];
$exchange=static function($origin,$cmd,$p,$timeout)use($state):string {
    same('https://ote.namesilo.com/api', $origin, 'Injected test route only');
    same(['domain'=>'child.example'], $p, 'Every DS/ownership read binds exact domain');
    expect($timeout>0 && $timeout<=25000, 'Read deadline remains bounded');
    $state->calls[]=$cmd;
    if ($state->during) { $f=$state->during; $state->during=null; $f(); }
    $reply=['code'=>300, 'detail'=>'synthetic'];
    if ($cmd==='getDomainInfo') { $reply+=['created'=>'2020-01-01', 'expires'=>'2028-01-01', 'status'=>'Active', 'locked'=>'Yes', 'private'=>'No', 'auto_renew'=>'No',
        'nameservers'=>[['nameserver'=>'ns1.provider.example'],['nameserver'=>'ns2.provider.example']]]; }
    elseif ($cmd==='dnsSecListRecords') {
        if ($state->fault!=='missing') { $reply['ds_record']=$state->rows; }
        if ($state->fault==='partial') { $reply['more']=true; }
    } else { throw new RuntimeException('No mutation grant in read-only fixture'); }
    return json_encode(['request'=>['operation'=>$cmd], 'reply'=>$reply], JSON_THROW_ON_ERROR);
};
$reject=static function(callable $f):void { try { $f(); } catch (DomainException|InvalidArgumentException) { return; } throw new RuntimeException('Expected DS refusal'); };
$context=static fn($b=null)=>requestContext($b??$binding, CallConsumer::Staff, $clock, 60, 10, origin: RequestOrigin::Interactive);
$driver=new Management($binding,$exchange);
same(Support::Supported,$driver->capabilities()->get('ds')->support,'NameSilo takes DS changes');
$request=new ManagementRequest($binding,'ds-request','child.example','ds_add',['ds'=>$row]);
$plan=$driver->plan($request,$context());
same([['action'=>'ds_add','input'=>['ds'=>$row]]],$plan['steps'],'One exact tuple gets one ordinary child grant');
same(['state'=>'complete','records'=>[$sibling]],$plan['preimage'],'The plan keeps the list it was made on');
$step=new ManagementRequest($binding,'ds-request','child.example','ds_add',['ds'=>$row],sequence:['preimage'=>$plan['preimage']]);
same(['ds'=>$row],$driver->prepare($step,$context()),'Fresh unchanged baseline prepares the exact step');
expect(!$driver->observe($step,$context())->confirmed,'Unchanged read is never add proof');
$state->rows=[$row,$sibling];
expect($driver->observe($step,$context())->confirmed,'Independent complete exact delta confirms add');
$state->rows=[$row];
expect(!$driver->observe($step,$context())->confirmed,'Sibling loss cannot complete');
$state->rows=[$sibling]; $state->fault='missing';
$reject(fn()=>$driver->plan($request,$context()));
$state->fault='partial'; $reject(fn()=>$driver->plan($request,$context()));
expect(!$driver->observe($step,$context())->confirmed,'Partial readback remains pending');
$state->fault='';
// A registry that takes public keys: the rows NameSilo holds have no digest.
$state->rows=[array_diff_key($sibling,['digest'=>true])];
foreach (['ds_add','ds_delete'] as $action) {
    try { $driver->plan(new ManagementRequest($binding,'ds-keys','child.example',$action,['ds'=>$row]),$context()); throw new RuntimeException('Key records admitted '.$action); }
    catch (DomainException $e) { same(DsState::KEY_RECORDS,$e->getMessage(),'Key records are refused with the next step'); }
}
$state->rows=[$row];
$delete=new ManagementRequest($binding,'ds-delete','child.example','ds_delete',['ds'=>$row]);
$reject(fn()=>$driver->plan($delete,$context()));
$delete=new ManagementRequest($binding,'ds-delete','child.example','ds_delete',['ds'=>$row,'confirm_last_delete'=>true]);
$last=$driver->plan($delete,$context());
$delete=new ManagementRequest($binding,'ds-delete','child.example','ds_delete',$delete->payload(),sequence:['preimage'=>$last['preimage']]);
$state->rows=[];
expect($driver->observe($delete,$context())->confirmed,'Final deletion requires independently read explicit empty list');
$state->fault='missing'; expect(!$driver->observe($delete,$context())->confirmed,'Missing is never confirmed empty'); $state->fault='';
$state->rows=[$row,$sibling];
$reject(fn()=>$driver->observe($step,$context($foreign)));
$wrong=new ManagementRequest($foreign,'ds-request','child.example','ds_add',['ds'=>$row],sequence:['preimage'=>$plan['preimage']]);
$reject(fn()=>$driver->observe($wrong,$context()));
$reject(fn()=>$driver->prepare($step,$context()));
// Each registrar takes its own list. A record already there can always be removed.
foreach ([[13,2,true],[8,1,true],[15,2,false],[16,2,false],[13,4,false],[6,2,null],[13,3,null]] as [$algorithm,$type,$enom]) {
    $in=['ds'=>['key_tag'=>'7','algorithm'=>(string)$algorithm,'digest_type'=>(string)$type,'digest'=>str_repeat('ab',[1=>20,2=>32,3=>32,4=>48][$type])]];
    foreach (['enom'=>$enom===true,'namesilo'=>$enom!==null] as $registrar=>$taken) {
        $calls=[fn()=>OwnerRecordInput::payload('ds_add',$in,'child.example',$registrar),
            fn()=>$registrar==='enom'?ManagementInput::validate('ds_add',$in,'child.example'):$driver->validate('ds_add',$in,'child.example')];
        foreach ($calls as $call) { if ($taken) { $call(); } else { $reject($call); } }
    }
}
same(['key_tag'=>7,'algorithm'=>6,'digest_type'=>2,'digest'=>$row['digest']],$driver->validate('ds_delete',['ds'=>['key_tag'=>'7','algorithm'=>'6']+$row],'child.example')['ds'],'An older record can be removed');
$xml=static fn($s)=>'<interface-response><Command>GetDnsSec</Command><ErrCount>0</ErrCount><Done>true</Done>'.$s.'</interface-response>';
$parser=new ResponseParser;
$empty='<success>true</success><DnsSecDataCount>0</DnsSecDataCount><DnsSecData><result><ResponseCode>200</ResponseCode></result></DnsSecData>';
same([],ManagementRead::records($parser->parse(ReadCommand::Ds,$xml($empty)),'ds'),'Enom explicit empty inventory remains readable');
$reject(fn()=>ManagementRead::records($parser->parse(ReadCommand::Ds,$xml('')),'ds'));
same(ManagementInput::ds($row),ManagementInput::validate('ds_add',['ds'=>$row],'child.example')['ds'],'Enom DS accepts its existing payload');
echo "DS sequence port and paired Enom contract passed\n";
