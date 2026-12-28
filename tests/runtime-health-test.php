<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Synthetic local facts only.
declare(strict_types=1);
require __DIR__.'/native-app.php';require __DIR__.'/Support/commerce.php';
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\RequestOrigin;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, AccountReadBudget};

// Use the installed catalogue and its current retained offer worker.
(new \Paymenter\Extensions\Servers\Domains\Installation\Installation)->install();
(new Paymenter\Extensions\Servers\Domains\Domains)->installed();extract(commerceFixture(false,static fn()=>null));
app()->instance(AccountBindings::class,$bindings);
$server=$tlds[0]->server_id;
$binding=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$server)->sole());
$clock=new class implements Clock {
    public DateTimeImmutable $instant;
    public function __construct(){$this->instant=new DateTimeImmutable('2026-10-22T12:00:00Z');}
    public function now():DateTimeImmutable{return $this->instant;}
};
$budget=new AccountReadBudget($clock,48);
foreach([RequestOrigin::Interactive,RequestOrigin::Background] as $index=>$origin){
    $lease=$budget->acquire($binding,$origin);$budget->release($binding,$origin,$lease);
    $row=DB::table('domains_read_budgets')->where('server_id',$server)->first();
    same([1,$index],[(int)$row->used,json_decode($row->leases,true)[AccountReadBudget::BACKGROUND]['calls']??0],'Shoppers and background work each have their own count');
}
// Broken retained identity must not stop other account turns or independent producers.
$badAccount = \Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id', $tlds[0]->server_id)->sole();
$retainedIdentity=$badAccount->getRawOriginal('stable_identity');
// Fresh synthetic observations belong to this worker's clock.
$fixtureClock->instant=$clock->now();
activeCommerceFacts($clock->now(),$clock->now()->modify('+1 day'),$ports);
activeCommerceCostObservations($clock->now(),$clock->now()->modify('+1 day'),$ports);
app()->instance(Clock::class,$clock);
// Resolve the complete installed adapters before isolating the local worker producer.
Paymenter\Extensions\Servers\Domains\Catalogue\Capabilities::routed();
require __DIR__.'/Support/runtime-health-publication.php';
$batch=[];
for($i=0;$i<24;$i++){
    $batch[]=$unpublished($tlds[0],'batch'.chr(97+intdiv($i,26)).chr(97+$i%26));
}
app()->instance(\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\NativeCatalogue::class,$native);
DB::table('domains_accounts')->where('id', $badAccount->id)->update(['stable_identity' => 'broken ciphertext']);
$failures = [];
\Illuminate\Support\Facades\Event::listen(\Illuminate\Log\Events\MessageLogged::class,
    static function ($event) use (&$failures): void {
        if ($event->message === 'Domains runtime work failed.') { $failures[] = $event->context; }
    });
$ports = new \Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts;
$independent = 0;
$ports->registerInitialManagedRecordObservations(static function ($kind=null) use (&$independent,$publicationWorker): void { $independent++;$publicationWorker()->tick(8,$kind); });
$runtime = new \Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork($clock, $ports);
$runtime->tick();
same($clock->now()->getTimestamp(), \Paymenter\Extensions\Servers\Domains\Operations\FairDueScan::finished(),'Operation work completes despite a broken binding');
same(2, $independent, 'Independent holding and feed producers still run');
same($clock->now()->getTimestamp(), \Paymenter\Extensions\Servers\Domains\Contracts\Reads::runtimeFinished(), 'A turn that reached every producer records when');
$clock->instant=$clock->now()->modify('+1 second');$runtime->tickOperations();
same($clock->now()->getTimestamp()-1, \Paymenter\Extensions\Servers\Domains\Contracts\Reads::runtimeFinished(), 'A turn over requests alone is not a full one');
foreach (['registrar_balance', 'publication'] as $producer) {
    expect((bool) array_filter($failures, static fn ($f) => $f['producer'] === $producer && $f['row_id'] === (int) $badAccount->server_id),
        'Broken binding is recorded at its gate: '.$producer);
}
same(0,$cursor(),'Failed publication gate retains the entire 25-row batch');
DB::table('domains_accounts')->where('id',$badAccount->id)->update(['stable_identity'=>$retainedIdentity]);
$clock->instant=$clock->now()->modify('+60 seconds');$runtime->tick();
foreach($batch as $t){expect($native->product($t,'register')!==null,'Repair publishes every retained TLD');}
same(4,$independent,'Independent producers advance through repair');
// A per-TLD publication failure remains eligible when the durable scan wraps.
$next=[];
for($i=0;$i<25;$i++){$next[]=$unpublished($tlds[0],'retry'.chr(97+intdiv($i,26)).chr(97+$i%26));}
$failed=$next[12];$rejectPublication=true;$rejected=0;
\App\Models\Product::creating(static function($product)use($failed,&$rejectPublication,&$rejected):void{
    if($rejectPublication&&$product->slug===\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\NativeCatalogue::slug($failed,'register')){$rejected++;throw new RuntimeException('Synthetic publication failure');}
});
$clock->instant=$clock->now()->modify('+60 seconds');$runtime->tick();
same(1,$rejected,'The synthetic failure reaches one TLD publication');
expect($native->product($failed,'register')===null,'The failed TLD has no product before retry');
expect($native->product($next[24],'register')!==null,'A failed TLD does not stop later publications in the batch');
expect((bool)array_filter($failures,static fn($f)=>$f['producer']==='publication'&&$f['row_id']===(int)$failed->id),'Failed publication retains its TLD diagnostic');
$rejectPublication=false;
for($i=0;$i<3;$i++){
    $clock->instant=$clock->now()->modify('+60 seconds');
    (new \Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork($clock,$ports))->tick();
}
foreach($next as $t){expect($native->product($t,'register')!==null,'Retry publishes every TLD after the scan wraps');}
// A persistent failure must not starve the next batch, even after a worker restart.
$tail=[];
for($i=0;$i<25;$i++){$tail[]=$unpublished($tlds[1],'persistent'.chr(97+intdiv($i,26)).chr(97+$i%26));}
$persistent=$tail[0];$persistentlyReject=true;$persistentAttempts=0;
\App\Models\Product::creating(static function($product)use($persistent,&$persistentlyReject,&$persistentAttempts):void{
    if($persistentlyReject&&$product->slug===\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\NativeCatalogue::slug($persistent,'register')){$persistentAttempts++;throw new RuntimeException('Synthetic persistent publication failure');}
});
$clock->instant=$clock->now()->modify('+60 seconds');
(new \Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork($clock,$ports))->tick();
expect($native->product($tail[24],'register')!==null,'The 26th TLD publishes despite a persistent first-batch failure');
same(1,$persistentAttempts,'One turn tries the persistent failure only once across both pages');
$clock->instant=$clock->now()->modify('+60 seconds');
(new \Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork($clock,$ports))->tick();
same(2,$persistentAttempts,'Failed TLD remains eligible after a complete scan and worker restart');
$persistentlyReject=false;
for($i=0;$i<2;$i++){
    $clock->instant=$clock->now()->modify('+60 seconds');
    (new \Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork($clock,$ports))->tick();
}
expect($native->product($persistent,'register')!==null,'A repaired TLD publishes on a later scan after restart');
echo "Runtime shared interactive/background request budget passed.\n";$nativeSuccessful=true;
