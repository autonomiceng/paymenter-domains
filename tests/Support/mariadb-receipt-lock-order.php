<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Two native connections, no provider calls.
// A native receipt pauses after insert beside another customer's full decision or the same customer's checkout.
// Cancelled renewals take no Domains locks inside core's transaction and return the payment after commit;
// pending renewals lock just their invoice before the insert, then settle normally with current funding.
declare(strict_types=1);
$runtime=getenv('RECEIPT_RUNTIME')?:dirname(__DIR__,2);
$deferDomainsBootstrap=true;require $runtime.'/tests/Support/mariadb-bootstrap.php';
require $runtime.'/tests/Support/commerce.php';require $runtime.'/tests/Support/native-commerce.php';
PHPUnit\TextUI\Configuration\Registry::init((new PHPUnit\TextUI\CliArguments\Builder)->fromParameters([]),PHPUnit\TextUI\XmlConfiguration\DefaultConfiguration::create());
use App\Helpers\ExtensionHelper;
use App\Models\{AdjustmentNote,Credit,Invoice,InvoiceTransaction,User};
use Illuminate\Support\Facades\{Artisan,DB,Event,Queue,Schema};
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Models\Tld;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationSchema;
use Paymenter\Extensions\Servers\Domains\Services\{FreshTransaction,FundsWaits,HoldingLocks,MoneyDecisions,PricingRule};
$root=(string)getenv('RECEIPT_BARRIERS');expect(is_dir($root),'Private barriers required');
$phase=getenv('RECEIPT_PHASE');$case=(string)getenv('RECEIPT_CASE');$name=(string)getenv('RECEIPT_NAME');$prefix=(string)getenv('SCHEMA_PREFIX');
$gate=$case==='gate-checkout';$pending=$gate||str_starts_with($case,'pending-');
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
    extract(commerceFixture(true,registrars:['enom']));$ids=[];
    require $runtime.'/tests/Support/mariadb-commerce.php';
    // The other-customer invoices are adjacent. Each race has a fresh renewal with no terminal history.
    require $runtime.'/tests/Support/receipt-renewal-seed.php';
    foreach(['other-receipt','other-peer','checkout-receipt','pending-other-receipt','pending-other-peer','pending-checkout-receipt','gate-checkout-receipt']as$kind){
        $customer=commerceUser();
        $cart=commerceCart($customer);commerceAdd($cart,$native->product($tlds[0],'register'),placeholderComFixtureName('receipt-'.$kind.'-placeholder.com'));
        commerceCheckout($customer,$cart)->assertHasNoErrors();
        $op=Domain::where('domain',placeholderComFixtureName('receipt-'.$kind.'-placeholder.com'))->sole()->operations()->sole();
        receiptRenewalSeed($op);
        if(in_array($kind,['other-receipt','checkout-receipt'],true)){DB::table('invoices')->where('id',$op->invoice_id)->update(['status'=>'cancelled']);}
        $ids[$kind]=(int)$op->id;
    }
    file_put_contents($root.'/ids.json',json_encode($ids,JSON_THROW_ON_ERROR));
    echo "Seeded receipt lock fixtures.\n";$nativeSuccessful=true;return;
}
$ids=json_decode(file_get_contents($root.'/ids.json'),true,512,JSON_THROW_ON_ERROR);
$op=Operation::findOrFail($ids[$case.'-receipt']);$seed=$op->domain()->firstOrFail();
require $runtime.'/tests/Support/mariadb-commerce.php';
app()->instance(Paymenter\Extensions\Servers\Domains\Contracts\ReadLimiter::class,new Paymenter\Extensions\Servers\Domains\Services\AccountReadBudget($clock));
app()->instance(Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,$clock);
// Checkout subclasses arrange synthetic offers; locking reads verify the installed adapters instead.
foreach(['CartAdmission','CheckoutEligibility','Storefront','PayCheck','NativeCatalogue','StaffSettingsWrites','PriceCatalogue']as$type){
    app()->offsetUnset('Paymenter\\Extensions\\Servers\\Domains\\Services\\'.$type);
}
$runtimePorts=new Paymenter\Extensions\Servers\Domains\Services\RuntimePorts;
app()->instance(Paymenter\Extensions\Servers\Domains\Services\RuntimePorts::class,$runtimePorts);
$runtimePorts->registerInitialManagedRecordObservations(Paymenter\Extensions\Servers\Domains\Services\Runtime::initialManagedRecordObservations(...));
DB::statement('SET SESSION innodb_lock_wait_timeout=20');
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
    $inCore=false;$ownerLocks=0;$domainsLocks=0;$armed=true;$waited=false;$lockTables=[];$beforeInsert=[];$paidRemaining=null;
    DB::listen(static function($q)use(&$inCore,&$ownerLocks,&$domainsLocks,&$armed,&$waited,&$lockTables,&$beforeInsert,$prefix,$signal,$wait,$root,$name,$blocks,$gate):void{
        $lockedTable=null;
        if($inCore&&preg_match('/\b(?:for update|lock in share mode|for share)\b/i',$q->sql)){
            if(str_contains($q->sql,'from `'.$prefix.'users`')){$ownerLocks++;}
            foreach(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS)as$frame){
                if(str_starts_with($frame['class']??'','Paymenter\\Extensions\\Servers\\Domains\\')){
                    $domainsLocks++;preg_match('/ from `'.preg_quote($prefix,'/').'([a-z_]+)`/i',$q->sql,$match);
                    $lockedTable=$match[1]??'unknown';$lockTables[]=$lockedTable;if($armed){$beforeInsert[]=$match[1]??'unknown';}break;
                }
            }
        }
        if($armed&&str_starts_with($q->sql,'insert into `'.$prefix.'invoice_transactions`')){
            $armed=false;DB::afterCommit(static function()use(&$inCore,$gate,$signal):void {$inCore=false;if($gate){$signal('gate-done');}});
            $signal('receipt-inserted');$wait('runner-started');
            if($gate){$wait('server-locked');return;}
        }elseif($gate&&$inCore&&$lockedTable==='invoice_items'&&!is_file($root.'/'.$name.'-gate-items')){
            // Keep the actual Paid item locks while checkout inserts its next invoice item under its server lock.
            $signal('gate-items');
        }else{return;}
        $runner=(int)file_get_contents($root.'/'.$name.'-connection');$end=mariadbClock()+20;
        while(!is_file($root.'/'.$name.'-runner-done')&&(!$gate||!is_file($root.'/'.$name.'-gate-item'))){
            if($blocks($runner)){$waited=true;break;}
            if(mariadbClock()>$end){throw new RuntimeException('The other writer neither waited nor finished.');}usleep(100000);
        }
    });
    $error=null;$inCore=true;$amount=$pending?$op->amount:'1.00';
    if($gate){
        same((int)$op->invoice_id,(int)Invoice::max('id'),'Gate receipt starts on the latest invoice');
        // Also put a committed debit outside the core snapshot: current ID discovery must include it.
        DB::beginTransaction();Invoice::findOrFail($op->invoice_id)->adjustmentNotes()->count();$signal('old-view');$wait('late-note');
        $amount=PricingRule::decimal(PricingRule::minor($op->amount)+100);
        Event::listen(\App\Events\Invoice\Paid::class,static function($e)use(&$paidRemaining):void{$paidRemaining=(float)$e->invoice->remaining;});
    }
    try{ExtensionHelper::addPayment((int)$op->invoice_id,null,$amount,'0.00','receipt-lock-'.$name);if($gate){DB::commit();}}
    catch(Throwable $e){if($gate&&DB::transactionLevel()){DB::rollBack();}$error=$contention($e);}
    finally{if($gate){$signal('gate-done');}}
    $receipts=InvoiceTransaction::where('invoice_id',$op->invoice_id)->where('status','succeeded')->count();
    $state=$op->fresh()->state;$closed=$state==='rejected';$bill=Invoice::findOrFail($op->invoice_id);$status=$bill->status;$cancelled=$status==='cancelled';$credited=$cash()-$before;
    $repeatRefused=false;
    if($closed){
        try{
            FreshTransaction::run(static function()use($seed,$op,$clock):void{
                $locks=HoldingLocks::take($seed);
                FundsWaits::closeRenewal($locks['operations']->firstWhere('id',$op->id),$locks,$clock->now());
            });
        }catch(DomainException){$repeatRefused=true;}
    }
    $terminalRows=DB::table(OperationSchema::EVIDENCE)->where(['operation_id'=>$op->id,'kind'=>'terminal'])->count();
    // The pending receipt is fully funded: the Paid check uses current invoice money and AE-owner evidence after insert.
    $outcome=$pending
        ? $status==='paid'&&(float)$bill->remaining===0.0&&$state==='awaiting_payment'&&$credited===0&&$terminalRows===0&&!$waited
            &&$beforeInsert===['invoices']&&array_diff($lockTables,['invoices','invoice_items','adjustment_notes','invoice_transactions'])===[]
            &&(!$gate||($paidRemaining===0.0&&is_file($root.'/'.$name.'-gate-item')))
        : $cancelled&&$closed&&$credited===100&&$repeatRefused&&$terminalRows===1&&$domainsLocks===0;
    $complete=!$armed&&$error===null&&$receipts===1&&$ownerLocks===0&&DB::transactionLevel()===0&&$outcome;
    echo json_encode(['complete'=>$complete,'case'=>$case,'phase'=>$phase,'error'=>$error,'owner_locks'=>$ownerLocks,'domains_locks'=>$domainsLocks,
        'receipts'=>$receipts,'status'=>$status,'cancelled'=>$cancelled,'closed'=>$closed,'credited'=>$credited,'terminal_rows'=>$terminalRows,
        'lock_tables'=>$lockTables,'before_insert'=>$beforeInsert,'paid_remaining'=>$paidRemaining,
        'repeat_closure_refused'=>$repeatRefused,'runner_waited'=>$waited,'transaction_level'=>DB::transactionLevel()])."\n";
    expect($complete,$pending?'Pending settles once without blocking the unrelated writer at insert':'The receipt is recorded, stays cancelled and returns once as account credit');$nativeSuccessful=true;return;
}
expect($phase==='runner','Known fixture phase');
if($gate){$wait('old-view');AdjustmentNote::create(['invoice_id'=>$op->invoice_id,'amount'=>'1.00','type'=>'debit','status'=>'active']);$signal('late-note');}
$wait('receipt-inserted');
file_put_contents($root.'/'.$name.'-connection',(string)DB::selectOne('SELECT CONNECTION_ID() AS id')->id);
$signal('runner-started');$error=null;$value=false;
try{
    if(str_ends_with($case,'other')){
        // A full decision for another customer on the same registrar server, in a Domains writer transaction.
        $otherSeed=Operation::findOrFail($ids[$case.'-peer'])->domain()->firstOrFail();
        expect((int)$otherSeed->user_id!==(int)$seed->user_id&&(int)$otherSeed->server_id===(int)$seed->server_id,'Another customer on the same server');
        $value=FreshTransaction::run(static fn():bool=>HoldingLocks::take($otherSeed)['domain']->id===$otherSeed->id);
    }else{
        expect(str_ends_with($case,'checkout'),'Known receipt case');
        if($gate){$serverHeld=false;DB::listen(static function($q)use(&$serverHeld,$prefix,$signal,$wait):void{
            if(!$serverHeld&&str_contains($q->sql,'from `'.$prefix.'extensions`')&&str_contains($q->sql,'for update')&&in_array('server',$q->bindings,true)){
                $serverHeld=true;$signal('server-locked');$wait('gate-items');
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
