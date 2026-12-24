<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// While one registrar change runs, the rows it blocks keep their values alone and the running change says when they open.
require __DIR__.'/Support/management.php';
[$d,$driver]=$holding(placeholderComFixtureName('customer-waiting-placeholder.com'));
require __DIR__.'/Support/owner-pages.php';
app()->forgetInstance(\Paymenter\Extensions\Servers\Domains\Storefront\Storefront::class);
// Two changes the registrar refused: their rows have news of their own when the next change starts.
$refused=['lock'=>['locked'=>false],'ds_add'=>['ds'=>['key_tag'=>12345,'algorithm'=>13,'digest_type'=>2,'digest'=>str_repeat('AB',32)]]];
foreach ($refused as $action=>$input) { Illuminate\Support\Facades\Cache::flush();$state->fault='refused';same('rejected',$management->run($submit($d,$driver,$action,$input)->id,$driver)->state,'Refused: '.$action);$state->fault=''; }
Illuminate\Support\Facades\Cache::flush();$before=$owners->present($d->fresh(),true)->management;
same([true,true],[isset($before['lock']['progress']['text']),isset($before['ds']['progress']['text'])],'Both rows tell the refusal while nothing blocks them');
expect(count($before)>1,'The fixture shows more than one setting');
$op=$submit($d,$driver,'nameservers',['nameservers'=>['ns1.example.net','ns2.example.net']]);
// The registrar accepts the change but the readback does not show it yet, so the change stays unresolved and blocks every other change.
$state->apply=false; $sent=$management->run($op->id,$driver);
expect(!\Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementEvidence::resolved($sent,$d->fresh()),'The nameserver change stays unresolved: '.$sent->state);
$during=$owners->present($d->fresh(),true)->management;
expect($during['nameservers']['progress']['pending']??false,'The nameserver change is running');
same([],array_values(array_diff(array_keys($before),array_keys($during))),'No row disappears while the nameserver change runs');
$waiting=array_keys(array_filter($during,fn($section)=>$section['waiting']??false));
same([],array_values(array_diff(array_keys(array_filter($during,fn($section,$key)=>$key!=='nameservers'&&!$section['actions'],ARRAY_FILTER_USE_BOTH)),$waiting)),'Every other row without a button waits for the change');
same([],array_filter(array_intersect_key($during,array_flip($waiting)),fn($section)=>isset($section['progress'])),'A blocked row has its value alone, also after a refusal of its own');same([],array_diff(['lock','ds'],$waiting),'Both rows wait too');
same(['nameservers'],array_keys(array_filter($during,fn($section)=>isset($section['resumes']))),'Only the running change says when the others open');
$request=Illuminate\Http\Request::create('/domains/'.$d->id); $request->setUserResolver(fn()=>$user); $request->setLaravelSession(app('request')->session());
$html=(new Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedDomainController($owners))->show($request,$d->id)->render();
$page=domainPage($html);
// Nobody knows who answers while nameservers change, so neither page names a place or opens one.
require_once __DIR__.'/Support/staff-panel.php';staffPanel();$owner=Illuminate\Support\Facades\Auth::user();
$staffRow=domainPage(Livewire\Livewire::actingAs(staffUser([Paymenter\Extensions\Servers\Domains\Staff\Access\Staff::VIEW]))->test(Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain::class,['record'=>$d->id])->html())['dns'];
if($owner){Illuminate\Support\Facades\Auth::setUser($owner);}
foreach(['customer'=>$page['dns'],'staff'=>$staffRow]as$who=>$row){same([Paymenter\Extensions\Servers\Domains\Presentation\State::Checking->value,[],[]],[$row['state'],$row['places'],$row['actions']],'The DNS records row waits for the nameserver change: '.$who);}
// Auto-renew has a row of its own. SRV, DS, glue and privacy show only in some states (DomainSheet).
$shown=array_values(array_diff($waiting,['auto_renew_off','srv','ds','glue','privacy']));expect($shown!==[],'Blocked rows are on the page');
foreach ($shown as $key) { same([null,false],[$page[$key]['opens'],str_contains($page[$key]['text'],$during['nameservers']['resumes'])],'A blocked row has no button, no ticket and no line of its own: '.$key); }
expect(str_contains($page['nameservers']['text'],$during['nameservers']['resumes']),'The running change says when the others open');
$lower=new ReflectionMethod(\Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains::class,'lowerKeepingAcronyms');
foreach (['DNS records'=>'DNS records','WHOIS privacy'=>'WHOIS privacy','DNSSEC'=>'DNSSEC','Transfer lock'=>'transfer lock','Nameservers'=>'nameservers'] as $label=>$want) { same($want,$lower->invoke(null,$label),'Waiting label keeps acronyms: '.$label); }
// Unsupported settings are filtered before pending work makes supported rows wait.
$limitedPorts=new \Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerPorts(static fn($binding)=>new class($binding,static fn()=>throw new LogicException('No provider I/O')) extends Paymenter\Extensions\Servers\Domains\Contracts\ManagementProtocol {
    public function capabilities(): Paymenter\Extensions\Servers\Domains\Data\Capabilities {
        return new Paymenter\Extensions\Servers\Domains\Data\Capabilities($this->binding,
            array_fill_keys(['nameservers','contacts'],new Paymenter\Extensions\Servers\Domains\Data\Capability(Paymenter\Extensions\Servers\Domains\Data\Support::Supported))
            +['lock'=>new Paymenter\Extensions\Servers\Domains\Data\Capability(Paymenter\Extensions\Servers\Domains\Data\Support::Unsupported)]);
    }
    public function validate(string $action,array $payload,string $name):array {return $payload;}
    public function prepare(\Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementRequest $r,Paymenter\Extensions\Servers\Domains\Data\RequestContext $c):array {throw new LogicException('No I/O');}
    public function observe(\Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementRequest $r,Paymenter\Extensions\Servers\Domains\Data\RequestContext $c):\Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementResult {throw new LogicException('No I/O');}
    protected function apply(\Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementRequest $r,Paymenter\Extensions\Servers\Domains\Data\RequestContext $c):\Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementResult {throw new LogicException('No I/O');}
    protected function readCommands():array {return [];}
    protected function validateRead(string $command,array $parameters):void {throw new LogicException('No I/O');}
    protected function writeCommand(string $action):string {throw new LogicException('No I/O');}
    protected function origin(Paymenter\Extensions\Servers\Domains\Data\RequestContext $c, string $command):string {throw new LogicException('No I/O');}
});
$limited=new \Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains($clock,$limitedPorts,$management,$ownerBilling);
$dto=$limited->present($d->fresh(),true);
expect(!isset($dto->management['lock']),'An unsupported lock has no DTO row while nameservers are pending');
same([true,true],[$dto->management['contacts']['waiting']??false,isset($dto->management['nameservers']['resumes'])],'A supported contacts row still waits, and the running change says so');
$html=(new Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedDomainController($limited))->show($request,$d->id)->render();$dom=storefrontDom($html);
same(0,$dom->query('//*[@id="lock"]')->length,'The unsupported lock is absent from rendered rows');
same(1,$dom->query('//*[@id="nameservers"]//*[@data-management-waiting]')->length,'The running change renders the one line');
$nativeSuccessful=true; echo "Customer rows during a pending change passed.\n";
