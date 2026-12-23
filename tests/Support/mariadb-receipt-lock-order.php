<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Two native connections, no provider calls.
// A native receipt pauses after insert beside another customer's full decision or the same customer's checkout.
// Cancelled renewals take no Domains locks inside core's transaction and return the payment after commit;
// pending renewals take only the invoice status lock when native settlement attempts Paid.
// Auto-renew turned off beside a partial payment waits for it, then saves nothing.
declare(strict_types=1);
$runtime=getenv('RECEIPT_RUNTIME')?:dirname(__DIR__,2);
$deferDomainsBootstrap=true;require $runtime.'/tests/Support/mariadb-bootstrap.php';
require_once $runtime.'/tests/Support/money-receipt.php';
PHPUnit\TextUI\Configuration\Registry::init((new PHPUnit\TextUI\CliArguments\Builder)->fromParameters([]),PHPUnit\TextUI\XmlConfiguration\DefaultConfiguration::create());
use App\Helpers\ExtensionHelper;
use App\Models\{AdjustmentNote,Credit,Invoice,InvoiceTransaction,User};
use Illuminate\Support\Facades\{Artisan,DB,Event,Queue,Schema};
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Models\Tld;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationSchema;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{
    AcquisitionRetirement, PayCheck, UnpaidAcquisitionProof,
};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Money\{InvoiceMoney, MoneyDecisions};
use Paymenter\Extensions\Servers\Domains\Money\Allocations\FundsWaits;
use Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds;
use Paymenter\Extensions\Servers\Domains\Support\FreshTransaction;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\{OwnerAutoRenew, RenewalCycles};
$root=(string)getenv('RECEIPT_BARRIERS');expect(is_dir($root),'Private barriers required');
$phase=getenv('RECEIPT_PHASE');$case=(string)getenv('RECEIPT_CASE');$name=(string)getenv('RECEIPT_NAME');$prefix=(string)getenv('SCHEMA_PREFIX');
$gate=$case==='gate-checkout';$closure=$case==='closure';$off=$case==='off';
// Every race runs inside the renewal window, at the instant the renewals were billed.
$raceAt=new DateTimeImmutable('2027-09-27T12:00:00Z');
// Native timestamps follow the Domains clock wherever this fixture moves it.
$freeze=static function($clock,DateTimeImmutable $at):void {$clock->instant=$at;Carbon\Carbon::setTestNow($at);Carbon\CarbonImmutable::setTestNow($at);};
$signal=static fn(string $step)=>file_put_contents($root.'/'.$name.'-'.$step,'ready');
$wait=static function(string $step)use($root,$name):void {
    $end=mariadbClock()+25;
    while(!is_file($root.'/'.$name.'-'.$step)){if(mariadbClock()>$end){throw new RuntimeException('Barrier timeout: '.$step);}usleep(10000);}
};
if($phase==='seed'){
    Artisan::call('migrate',['--force'=>true]);
    if($prefix!==''){foreach(Schema::getTableListing(DB::connection()->getDatabaseName(),false)as$table){Schema::rename($table,$prefix.$table);}}
}
if($prefix!==''){config(['database.connections.mysql.prefix'=>$prefix]);DB::purge('mysql');Schema::clearResolvedInstance('db.schema');}
Queue::fake();
if($phase==='seed'){
    // The installed operation stack confirms each registration against registrar history, then bills its renewal natively.
    $installedFixture=true;$fixtureRegistrars=['enom'];require $runtime.'/tests/Support/renewal-execution.php';
    $atBilling=static fn()=>$freeze($clock,$clock->now());
    $toRace=static function()use($clock,$ports,$raceAt,$freeze):void {
        $freeze($clock,$raceAt);
        activeCommerceFacts($raceAt,$raceAt->modify('+30 days'),$ports);activeCommerceCostObservations($raceAt,$raceAt->modify('+30 days'),$ports);
    };
    $fixtureName=static fn(string $kind):string=>placeholderComFixtureName('receipt-'.$kind.'-placeholder.com');
    $ids=[];$bills=[];
    // Another customer on the same server pays natively for a registration, which the fixture's funded-order entry confirms,
    // then renews it.
    $freeze($clock,$clock->now());$peer=commerceUser();$cart=commerceCart($peer);commerceAdd($cart,$product,$fixtureName('other-peer'));
    commerceCheckout($peer,$cart)->assertHasNoErrors();
    $fundedRegistration=Domain::where('domain',$fixtureName('other-peer'))->sole()->operations()->sole();
    ExtensionHelper::addPayment((int)$fundedRegistration->invoice_id,null,$fundedRegistration->amount);
    [$holding]=$acquireRenewalHolding($fixtureName('other-peer'));
    $toRace();$product->server->settings()->updateOrCreate(['key'=>'domains_manual_renewals_enabled'],['value'=>true,'type'=>'boolean']);
    $ids['other-peer']=(int)Operation::where('invoice_id',$billing->invoice((int)$holding->domain_id,$peer,1)->id)->sole()->id;
    foreach(['other-receipt','checkout-receipt']as$kind){[$op,,,$bills[$kind]]=$makeRenewal($fixtureName($kind),false,beforeBill:$atBilling);$ids[$kind]=(int)$op->id;}
    // A real unpaid registration for the closure race.
    $toRace();$customer=commerceUser();$cart=commerceCart($customer);commerceAdd($cart,$product,$fixtureName('closure-receipt'));
    commerceCheckout($customer,$cart)->assertHasNoErrors();
    $ids['closure-receipt']=(int)Domain::where('domain',$fixtureName('closure-receipt'))->sole()->operations()->sole()->id;
    [$op]=$makeRenewal($fixtureName('off-receipt'),false,beforeBill:$atBilling);$ids['off-receipt']=(int)$op->id;
    // The gate renewal is billed last, so its invoice is the newest.
    [$op]=$makeRenewal($fixtureName('gate-checkout-receipt'),false,beforeBill:$atBilling);$ids['gate-checkout-receipt']=(int)$op->id;
    $toRace();
    foreach($bills as$bill){DB::transaction(fn()=>$bill->fresh()->update(['status'=>'cancelled']));}
    file_put_contents($root.'/ids.json',json_encode($ids,JSON_THROW_ON_ERROR));
    echo "Seeded receipt lock fixtures.\n";$nativeSuccessful=true;return;
}
require $runtime.'/tests/Support/commerce.php';require $runtime.'/tests/Support/native-commerce.php';
$ids=json_decode(file_get_contents($root.'/ids.json'),true,512,JSON_THROW_ON_ERROR);
$op=Operation::findOrFail($ids[$case.'-receipt']);$seed=$op->domain()->firstOrFail();
require $runtime.'/tests/Support/mariadb-commerce.php';$freeze($clock,$raceAt);
app()->instance(Paymenter\Extensions\Servers\Domains\Contracts\ReadLimiter::class,new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget($clock));
app()->instance(Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,$clock);
// Checkout subclasses arrange synthetic offers; locking reads verify the installed adapters instead.
foreach([
    \Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartAdmission::class,
    \Paymenter\Extensions\Servers\Domains\Registration\Checkout\CheckoutEligibility::class,
    \Paymenter\Extensions\Servers\Domains\Storefront\Storefront::class,
    \Paymenter\Extensions\Servers\Domains\Registration\Checkout\PayCheck::class,
    \Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\NativeCatalogue::class,
    \Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites::class,
    \Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PriceCatalogue::class,
]as$type){
    app()->offsetUnset($type);
}
$runtimePorts=new \Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts;
app()->instance(\Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts::class,$runtimePorts);
$runtimePorts->registerInitialManagedRecordObservations(\Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime::initialManagedRecordObservations(...));
DB::statement('SET SESSION innodb_lock_wait_timeout=20');
$rc=DB::selectOne('SELECT @@tx_isolation AS level')->level==='READ-COMMITTED';
// Whether $requester waits on any lock this connection holds.
$blocks=static fn(int $requester):bool=>(int)DB::selectOne('SELECT COUNT(*) AS n FROM information_schema.INNODB_LOCK_WAITS w'
    .' JOIN information_schema.INNODB_TRX r ON r.trx_id=w.requesting_trx_id JOIN information_schema.INNODB_TRX b ON b.trx_id=w.blocking_trx_id'
    .' WHERE r.trx_mysql_thread_id=? AND b.trx_mysql_thread_id=CONNECTION_ID()',[$requester])->n>0;
$contention=static function(Throwable $e):int {
    if(!MoneyDecisions::contention($e)){throw $e;}
    for($cause=$e;$cause!==null;$cause=$cause->getPrevious()){if($cause instanceof PDOException&&isset($cause->errorInfo[1])){return (int)$cause->errorInfo[1];}}
    return 0;
};
if($phase==='receipt'){
    $cash=static fn()=>PricingRule::minor((string)(Credit::where('user_id',$seed->user_id)->where('currency_code','USD')->value('amount')??'0.00'));$before=$cash();
    $inCore=false;$ownerLocks=0;$domainsLocks=0;$armed=true;$waited=false;$lockTables=[];$paidRemaining=null;$connections=0;
    $factory=app('db.factory');app()->instance('db.factory',$spy=new class($factory){
        public int $opened=0;public function __construct(private object $factory){}
        public function make(array $config,$name=null){$this->opened++;return $this->factory->make($config,$name);}
    });
    Event::listen(\Illuminate\Database\Events\ConnectionEstablished::class,static function()use(&$connections,&$inCore):void{if($inCore){$connections++;}});
    DB::listen(static function($q)use(&$inCore,&$ownerLocks,&$domainsLocks,&$armed,&$waited,&$lockTables,$prefix,$signal,$wait,$root,$name,$blocks,$gate,$op):void{
        $lockedTable=null;
        if($inCore&&preg_match('/\b(?:for update|lock in share mode|for share)\b/i',$q->sql)){
            if(str_contains($q->sql,'from `'.$prefix.'users`')){$ownerLocks++;}
            foreach(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS)as$frame){
                if(str_starts_with($frame['class']??'','Paymenter\\Extensions\\Servers\\Domains\\')){
                    $domainsLocks++;preg_match('/ from `'.preg_quote($prefix,'/').'([a-z_]+)`/i',$q->sql,$match);
                    $lockedTable=$match[1]??'unknown';if($lockedTable==='invoices'&&array_map('intval',$q->bindings)!==[(int)$op->invoice_id]){$lockedTable='foreign-invoice';}
                    $lockTables[]=$armed?'before-insert':$lockedTable;break;
                }
            }
        }
        if($armed&&str_starts_with($q->sql,'insert into `'.$prefix.'invoice_transactions`')){
            $armed=false;DB::afterCommit(static function()use(&$inCore,$gate,$signal):void {$inCore=false;if($gate){$signal('gate-done');}});
            $signal('receipt-inserted');$wait('runner-started');
            if($gate){$wait('server-locked');return;}
        }elseif($gate&&$inCore&&!$armed&&$lockedTable==='invoices'&&!is_file($root.'/'.$name.'-gate-invoice')){
            // Keep the actual Paid status lock while checkout inserts its next item under its server lock.
            $signal('gate-invoice');
        }else{return;}
        $runner=(int)file_get_contents($root.'/'.$name.'-connection');$end=mariadbClock()+20;
        while(!is_file($root.'/'.$name.'-runner-done')&&(!$gate||!is_file($root.'/'.$name.'-gate-item'))){
            if($blocks($runner)){$waited=true;break;}
            if(mariadbClock()>$end){throw new RuntimeException('The other writer neither waited nor finished.');}usleep(100000);
        }
    });
    $error=null;$payment=null;$inCore=true;$amount=$gate?$op->amount:'1.00';
    if($gate){same((int)$op->invoice_id,(int)Invoice::max('id'),'Gate receipt starts on the latest invoice');}
    if($gate&&$rc){
        // At READ COMMITTED the core view must include a debit committed after its first read.
        DB::beginTransaction();Invoice::findOrFail($op->invoice_id)->adjustmentNotes()->count();$signal('old-view');$wait('late-note');
        $amount=PricingRule::decimal(PricingRule::minor($op->amount)+100);
        Event::listen(\App\Events\Invoice\Paid::class,static function($e)use(&$paidRemaining):void{$paidRemaining=(float)$e->invoice->remaining;});
    }
    try{$payment=ExtensionHelper::addPayment((int)$op->invoice_id,null,$amount,'0.00','receipt-lock-'.$name);if($gate&&$rc){DB::commit();}}
    catch(Throwable $e){if($gate&&$rc&&DB::transactionLevel()){DB::rollBack();}$error=$contention($e);}
    finally{if($gate){$signal('gate-done');}}
    if($closure||$off){$wait('runner-done');}
    $receipts=InvoiceTransaction::where('invoice_id',$op->invoice_id)->whereKey($payment?->id)->where('status','succeeded')->where('transaction_id','receipt-lock-'.$name)->count();
    $state=$op->fresh()->state;$closed=$state==='rejected';$bill=Invoice::findOrFail($op->invoice_id);$status=$bill->status;$cancelled=$status==='cancelled';$credited=$cash()-$before;
    $repeatRefused=false;
    if($closure){
        $beforeRepeat=[$bill->adjustmentNotes()->count(),$bill->transactions()->count(),Invoice::count()];
        app(AcquisitionRetirement::class)->closeUnpaid($bill->id,PayCheck::notice('cancelled'));
        app(Refunds::class)->creditRetired(Account::where('server_id',$op->server_id)->sole(),false);
        $repeatRefused=$beforeRepeat===[$bill->adjustmentNotes()->count(),$bill->transactions()->count(),Invoice::count()];
    }elseif($closed){
        try{
            FreshTransaction::run(static function()use($seed,$op,$clock):void{
                $locks=HoldingLocks::take($seed);
                FundsWaits::closeRenewal($locks['operations']->firstWhere('id',$op->id),$locks,$clock->now());
            });
        }catch(DomainException){$repeatRefused=true;}
    }
    $terminalRows=DB::table(OperationSchema::EVIDENCE)->where(['operation_id'=>$op->id,'kind'=>'terminal'])->count();
    $stillOwed=$state==='waiting'&&!$cancelled;
    $outcome=$gate
        ? $status==='paid'&&(float)$bill->remaining===0.0&&$stillOwed&&$credited===0&&$terminalRows===0&&!$waited
            &&$lockTables===['invoices']&&(!$rc||$paidRemaining===0.0)&&is_file($root.'/'.$name.'-gate-item')
        : $cancelled&&$closed&&$credited===100&&$repeatRefused&&$terminalRows===1&&$domainsLocks===0;
    if($off){
        $outcome=$waited&&$stillOwed&&[$credited,$terminalRows,$seed->fresh()->renewal_policy['owner_auto_renew']??true]===[0,0,true];
    }
    if($closure){
        $money=InvoiceMoney::project($bill->fresh());
        $outcome=$outcome&&$waited&&[$money['T'],$money['N']] === [0,0]
            &&UnpaidAcquisitionProof::terminal($op->fresh(),$seed->fresh())&&UnpaidAcquisitionProof::terminalEvidence($op->fresh())['transactions']===[$payment?->id];
    }
    $return=$gate||$off||!$payment?null:MoneyReceiptGateway::signedCredit($op,'late:0',[$payment->id=>100]);
    $ids=InvoiceTransaction::where('invoice_id',$op->invoice_id)->orderBy('id')->pluck('id')->all();
    $complete=!$armed&&$error===null&&$receipts===1&&$ids===($gate||$off?[$payment?->id]:[$payment?->id,$return?->id])&&$ownerLocks===0&&$connections===0&&$spy->opened===0&&DB::transactionLevel()===0&&$outcome;
    echo json_encode(['complete'=>$complete,'case'=>$case,'phase'=>$phase,'error'=>$error,'owner_locks'=>$ownerLocks,'domains_locks'=>$domainsLocks,
        'receipts'=>$receipts,'status'=>$status,'cancelled'=>$cancelled,'closed'=>$closed,'credited'=>$credited,'terminal_rows'=>$terminalRows,
        'lock_tables'=>$lockTables,'paid_remaining'=>$paidRemaining,'connections'=>$connections+$spy->opened,'read_committed'=>$rc,
        'repeat_closure_refused'=>$repeatRefused,'runner_waited'=>$waited,'transaction_level'=>DB::transactionLevel()])."\n";
    expect($complete,$gate?'Pending settles once without blocking the unrelated writer at insert':'The receipt is recorded, stays cancelled and returns once as account credit');$nativeSuccessful=true;return;
}
expect($phase==='runner','Known fixture phase');
if($gate&&$rc){$wait('old-view');DB::transaction(fn()=>AdjustmentNote::create(['invoice_id'=>$op->invoice_id,'amount'=>'1.00','type'=>'debit','status'=>'active']));$signal('late-note');}
$wait('receipt-inserted');
file_put_contents($root.'/'.$name.'-connection',(string)DB::selectOne('SELECT CONNECTION_ID() AS id')->id);
$signal('runner-started');$error=null;$value=false;
try{
    if($closure){
        // The receipt owns the invoice first. The native Cancel must wait, then the full closure reads the committed deposit.
        DB::transaction(fn()=>Invoice::whereKey($op->invoice_id)->lockForUpdate()->firstOrFail()->update(['status'=>'cancelled']));
        app(AcquisitionRetirement::class)->inspect($seed->id);
        app(Refunds::class)->creditRetired(Account::where('server_id',$op->server_id)->sole(),false);
        $value=UnpaidAcquisitionProof::terminal($op->fresh(),$seed->fresh());
    }elseif($off){
        try{(new OwnerAutoRenew($clock))->set(User::findOrFail($seed->user_id),$seed->id,false);}
        catch(DomainException $e){$value=$e->getMessage()===RenewalCycles::OFF_REFUSED;}
    }elseif($case==='other'){
        // A full decision for another customer on the same registrar server, in a Domains writer transaction.
        $otherSeed=Operation::findOrFail($ids['other-peer'])->domain()->firstOrFail();
        expect((int)$otherSeed->user_id!==(int)$seed->user_id&&(int)$otherSeed->server_id===(int)$seed->server_id,'Another customer on the same server');
        $value=FreshTransaction::run(static fn():bool=>HoldingLocks::take($otherSeed)['domain']->id===$otherSeed->id);
    }else{
        expect(in_array($case,['checkout','gate-checkout'],true),'Known receipt case');
        if($gate){$serverHeld=false;DB::listen(static function($q)use(&$serverHeld,$prefix,$signal,$wait):void{
            if(!$serverHeld&&str_contains($q->sql,'from `'.$prefix.'extensions`')&&str_contains($q->sql,'for update')&&in_array('server',$q->bindings,true)){
                $serverHeld=true;$signal('server-locked');$wait('gate-invoice');
            }
            if($serverHeld&&str_starts_with($q->sql,'insert into `'.$prefix.'invoice_items`')){$signal('gate-item');$wait('gate-done');}
        });}
        // The receipt's customer checks out a new domain: core locks the customer, then inserts the order and its invoice.
        $customer=User::findOrFail($seed->user_id);$domain=placeholderComFixtureName('receipt-checkout-'.substr(md5($name),0,8).'-placeholder.com');
        $cart=commerceCart($customer);commerceAdd($cart,$native->product(Tld::where('registrar_key','enom')->sole(),'register'),$domain);
        commerceCheckout($customer,$cart)->assertHasNoErrors();$value=Domain::where('domain',$domain)->count()===1;
    }
}catch(Throwable $e){$error=$contention($e);}
$signal('runner-done');
$complete=$value===true&&$error===null&&DB::transactionLevel()===0;
echo json_encode(['complete'=>$complete,'case'=>$case,'phase'=>$phase,'error'=>$error,'transaction_level'=>DB::transactionLevel()])."\n";
expect($complete,'The other writer finishes without a deadlock or lock wait timeout');$nativeSuccessful=true;
