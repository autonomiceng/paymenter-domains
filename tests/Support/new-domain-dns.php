<?php
// Synthetic site DNS defaults through real checkout and owner capture; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/site-dns-default.php';

use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Models\{Account,DnsTemplate};
use Paymenter\Extensions\Servers\Domains\Registration\Execution\{AcquisitionSetup, NewDomainDns, OwnerSetup};
// Native checkout and owner forms must prove persisted payloads and provider requests together.
$nativeSuccessful=false;
$account=Account::where('server_id',$binding->serverId)->sole();
$enom=$binding->registrarKey==='enom';
$host=static fn(string $name,string $status='active',?App\Models\User $owner=null):string=>commerceHostedName($owner??$user,$name,$status);
$place=static fn(string $name)=>$enom?$new($name):$nsNew($name);
$template=DB::transaction(fn()=>DnsTemplate::create(['name'=>'Registration nameservers','enabled'=>true,
    'nameservers'=>['ns1.provider.example','ns2.provider.example'],
    'edited_by'=>$user->id,'reason'=>'Synthetic registration default']));
siteDnsFixture($template->id);
same($template->id,\Paymenter\Extensions\Servers\Domains\Management\Records\SiteDnsDefault::profile()->id,'Selected template is the site default');
if($binding->registrarKey==='namesilo'){
    $invalidName=$host(placeholderComFixtureName('template-in-zone-placeholder.com'));$outside=$template->nameservers;
    foreach([$invalidName,'ns1.'.$invalidName]as$inZone){
        DB::table('domains_dns_templates')->where('id',$template->id)->update(['nameservers'=>json_encode([$inZone,'ns2.provider.example'])]);
        $counts=[\App\Models\Order::count(),\App\Models\Invoice::count(),\App\Models\Service::count(),\Paymenter\Extensions\Servers\Domains\Models\Operation::count()];
        $calls=$registration->calls;$cart=commerceCart($user);commerceAdd($cart,$nsProduct,$invalidName);$refused=commerceCheckout($user,$cart);
        same($counts,[\App\Models\Order::count(),\App\Models\Invoice::count(),\App\Models\Service::count(),\Paymenter\Extensions\Servers\Domains\Models\Operation::count()],'In-zone default is refused before an order or payable invoice exists: '.$inZone);
        same($calls,$registration->calls,'Invalid default never reaches the registration transport');
        $refused->assertDispatched('notify',static fn($event,$params)=>($params[0]['type']??null)==='error'
            &&str_contains($params[0]['message'],'nameservers outside')&&str_contains($params[0]['message'],'before payment'));
    }
    DB::table('domains_dns_templates')->where('id',$template->id)->update(['nameservers'=>json_encode($outside)]);
}
foreach(['disable','delete'] as $change){
    try{
        DB::transaction(function()use($template,$change){$row=$template->fresh();if($change==='delete'){$row->delete();}else{$row->update(['enabled'=>false,'revision'=>$row->revision+1]);}});
        throw new RuntimeException('Expected in-use template refusal');
    }catch(DomainException $e){same(\Paymenter\Extensions\Servers\Domains\Management\Records\SiteDnsDefault::REPLACE,$e->getMessage(),'In-use refusal explains the site dependency');}
}
$registration->mode=$binding->registrarKey==='enom'?'clean':'300';$registration->calls=[];
$purchaseWire=[];$captureExchange=static function($origin,$command,$parameters,$timeout)use($exchange,&$purchaseWire){
    if(in_array($command,['Purchase','ModifyNS','registerDomain'],true)){$purchaseWire[$command]=$parameters;}
    $reply=$exchange($origin,$command,$parameters,$timeout);
    $submitted=$purchaseWire['ModifyNS']??$purchaseWire['registerDomain']??[];
    return str_replace(['ns1.provider.example','ns2.provider.example'],[$submitted['NS1']??$submitted['ns1']??'ns1.provider.example',$submitted['NS2']??$submitted['ns2']??'ns2.provider.example'],$reply);
};
$makeEngine($binding,$captureExchange);
$name=$binding->registrarKey==='enom'?'template-default.example.com':placeholderComFixtureName('template-default-placeholder.com');
// A domain alone starts where its owner can edit records: the registrar's own nameservers. Hosting that was never paid for, is suspended or ended, or is another customer's, changes nothing.
$own=$enom?[]:\Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Profiles::of('namesilo')->nameservers;$registrarOwn=['source'=>'registrar'];
$fixtureName=static fn(string $case)=>$enom?$case.'.example.com':placeholderComFixtureName($case.'-placeholder.com');
$alone=$place($host(array_reduce(['pending','suspended','cancelled'],$host,$fixtureName('template-alone')),'active',commerceUser()));
same([$own,$registrarOwn],[$alone->payload['nameservers']??null,$alone->payload['nameservers_origin']??null],'order.first-nameservers: A domain alone freezes the registrar\'s own nameservers');
if($enom){$registration->mode='defaultdns';}
$registration->query=\Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims::query($alone,$alone->domain);$engine->execute($alone->id);
same($enom?['default',null]:[null,$own],$enom?[$purchaseWire['Purchase']['UseDNS']??null,$purchaseWire['Purchase']['NS1']??null]
    :[$purchaseWire['registerDomain']['UseDNS']??null,array_values(array_intersect_key($purchaseWire['registerDomain'],['ns1'=>1,'ns2'=>1,'ns3'=>1,'ns4'=>1]))],'A domain alone is sent with the registrar\'s own nameservers');
$registration->mode=$enom?'clean':'300';$registration->calls=[];$purchaseWire=[];$makeEngine($binding,$captureExchange);
// Hosting for the name on the same order.
$both=$fixtureName('template-together');$cart=commerceCart($user);commerceAdd($cart,$enom?$native->product($tlds[0],'register'):$nsProduct,$both);
$hosting=App\Models\Product::firstWhere('slug','hosting');$cart->items()->create(['product_id'=>$hosting->id,'plan_id'=>$hosting->plans()->sole()->id,'quantity'=>1,'config_options'=>[],'checkout_config'=>['domain'=>strtoupper($both)]]);
readyCheckout($cart,$admission);
same($template->nameservers,\Paymenter\Extensions\Servers\Domains\Models\Domain::where('domain',$both)->sole()->operations()->sole()->payload['nameservers'],'A domain with hosting on the same order freezes the site template');
$op=$place($host($name));
same($template->nameservers,$op->payload['nameservers'],'A domain the customer has active hosting for freezes the site template');
$origin=['source'=>'site_default','profile_id'=>(int)$template->id,'profile_revision'=>(int)$template->fresh()->revision];
same($origin,$op->payload['nameservers_origin']??null,'Checkout retains inherited nameserver provenance for both registrars');
$registration->query=\Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims::query($op,$op->domain);
$result=$engine->execute($op->id);same('pending',$result->state,'Default registration reaches financial observation: '.$result->safe_code);$assertRetained($result,[]);
if($binding->registrarKey==='enom'){
    same(['Purchase','ModifyNS','GetDNS'],$registration->calls,'Template reuses the existing post-purchase nameserver path');
    expect(!array_key_exists('UseDNS',$purchaseWire['Purchase']),'Explicit nameservers replace registrar-default DNS at purchase');
    same('No',$purchaseWire['Purchase']['IgnoreNSFail'],'Purchase preserves IgnoreNSFail');
    same($template->nameservers,[$purchaseWire['Purchase']['NS1'],$purchaseWire['Purchase']['NS2']],'Enom receives explicit template nameservers at purchase');
    same($template->nameservers,[$purchaseWire['ModifyNS']['NS1'],$purchaseWire['ModifyNS']['NS2']],'Enom receives the template in ModifyNS');
}else{same($template->nameservers,[$purchaseWire['registerDomain']['ns1'],$purchaseWire['registerDomain']['ns2']],'NameSilo receives the template at purchase');}
$op=$place($host($fixtureName('template-choice')));
$chosen=['ns1.customer.example','ns2.customer.example'];
$registration->expectedNameservers=$chosen;
(new OwnerSetup($clock,$ports))->save($user,$op->domain_id,['nameservers'=>$chosen,'privacy'=>false]);
same($chosen,$op->fresh()->payload['nameservers'],'Finish setup customer choice replaces the template');
same(['source'=>'customer'],$op->fresh()->payload['nameservers_origin']??null,'Explicit owner setup replaces inherited provenance');
$makeEngine($binding,$captureExchange);
$registration->query=\Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims::query($op->fresh(),$op->domain);
$result=$engine->execute($op->id);same('pending',$result->state,'Customer choice reaches financial observation: '.$result->safe_code);$assertRetained($result,[]);
$wire=$purchaseWire[$binding->registrarKey==='enom'?'ModifyNS':'registerDomain'];
same($chosen,$binding->registrarKey==='enom'?[$wire['NS1'],$wire['NS2']]:[$wire['ns1'],$wire['ns2']],'Customer choice reaches the provider instead of the template');
$registration->expectedNameservers=['ns1.provider.example','ns2.provider.example'];
same([],NewDomainDns::capture('transfer',$tlds[$enom?0:1],true),'A transfer keeps its nameservers');
if($binding->registrarKey==='enom'){
    $transfer=$new('template-transfer.example.com',action:'transfer');
    expect(!array_key_exists('nameservers',$transfer->payload),'Transfer checkout has no default nameserver payload');
    same([],AcquisitionSetup::validate($transfer->domain,$transfer,[],false)['nameservers'],'Enom transfer keeps existing nameservers');
    commerceReject(fn()=>AcquisitionSetup::validate($transfer->domain,$transfer,$template->nameservers,false));
}
$equal=$place($host($fixtureName('template-equal')));
(new OwnerSetup($clock,$ports))->save($user,$equal->domain_id,['nameservers'=>$template->nameservers,'privacy'=>false]);
same(['source'=>'customer'],$equal->fresh()->payload['nameservers_origin']??null,'An explicit choice equal to the old default is still a customer choice');
commerceReject(fn()=>operationWrite($equal->fresh(),['payload'=>[...$equal->fresh()->payload,'nameservers_origin'=>$origin]]));
$op=$place($host($fixtureName('template-blank')));
siteDnsFixture(null);
same(true,$owners->present($op->domain)->setup['defaults'],'Clearing the site template preserves the captured Finish setup default');
(new OwnerSetup($clock,$ports))->save($user,$op->domain_id,['nameservers'=>[],'privacy'=>false]);
same($template->nameservers,$op->fresh()->payload['nameservers'],'Blank Finish setup retains the frozen default');
same($origin,$op->fresh()->payload['nameservers_origin']??null,'Blank Finish setup retains inherited provenance');
siteDnsFixture(null);
$op=$place($host($fixtureName('template-none')));
same([$own,$registrarOwn,true],[$op->payload['nameservers'],$op->payload['nameservers_origin'],AcquisitionSetup::ready($op)],'Without a site template hosting changes nothing: the order is ready on the registrar\'s own nameservers');
// Leave only Enom configured for its refused-change scenario; NameSilo's existing tail tests missing setup.
if($binding->registrarKey==='enom'){siteDnsFixture($template->id);}
