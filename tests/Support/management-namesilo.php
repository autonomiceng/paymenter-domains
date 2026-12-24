<?php
// Synthetic offline management fixture; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/transfer-completion-namesilo-fixture.php';
use Illuminate\Support\Facades\{Cache, DB, Queue};
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Management;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteFeatures;
use Paymenter\Extensions\Servers\Domains\Management\Changes\DomainManagement;
Queue::fake(); $management = new DomainManagement($readBindings, $clock, new WriteFeatures(management:true), true);
$ms = (object) ['calls'=>[], 'ns'=>['ns1.provider.example.net','ns2.provider.example.net'], 'locked'=>true, 'privacy'=>false, 'renew'=>false,
    'glue'=>[], 'ids'=>[], 'domainIds'=>[], 'profiles'=>[], 'next'=>900000, 'apply'=>true, 'fault'=>'', 'during'=>null, 'route'=>'api', 'live'=>false, 'note'=>null];
$managementExchange = static function ($origin, $cmd, $p, $timeout) use ($ms): string {
    same(0, DB::transactionLevel(), 'Management I/O outside locks');
    // OTE's batch route refuses the contact, privacy, DNS and DS calls (2026-12-16), so OTE background work sends them to /api.
    $route = !$ms->live && $ms->route === 'apibatch' && in_array($cmd, ['contactList', 'contactAdd', 'contactDomainAssociate', 'addPrivacy', 'removePrivacy',
        'dnsListRecords', 'dnsAddRecord', 'dnsUpdateRecord', 'dnsDeleteRecord', 'dnsSecListRecords', 'dnsSecAddRecord', 'dnsSecDeleteRecord'], true) ? 'api' : $ms->route;
    same('https://ote.namesilo.com/'.$route, $origin, 'Fixed origin and caller route');
    expect($timeout > 0 && $timeout <= 25000, 'Bounded wire timeout'); $ms->calls[] = [$cmd,$p];
    if ($ms->during) { $hook=$ms->during; $ms->during=null; $hook($cmd); }
    if ($ms->fault === $cmd) { return '{}'; }
    if ($ms->fault === 'large') { return str_repeat('x',1048577); }
    $reply = ['code'=>300,'detail'=>'synthetic'];
    if ($cmd === 'getDomainInfo') {
        $reply += $ms->info ?? [];
        $reply += ['created'=>'2020-01-01','expires'=>'2028-01-01','status'=>$ms->fault==='owner'?'Pending':'Active',
            'locked'=>$ms->locked?'Yes':'No', 'private'=>$ms->privacy?'Yes':'No', 'auto_renew'=>$ms->renew?'Yes':'No',
            'nameservers'=>array_map(fn($ns)=>['nameserver'=>$ns],$ms->ns), 'contact_ids'=>$ms->domainIds[$p['domain']] ?? $ms->ids];
    } elseif ($cmd === 'listRegisteredNameServers') {
        // Recorded 2026-12-22: a host with several addresses is only those addresses, one host comes without a list and none without a hosts key.
        $hosts=array_map(static fn($host,$ips)=>count($ips)>1?$ips:['host'=>$host,'ip'=>$ips[0]],array_map(strval(...),array_keys($ms->glue)),array_values($ms->glue));
        $reply=['code'=>300,'detail'=>'success']+($hosts?['hosts'=>isset($hosts[1])?$hosts:$hosts[0]]:[]);
    } elseif ($cmd === 'contactList' && !$p) {
        $rows=[]; foreach ($ms->profiles as $id=>$row) { $rows[]=$row+['contact_id'=>(string)$id,'default_profile'=>'0']; }
        $reply += ['contact'=>count($rows)===1?$rows[0]:$rows]+($ms->note===null?[]:['note'=>$ms->note]);
    } elseif ($empty = ['dnsListRecords'=>'No DNS records associated with this domain','dnsSecListRecords'=>'You have not created any DS records for this domain yet.'][$cmd] ?? null) {
        $reply['detail'] = $empty; // Recorded 2026-12-22, on any nameservers.
    } elseif ($cmd === 'contactList') {
        $reply['contact'] = ($ms->profiles[$p['contact_id']] ?? []) + ['contact_id'=>$p['contact_id'],'default_profile'=>$ms->fault==='default'?'1':'0'];
        if ($ms->fault === 'mismatch') { $reply['contact']['email']='different@example.com'; }
    } elseif ($cmd === 'contactAdd') {
        $id = (string) ++$ms->next;
        $ms->profiles[$id] = array_combine(['first_name','last_name','company','address','address2','city','state','zip','country','email','phone'],array_values($p));
        $reply['contact_id']=$id;
    } elseif ($cmd === 'addRegisteredNameServer' && isset($ms->glue[$p['new_host']])) {
        $reply = ['code'=>210,'detail'=>'Host exists']; // Recorded 2026-12-22, whatever address it has.
    } elseif ($cmd === 'deleteRegisteredNameServer' && !isset($ms->glue[$p['current_host']])) {
        $reply = ['code'=>210,'detail'=>'Host not exists'];
    } elseif (($already=match($cmd) {'removeAutoRenewal'=>$ms->renew?null:[251,'Domain is already set not to AutoRenew - No update made.'],
        'domainLock'=>$ms->locked?[252,'Domain is already Locked - No update made.']:null,'removePrivacy'=>$ms->privacy?null:[256,'Domain is already Not Private - No update made.'],default=>null})!==null) {
        $reply=array_combine(['code','detail'],$already); // Recorded 2026-12-22.
    } elseif ($ms->apply) {
        match ($cmd) {
            'changeNameServers' => $ms->ns=array_values(array_filter($p,fn($k)=>preg_match('/^ns[0-9]+$/D',$k),ARRAY_FILTER_USE_KEY)),
            'domainLock' => $ms->locked=true, 'domainUnlock' => $ms->locked=false,
            'addPrivacy' => $ms->privacy=true, 'removePrivacy' => $ms->privacy=false, 'removeAutoRenewal' => $ms->renew=false,
            'contactDomainAssociate' => $ms->domainIds[$p['domain']]=array_replace($ms->domainIds[$p['domain']] ?? $ms->ids,array_diff_key($p,['domain'=>true])),
            'addRegisteredNameServer','modifyRegisteredNameServer' => $ms->glue[$p['new_host']]=array_values(array_filter($p,fn($key)=>preg_match('/^ip[0-9]+$/D',$key),ARRAY_FILTER_USE_KEY)),
            'deleteRegisteredNameServer' => $ms->glue=array_diff_key($ms->glue,[$p['current_host']=>true]),
            'retrieveAuthCode' => null, default => throw new LogicException('Unexpected management write'),
        };
    }
    if ($ms->fault === 'lost' && !in_array($cmd,['getDomainInfo','contactList','listRegisteredNameServers'],true)) { throw new RuntimeException('Synthetic lost acknowledgement'); }
    return json_encode(['request'=>['operation'=>$cmd],'reply'=>$reply]);
};
$holding = static function ($label, bool $complete=true) use ($prepare,$reconcile,&$binding,$ms,$managementExchange,$clock,$now) {
    $clock->instant=$now; Carbon\Carbon::setTestNow($now); Carbon\CarbonImmutable::setTestNow($now);
    $original=$prepare('management-'.strtolower(str_replace('_','-',$label)));
    if ($complete) { same('succeeded',$reconcile->run($original->id)->state,'Native transfer completion establishes holding'); }
    Carbon\Carbon::setTestNow($clock->now()); Carbon\CarbonImmutable::setTestNow($clock->now());
    $ms->calls=[]; $ms->glue=[]; $ms->fault=''; $ms->apply=true; $ms->during=null; $ms->route='api';
    $ms->ns=['ns1.provider.example.net','ns2.provider.example.net']; $ms->locked=true; $ms->privacy=false; $ms->renew=false; $ms->ids=[];
    Cache::flush(); return [$original->domain()->firstOrFail(), new Management($binding,$managementExchange), $original->fresh()];
};
$seq=0; $key=static function () use (&$seq) { return hash('sha256','namesilo-management-'.++$seq); };
$submit=static fn($d,$driver,$action,$payload=[])=>$management->request($user,$d->id,$action,$payload,$key(),$driver);
$writes=static fn()=>array_values(array_filter($ms->calls,fn($row)=>!in_array($row[0],['getDomainInfo','contactList','listRegisteredNameServers'],true)));
