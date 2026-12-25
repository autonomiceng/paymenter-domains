<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Synthetic native nameserver page evidence.
declare(strict_types=1);
require __DIR__.'/Support/nameserver-pages.php';
use Illuminate\Support\Facades\{Auth,Cache};
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions;
use Paymenter\Extensions\Servers\Domains\Data\NameserverEvidence;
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
$nativeSuccessful=true;echo "Nameserver history overflow passed\n";
