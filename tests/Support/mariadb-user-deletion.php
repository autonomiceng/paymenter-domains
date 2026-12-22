<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Two native processes, no provider calls.
declare(strict_types=1);
$deferDomainsBootstrap=true;require __DIR__.'/mariadb-bootstrap.php';
expect(!app()->bound(\Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime::class),'One scoped extension hook set per process');
require __DIR__.'/commerce.php';require __DIR__.'/native-commerce.php';
PHPUnit\TextUI\Configuration\Registry::init((new PHPUnit\TextUI\CliArguments\Builder)->fromParameters([]),PHPUnit\TextUI\XmlConfiguration\DefaultConfiguration::create());

use App\Models\{User,Service};
use Illuminate\Support\Facades\{Artisan,DB,Event,Queue,Schema};
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Tld};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{CheckoutEligibility, InvoiceBinding};
use Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartAdmission;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\{NativeDomainGuard, UserDeletionSchema};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{
    HolderPricing, NativeCatalogue, PriceCatalogue, PricingRules,
};
use Paymenter\Extensions\Servers\Domains\Holding\Identity\{NativeIdentity, NativeUserDeletion};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Tests\{FakeClock,FakeRegistrar};
$root=getenv('USERDEL_BARRIERS');expect(is_dir($root),'Private barriers required');
$phase=getenv('USERDEL_PHASE');$case=getenv('USERDEL_CASE');$prefix=(string)getenv('SCHEMA_PREFIX');
$signal=static fn(string $name)=>file_put_contents($root.'/'.$case.'-'.$name,'ready');
$wait=static function(string $name)use($root,$case):void {
    $end=mariadbClock()+25;while(!is_file($root.'/'.$case.'-'.$name)){if(mariadbClock()>$end){throw new RuntimeException('Barrier timeout: '.$name);}usleep(10000);}
};
if($phase==='seed'){
    Artisan::call('migrate',['--force'=>true]);
    if($prefix!==''){foreach(Schema::getTableListing(DB::connection()->getDatabaseName(),false)as$name){Schema::rename($name,$prefix.$name);}}
}
if($prefix!==''){config(['database.connections.mysql.prefix'=>$prefix]);DB::purge('mysql');Schema::clearResolvedInstance('db.schema');}
Queue::fake();
if($phase==='seed'){
    extract(commerceFixture(true));$ids=[];
    expect(Schema::hasIndex('domains_operations',['service_id']),'MariaDB service operations index exists');
    DB::beginTransaction();
    try{
        for($i=1;$i<=200;$i++){
            DB::table('domains_operations')->insert(['server_id'=>1,'registrar_key'=>'enom','domain_id'=>1000+$i,'service_id'=>2000+$i,
                'operation_key'=>'service-index-'.$i,'action'=>'register','state'=>'held']);
        }
        // Match the deletion read with no domain/invoice matches, plus its cancellation/adoption twins.
        $queries=[
            'user_deletion'=>\Paymenter\Extensions\Servers\Domains\Models\Operation::where(fn($q)=>$q->whereIn('domain_id',[])->orWhereIn('service_id',[2001])->orWhereIn('invoice_id',[]))->orderBy('id')->lockForUpdate()->select('id'),
            'cancellation'=>\Paymenter\Extensions\Servers\Domains\Models\Operation::where('service_id',2001)->orderBy('id')->lockForUpdate(),
            'adoption'=>\Paymenter\Extensions\Servers\Domains\Models\Operation::where(fn($q)=>$q->where('service_id',2001))->orderBy('id')->limit(101)->lockForUpdate(),
        ];
        foreach($queries as$kind=>$query){
            $plan=DB::select('EXPLAIN '.$query->toSql(),$query->getBindings());
            expect(count($plan)===1&&str_contains((string)$plan[0]->key,'domains_operations_service_id_index'),'MariaDB '.$kind.' selects service operations index');
            echo 'Service operation EXPLAIN: '.json_encode(['query'=>$kind,'prefix'=>$prefix,'plan'=>$plan])."\n";
        }
    }finally{DB::rollBack();}

    foreach(['intent','checkout','snapshot','receipt']as$name){$ids[$name]=commerceUser()->id;}
    file_put_contents($root.'/owners.json',json_encode($ids,JSON_THROW_ON_ERROR));
    echo "Seeded real native MariaDB checkout fixtures.\n";$nativeSuccessful=true;return;
}
$ids=json_decode(file_get_contents($root.'/owners.json'),true,512,JSON_THROW_ON_ERROR);$user=User::findOrFail($ids[$case]);
require __DIR__.'/mariadb-commerce.php';
$name=placeholderComFixtureName($case.'-user-deletion-placeholder.com');
if($phase==='checkout'){
    $cart=commerceCart($user);commerceAdd($cart,$native->product(Tld::where('registrar_key','enom')->sole(),'register'),$name);
    $signal('ready');
    if($case==='intent'){$wait('intent');}
    if($case==='snapshot'){$wait('snapshot');}
    if($case==='checkout'){
        Event::listen(\App\Events\Order\Creating::class,static function()use($signal,$wait,$root,$case):void {
            $signal('admitted');$wait('delete-start');$end=mariadbClock()+25;
            // Only the deletion connection waiting on this checkout's native users row counts.
            $users='`'.DB::getDatabaseName().'`.`'.DB::getTablePrefix().(new User)->getTable().'`';$deleter=(int)file_get_contents($root.'/'.$case.'-delete-connection');
            $waits=static fn():int=>(int)DB::selectOne('SELECT COUNT(*) AS n FROM information_schema.INNODB_LOCK_WAITS w'
                .' JOIN information_schema.INNODB_TRX r ON r.trx_id=w.requesting_trx_id JOIN information_schema.INNODB_TRX b ON b.trx_id=w.blocking_trx_id'
                .' JOIN information_schema.INNODB_LOCKS l ON l.lock_id=w.requested_lock_id'
                .' WHERE r.trx_mysql_thread_id=? AND b.trx_mysql_thread_id=CONNECTION_ID() AND l.lock_table=?',[$deleter,$users])->n;
            same(0,$waits(),'No lock wait before deletion starts');$signal('baseline');
            // InnoDB rebuilds these tables only after 0.1 s without a read; faster polls keep re-reading the empty baseline.
            do{
                if(mariadbClock()>$end){throw new RuntimeException('Native deletion did not wait on the checkout user lock.');}usleep(200000);
            }while($waits()===0);
            file_put_contents($root.'/'.$case.'-lock-wait','proved');
        });
    }
    $page=commerceCheckout($user,$cart);
    if($case==='receipt'){
        // A native receipt holds the customer's invoice. It locks no customer row, so deletion waits on the invoice and then decides.
        $invoice=(int)Domain::where('domain',$name)->sole()->operations()->sole()->invoice_id;
        DB::beginTransaction();\App\Models\Invoice::whereKey($invoice)->lockForUpdate()->firstOrFail();$signal('invoice-locked');$wait('delete-start');
        $deleter=(int)file_get_contents($root.'/'.$case.'-delete-connection');$end=mariadbClock()+25;
        $invoices='`'.DB::getDatabaseName().'`.`'.DB::getTablePrefix().'invoices`';
        while((int)DB::selectOne('SELECT COUNT(*) AS n FROM information_schema.INNODB_LOCK_WAITS w'
            .' JOIN information_schema.INNODB_TRX r ON r.trx_id=w.requesting_trx_id JOIN information_schema.INNODB_TRX b ON b.trx_id=w.blocking_trx_id'
            .' JOIN information_schema.INNODB_LOCKS l ON l.lock_id=w.requested_lock_id'
            .' WHERE r.trx_mysql_thread_id=? AND b.trx_mysql_thread_id=CONNECTION_ID() AND l.lock_table=?',[$deleter,$invoices])->n===0){
            if(mariadbClock()>$end){throw new RuntimeException('Native deletion did not wait on the receipt invoice.');}usleep(200000);
        }
        file_put_contents($root.'/'.$case.'-lock-wait','proved');
        \App\Helpers\ExtensionHelper::addPayment($invoice,null,'1.00','0.00','userdel-receipt-'.$prefix);
        DB::commit();
        same(1,\App\Models\InvoiceTransaction::where('invoice_id',$invoice)->count(),'The receipt commits while deletion waits');
    }
    if($case==='intent'){$page->assertDispatched('notify',fn($event,$params)=>$params[0]===['message'=>NativeUserDeletion::PENDING,'type'=>'error']);same(0,Domain::where('domain',$name)->count(),'Intent-first creates no holding');}
    else{same(1,Domain::where('domain',$name)->count(),'Checkout commits its retained holding');}
    $signal('checkout-done');
}else{
    $wait('ready');
    if($case==='intent'){
        User::deleting(static function(User $u)use($signal,$wait):void{$signal('intent');$wait('checkout-done');});
        $user->delete();expect(!User::whereKey($user->id)->exists(),'Intent-first deletes safely');
        same(0,Domain::where('user_id',$user->id)->count(),'Intent-first leaves no orphan');
    }else{
        if($case==='snapshot'){DB::beginTransaction();Domain::count();$signal('snapshot');$wait('checkout-done');}
        elseif($case==='receipt'){$wait('invoice-locked');file_put_contents($root.'/'.$case.'-delete-connection',(string)DB::selectOne('SELECT CONNECTION_ID() AS id')->id);$signal('delete-start');}
        else{$wait('admitted');file_put_contents($root.'/'.$case.'-delete-connection',(string)DB::selectOne('SELECT CONNECTION_ID() AS id')->id);$signal('delete-start');$wait('baseline');}
        $refused=false;try{$user->delete();}catch(DomainException $e){same(NativeUserDeletion::RETAINED,$e->getMessage(),'Current retained-owner refusal');$refused=true;}
        expect($refused,'Checkout-first deletion refuses');
        if($case==='snapshot'){DB::rollBack();}
        $holding=Domain::where('domain',$name)->sole();expect(User::whereKey($user->id)->exists()&&Service::whereKey($holding->service_id)->exists(),'Owner and native service retained');
        expect(!DB::table(UserDeletionSchema::TABLE)->where('user_id',$user->id)->exists(),'Refusal creates no intent');
    }
}
echo json_encode(['complete'=>true,'phase'=>$phase,'case'=>$case,'prefix'=>$prefix])."\n";$nativeSuccessful=true;
