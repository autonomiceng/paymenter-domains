<?php
// NameSilo DNS through the shared owner and staff records editor. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/management-namesilo.php';
require __DIR__.'/owner-pages.php';
require __DIR__.'/staff-panel.php';
require_once __DIR__.'/dns-page-forms.php';
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth,Cache};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Http\Controllers\{OwnedDomainController,OwnerActionController};
use Paymenter\Extensions\Servers\Domains\Http\FormKeys;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Management;
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementForms;
use Paymenter\Extensions\Servers\Domains\Management\Records\DnsRecord;
use Paymenter\Extensions\Servers\Domains\Data\NameserverEvidence;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationProjection;
use Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\OwnerSetup;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{DomainManagement, OwnerPorts};
staffPanel();storefrontViews();
$wire=(object)['records'=>[],'writes'=>[],'fault'=>'','next'=>0,'ds'=>[],'answer'=>null];
$dnsExchange=static function($origin,$cmd,$p,$timeout)use($wire,$managementExchange):string {
    if(!str_starts_with($cmd,'dns')){return $managementExchange($origin,$cmd,$p,$timeout);}
    $reply=['code'=>300,'detail'=>'synthetic'];
    if($cmd==='dnsListRecords'){
        if($wire->fault==='down'){throw new RuntimeException('Synthetic unread DNS list');}
        if($wire->fault!=='missing'){$reply['resource_record']=array_map(fn($r)=>['record_id'=>$r['record_id'],'type'=>$r['type'],'host'=>($r['name']==='@'?'':$r['name'].'.').$p['domain'],'value'=>$r['address'],'ttl'=>$r['ttl'],'distance'=>$r['mx_pref']],$wire->records);}
    }elseif($cmd==='dnsSecListRecords'){ // Recorded 2026-12-22: no list without records, and other field names than the documentation's.
        $reply=$wire->ds?$reply+['ds_record'=>$wire->ds]:['code'=>300,'detail'=>'You have not created any DS records for this domain yet.'];
    }else{
        $wire->writes[]=$cmd;$old=null;
        if($answer=$wire->answer?->__invoke($cmd)){return is_string($answer)?$answer:json_encode(['request'=>['operation'=>$cmd],'reply'=>$answer],JSON_THROW_ON_ERROR);}
        if(str_starts_with($cmd,'dnsSec')){
            $row=['keyTag'=>(string)$p['keyTag'],'algorithm'=>(string)$p['alg'],'digestType'=>(string)$p['digestType'],'digest'=>$p['digest']];
            $wire->ds=$cmd==='dnsSecAddRecord'?[...$wire->ds,$row]:array_values(array_filter($wire->ds,fn($r)=>$r!==$row));
            return json_encode(['request'=>['operation'=>$cmd],'reply'=>$reply],JSON_THROW_ON_ERROR);
        }
        foreach($wire->records as $i=>$r){if($r['record_id']===($p['rrid']??null)){$old=$r;unset($wire->records[$i]);}}
        if($cmd!=='dnsDeleteRecord'){$id='made'.(++$wire->next);$reply['record_id']=$id;
            $wire->records[]=['name'=>$p['rrhost']===''?'@':$p['rrhost'],'type'=>$p['rrtype']??$old['type'],'address'=>$p['rrvalue'],'mx_pref'=>$p['rrdistance']??10,'record_id'=>$id,'ttl'=>$p['rrttl']];}
        $wire->records=array_values($wire->records);
        if($wire->fault==='lost'){throw new RuntimeException('Synthetic lost DNS response');}
    }
    return json_encode(['request'=>['operation'=>$cmd],'reply'=>$reply],JSON_THROW_ON_ERROR);
};
$a=['name'=>'@','type'=>'A','address'=>'192.0.2.1','mx_pref'=>10,'record_id'=>'original','ttl'=>300];
$txt=['name'=>'@','type'=>'TXT','address'=>'v=spf1 -all','mx_pref'=>10,'record_id'=>'text','ttl'=>3600];
$caa=['name'=>'@','type'=>'CAA','address'=>'0:issue:ca.example.com','mx_pref'=>10,'record_id'=>'opaque','ttl'=>600];
$srv=['name'=>'_sip._tcp','type'=>'SRV','address'=>'5:5060:sip.example.com.','mx_pref'=>20,'record_id'=>'service','ttl'=>900];
$savedSrv=array_replace($srv,['mx_pref'=>10])+['priority'=>20,'weight'=>5,'port'=>5060,'target'=>'sip.example.com.']; // As the inventory reads it.
$cname=['name'=>'www','type'=>'CNAME','address'=>'example.net.','mx_pref'=>10,'ttl'=>7207];
$driver=null;$ports=new OwnerPorts(function($b)use(&$driver){return $driver;});$owners=new OwnedDomains($clock,$ports,$management);
app()->instance(OwnerPorts::class,$ports);app()->instance(OwnedDomains::class,$owners);app()->instance(DomainManagement::class,$management);
$staff=staffUser([Staff::VIEW,'admin.domains.manage']);Auth::setUser($staff);
$session=app('request')->session();$session->put('_token','owner-csrf');
$controller=new OwnerActionController($owners,new OwnerSetup($clock,$ports),new TransferInputs($clock,new Refunds($clock)),$management,$ports);
$request=function()use(&$d,$user,$session):Request {$r=Request::create('/domains/'.$d->id);$r->setUserResolver(fn()=>$user);$r->setLaravelSession($session);return $r;};
[,$dnsOpen,$dnsSend,$dnsKey]=dnsPageForms($owners,$management,$ports,$session,$user,static function()use(&$d){return $d;});
$page=function()use(&$d,$owners,$request){storefrontViews();return storefrontDom((new OwnedDomainController($owners))->show($request(),$d->id)->render());};
$text=fn($node)=>trim(preg_replace('/\s+/u',' ',$node?->textContent??''));
$section=function()use(&$d,$owners){return $owners->present($d->fresh())->management['dns']??null;};
$form=fn()=>array_map(fn($row,$i)=>DnsRecord::row($row)+['_source'=>(string)$i],$section()['records'],array_keys($section()['records']));
$post=function(array $rows)use(&$d,$management,$ports,$user,$section){return (new ManagementForms($management,$ports))->submit($user,$d->fresh(),'dns',['confirmed'=>'1','records'=>$rows,'preimage_digest'=>$section()['digest']],bin2hex(random_bytes(32)));};
$setup=function(string $label,array $rows,array $nameservers=['NS1.DNSOWL.COM.','ns2.dnsowl.com','ns3.dnsowl.com'])use($holding,&$binding,$wire,$dnsExchange,&$driver,&$d,$ms,$clock) {
    [$d]=$holding($label);
    $ms->ns=$nameservers;$d->observation=ObservationProjection::recordNameservers($d,NameserverEvidence::observed($nameservers,'namesilo_domain_info',$clock->now()));$d->save();
    $wire->records=$rows;$wire->writes=[];$wire->fault='';$wire->answer=null;$driver=new Management($binding,$dnsExchange);
};
$staffPage=function()use(&$d,$staff){return Livewire::actingAs($staff)->test(ViewDomain::class,['record'=>$d->id]);};
// $counts: the verified changes and, while some are left, the total after them.
$progress=function($op,array $counts,bool $warning=false)use(&$d,$owners,$request,$page,$text,$staffPage):void {
    $row=(new OwnedDomainController($owners))->status($request(),$d->id)->getData(true)['dns']??null;$told=\Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementProgress::for($d->fresh())['dns'];
    preg_match_all('/\d+/',$told['text'],$numbers);
    same([[$op->id,...$counts],$op->id,count($counts)===2],[array_map('intval',$numbers[0]),$told['id'],$told['pending']],'Staff read the request number and counts, and the request stays open while changes are left');
    same([$told['words'],0],[$row['text']??null,preg_match('/#|\d/',$row['text']??'')],'Owner polling gets the words alone, with no request number');$want=$row['text'];
    same($warning,($row['tone']??null)==='warning','Amber only where a person must act');
    $status=$page()->query('//li[@id="dns"]//*[@role="status"]')->item(0);same($want,$text($status),'Owner page shows the same words');
    same($warning,str_contains((string)$status?->getAttribute('class'),'domains-tone-text-warn'),'Owner tone matches');
    $staff=$staffPage();same([$told,array_diff_key($told,['text'=>true,'words'=>true])],[$staff->instance()->managementProgress()['dns'],array_diff_key($row,['text'=>true])],'Staff and owner share every other progress fact');
    expect(str_contains(html_entity_decode($staff->html(),ENT_QUOTES|ENT_HTML5),$told['text']),'Staff page shows the request number and counts');
};
$latest=function()use(&$d){return $d->operations()->where('action','dns')->orderByDesc('id')->first();};
$drive=function()use($latest,$management,&$driver){$op=$latest();for($i=0;$i<4&&$op->fresh()->state==='queued';$i++){Cache::flush();$management->run($op->id,$driver);}return $op->fresh();};
$refusing=fn(string $refused,array|string $reply)=>fn(string $cmd)=>$cmd===$refused?$reply:null;
$beside=['code'=>280,'detail'=>'Cannot add or modify a record if an A, AAAA, MX, TXT, SRV, CAA with the same host already exists.'];
