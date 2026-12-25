<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Synthetic native nameserver page evidence.
declare(strict_types=1);
require __DIR__.'/Support/nameserver-pages.php';
use Illuminate\Support\Facades\{Auth,Cache,DB};
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions;
use Paymenter\Extensions\Servers\Domains\Data\NameserverEvidence;
use Paymenter\Extensions\Servers\Domains\Money\Native\HoldingNativeLocks;
[$d,$driver]=$holding('nameserver-overflow-placeholder.com',NameserverEvidence::observed(['ns1.example.net','ns2.example.net'],'enom_getdns',$clock->now()));
Auth::setUser($viewer);
$change=$submit($d,$driver,'nameservers',['nameservers'=>['ns7.example.net','ns8.example.net']]);
same('succeeded',$management->run($change->id,$driver)->state,'Real confirmed nameservers seed overflow');
Cache::flush();$lock=$submit($d,$driver,'lock',['locked'=>false]);
same('succeeded',$management->run($lock->id,$driver)->state,'Real confirmed lock seeds overflow');
same('refreshed',$observer->run($d->id),'Current observation seeds overflow');
$confirmedLock=$d->fresh()->observation['sections']['lock'];
$history($d,$driver,'Unsent operation retires without registrar work');
same('refreshed',$observer->run($d->id),'Observation still runs after history exceeds the reconstruction bound');
same(['ns7.example.net','ns8.example.net'],DomainDecisions::for($d->fresh())['Nameservers']['value'],'History overflow preserves confirmed staff nameservers');
same(['ns7.example.net','ns8.example.net'],\Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains::storedNameservers($d->fresh()),'History overflow preserves shared registrar evidence');
expect(isset($owners->present($d->fresh())->management['nameservers']['actions']['nameservers']),'A long history keeps the forms open');
$lockOverflow=$d->fresh()->observation;
foreach (['matched'=>null,'account_fingerprint'=>str_repeat('f',64)] as $field=>$value) {
    $saved=$lockOverflow;
    if ($field!=='matched') { $saved['sections']['lock'][$field]=$value; }
    $d->fresh()->update(['observation'=>$saved]);
    for ($cycle=0;$cycle<2;$cycle++) {
        $overflowFlag($d,'lock','locked',$cycle===0&&$field!=='matched','Overflow lock '.$field.' cycle '.$cycle);
        $clock->instant=$clock->now()->modify('+61 seconds'); // Separate scheduled turns share a minute budget.
        same('refreshed',$observer->run($d->id),'Repeated overflow lock sync '.$field);
        $overflowFlag($d,'lock','locked',false,'The newest confirmed change restores the lock after a sync '.$field.' cycle '.$cycle);
    }
}
$d->fresh()->update(['observation'=>$lockOverflow]);
$clock->instant=$clock->now()->modify('+1 day');
$missing=$d->fresh()->observation; unset($missing['sections']['nameservers']);
$d->fresh()->update(['observation'=>$missing]);
same('refreshed',$observer->run($d->id),'Overflow without a saved section completes');
$pages($d,['ns7.example.net','ns8.example.net'],'Without a saved section too');
$d->operations()->whereKey($change->id)->update(['completed_at'=>null]);$d->fresh()->update(['observation'=>$missing]);
same('refreshed',$observer->run($d->id),'A sync beside a change without a recorded end completes');
$pages($d,null,'Such a change cannot restore acquisition evidence');
// Open requests do close the forms, and the refusal says what to do.
$d->operations()->where('funding_basis','non_billable_management')->update(['state'=>'held']);$refused=null;
same([[],HoldingNativeLocks::OPEN_LIMIT],[$management->available($user,$d->fresh(),$driver,['lock'],$refused),$refused],'More than 100 open requests hold the forms');
$nativeSuccessful=true;echo "Nameserver history overflow passed\n";
