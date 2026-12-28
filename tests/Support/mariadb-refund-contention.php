<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Two native connections, no provider calls.
// A holder takes a row the refund credit needs after its tentative credit write: real deadlocks and lock wait timeouts.
// Inversion: the holder takes an invoice, then the customer (AeStripe's order); Domains keeps customer before invoice.
declare(strict_types=1);
require_once __DIR__.'/acquisition-evidence-fixture.php';
$deferDomainsBootstrap=true;require __DIR__.'/mariadb-bootstrap.php';
require __DIR__.'/commerce.php';require __DIR__.'/native-commerce.php';
PHPUnit\TextUI\Configuration\Registry::init((new PHPUnit\TextUI\CliArguments\Builder)->fromParameters([]),PHPUnit\TextUI\XmlConfiguration\DefaultConfiguration::create());
use App\Models\{Credit,InvoiceTransaction,Role};
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\{DB,Event,Queue};
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain,Operation,Tld};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeIntentSchema;
use Paymenter\Extensions\Servers\Domains\Money\Allocations\FundsWaits;
use Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds;
use Paymenter\Extensions\Servers\Domains\Renewal\RenewalRequest;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAuthority;
// Every native process of this scenario opens the seeded tables under its prefix.
config(['database.connections.mysql.prefix'=>(string)getenv('SCHEMA_PREFIX')]);DB::purge('mysql');
$root=(string)getenv('REFUND_BARRIERS');expect(is_dir($root),'Private barriers required');$role=getenv('REFUND_ROLE');
$signal=static fn(string $step)=>file_put_contents($root.'/'.$step,'ready');
$wait=static function(string $step)use($root):void {
    $end=mariadbClock()+25;while(!is_file($root.'/'.$step)){if(mariadbClock()>$end){throw new RuntimeException('Barrier timeout: '.$step);}usleep(10000);}
};
// retry: one deadlock, then the fresh retry credits. deferred: two deadlocks, queued, next sweep credits. timeout: two lock wait timeouts.
// inversion-retry and inversion-deferred: the same contracts when the holder locks invoice before customer.
// funds: two deadlocks in the funds wait closure, queued with no staff review, next sweep closes it.
// own-invoice: the customer's invoice stays busy in the first step, so staff are told to try again and nothing changes.
// receipt: one invoice with 30 of the shop's 100 notes. Every other invoice's notes and every other owner's settings are held and nothing waits.
// neighbours: a shop of 3,000 invoices, 400 of them this customer's. Every other customer's rows are held and nothing waits.
// busy: a lock wait timeout in the renewal authority read is the named retryable error, with nothing changed or queued.
$cases=['retry'=>1,'deferred'=>2,'timeout'=>2,'inversion-retry'=>1,'inversion-deferred'=>2,'funds'=>2,'busy'=>1,'own-invoice'=>1,'receipt'=>1,'neighbours'=>1];
Queue::fake();
if($role==='holder'){
    DB::statement('SET SESSION innodb_lock_wait_timeout=10');
    foreach($cases as $case=>$rounds){
        $wait($case.'-ready');$blocker=(int)file_get_contents($root.'/blocker');$domain=(int)file_get_contents($root.'/'.$case.'-domain');
        $inversion=str_starts_with($case,'inversion-');$customer=(int)file_get_contents($root.'/'.$case.'-customer');
        if($case==='busy'){DB::beginTransaction();Domain::whereKey($domain)->lockForUpdate()->first();$signal('busy-locked-1');$wait('busy-done');DB::rollBack();continue;}
        if($case==='own-invoice'){DB::beginTransaction();DB::table('invoices')->where('user_id',$customer)->lockForUpdate()->get();$signal($case.'-locked');$wait($case.'-done');DB::rollBack();continue;}
        if($case==='receipt'){
            $own=(int)DB::table('domains_operations')->where('domain_id',$domain)->value('invoice_id');$server=(int)Domain::findOrFail($domain)->server_id;
            $others=['adjustment_notes'=>DB::table('adjustment_notes')->where('invoice_id','<>',$own)->pluck('id'),
                'settings'=>DB::table('settings')->whereNot(fn($q)=>$q->where(['settingable_type'=>(new App\Models\Server)->getMorphClass(),'settingable_id'=>$server]))->pluck('id')];
            DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');DB::beginTransaction();
            foreach($others as $table=>$ids){expect($ids->isNotEmpty(),'Others have rows in '.$table);foreach($ids as $id){expect(DB::table($table)->where('id',$id)->lockForUpdate()->value('id')!==null,'Neighbour row held');}}
            $signal($case.'-locked');$wait($case.'-done');DB::rollBack();continue;
        }
        if($case==='neighbours'){
            $others=['invoices'=>DB::table('invoices')->where('user_id','<>',$customer)->pluck('id')];
            foreach(['invoice_items','adjustment_notes'] as $table){$others[$table]=DB::table($table)->whereIn('invoice_id',DB::table('invoices')->where('user_id','<>',$customer)->select('id'))->pluck('id');}
            $d=Domain::findOrFail($domain);$service=(new App\Models\Service)->getMorphClass();$user=(new App\Models\User)->getMorphClass();
            $others+=['credits'=>DB::table('credits')->where('user_id','<>',$customer)->pluck('id'),'domains_operations'=>DB::table('domains_operations')->where('domain_id','<>',$domain)->pluck('id'),
                'properties'=>DB::table('properties')->whereNot(fn($q)=>$q->where(['model_type'=>$user,'model_id'=>$customer]))->whereNot(fn($q)=>$q->where(['model_type'=>$service,'model_id'=>$d->service_id]))->pluck('id'),
                'users'=>DB::table('users')->where('id','<>',$customer)->whereNull('role_id')->pluck('id')];
            foreach($others as $table=>$ids){expect($ids->isNotEmpty(),'Another customer has rows in '.$table);}
            DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');DB::beginTransaction();
            // One row a statement: a list of keys may read, and keep, the customer's own rows as well.
            foreach($others as $table=>$ids){foreach($ids as $id){expect(DB::table($table)->where('id',$id)->lockForUpdate()->value('id')!==null,'Neighbour row held');}}
            $signal($case.'-locked');$wait($case.'-done');DB::rollBack();continue;
        }
        for($round=1;$round<=$rounds;$round++){
            DB::beginTransaction();
            if($case!=='timeout'){
                // Enough undo makes InnoDB choose the refund as the deadlock victim.
                foreach(array_chunk(range(1,1000),250) as $chunk){DB::table('jobs')->insert(array_map(static fn($i)=>['queue'=>'ballast','payload'=>'{}','attempts'=>0,'available_at'=>1,'created_at'=>1],$chunk));}
            }
            if($inversion){DB::table('invoices')->where('id',(int)file_get_contents($root.'/other-invoice'))->lockForUpdate()->first();}
            else{DB::table('users')->where('id',$blocker)->lockForUpdate()->first();}
            $signal($case.'-locked-'.$round);
            if($case==='timeout'){$wait('timeout-done');DB::rollBack();break;}
            $wait($case.'-credited-'.$round);
            try{$inversion?DB::table('users')->where('id',$customer)->lockForUpdate()->first():Domain::whereKey($domain)->lockForUpdate()->first();}
            catch(QueryException $e){throw new RuntimeException('The holder was chosen as the deadlock victim: '.($e->errorInfo[1]??'unknown'));}
            // The customer lock is free only after the victim rolled back: none of its credit is committed.
            if($inversion){expect((float)DB::table('credits')->where('user_id',$customer)->sum('amount')===0.0,$case.' round '.$round.': the victim committed no credit');}
            DB::rollBack();
        }
    }
    echo json_encode(['complete'=>true,'role'=>$role])."\n";$nativeSuccessful=true;return;
}
expect($role==='victim','Known role');
require __DIR__.'/mariadb-commerce.php';
app()->instance(Paymenter\Extensions\Servers\Domains\Contracts\ReadLimiter::class,new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget($clock));
// The base revision reaches its first defect instead of a missing class.
NativeIntentSchema::install();
// Only the timeout and busy cases expect a lock wait to run out. Elsewhere the holder's rollback may be slow on a loaded host.
$patience=static fn(int $seconds)=>DB::statement('SET SESSION innodb_lock_wait_timeout='.$seconds);$patience(20);
$refunds=new Refunds($clock);app()->instance(Refunds::class,$refunds);
// This database already has customers from other scenarios, some deleted.
$person=static fn():App\Models\User=>App\Models\User::create(['first_name'=>'Test','last_name'=>'Refund','email'=>'refund-'.((int)App\Models\User::max('id')+1).'@example.com','password'=>'test-password']);
$staff=$person();$staff->update(['role_id'=>Role::create(['name'=>'Contention refunds','permissions'=>['admin.domains.manage','admin.invoices.update']])->id]);
file_put_contents($root.'/blocker',(string)$person()->id);
// Another customer's invoice: outside the refund's locks, so the holder can take it before the refund customer.
file_put_contents($root.'/other-invoice',(string)DB::table('invoices')->insertGetId(['user_id'=>(int)file_get_contents($root.'/blocker'),'status'=>'pending','currency_code'=>'USD','created_at'=>now(),'updated_at'=>now()]));
$product=$native->product(Tld::where('registrar_key','enom')->sole(),'register');
$order=static function(string $name)use($product,$clock,$person):Operation {
    Carbon\Carbon::setTestNow($clock->now());$user=$person();
    foreach(['address'=>'1 Synthetic Street','city'=>'Seattle','state'=>'WA','zip'=>'98101','country'=>'US','phone'=>'(206) 555-0100'] as $key=>$value){$user->properties()->create(['key'=>$key,'name'=>$key,'value'=>$value]);}
    $cart=commerceCart($user);commerceAdd($cart,$product,$name);commerceCheckout($user,$cart)->assertHasNoErrors();
    $op=Domain::where('domain',$name)->sole()->operations()->sole();
    DB::table('invoices')->where('id',$op->invoice_id)->update(['status'=>'paid']);
    InvoiceTransaction::create(['invoice_id'=>$op->invoice_id,'amount'=>$op->amount,'fee'=>'0.00','status'=>'succeeded']);
    $op->update(['state'=>'held','safe_code'=>'staff_review']);return $op->fresh();
};
$credits=static fn(Operation $op):array=>DB::table('credits')->where('user_id',Domain::findOrFail($op->domain_id)->user_id)->get()->map(fn($r)=>(array)$r)->all();
$state=static fn(Operation $op):array=>['credits'=>$credits($op),'operation'=>(array)DB::table('domains_operations')->where('id',$op->id)->first(),
    'alerts'=>DB::table('domains_obligation_alerts')->where('operation_id',$op->id)->get()->map(fn($r)=>(array)$r)->all(),
    'audit'=>DB::table(Paymenter\Extensions\Servers\Domains\Audit\Audit::TABLE)->count()];
$balance=static fn(Operation $op):int=>PricingRule::minor((string)(DB::table('credits')->where('user_id',Domain::findOrFail($op->domain_id)->user_id)->value('amount')??'0.00'));
$armed=null;$attempts=0;$snapshot=null;
// The staff decision commits first; everything after it must roll back when the credit is deferred.
Event::listen(TransactionCommitted::class,static function()use(&$armed,&$snapshot,$state):void {
    if($armed&&$snapshot===null&&DB::transactionLevel()===0){$snapshot=$state($armed['op']);}
});
$contend=static function()use(&$armed,&$attempts,$signal,$wait,$root,$credits,$balance):void {
    $attempts++;[$case,$rounds,$op]=[$armed['case'],$armed['rounds'],$armed['op']];
    same(1,DB::transactionLevel(),$case.': the credit write runs in the one outer transaction');
    // Inside the retry, nothing of the first attempt remains on the operation.
    same(null,MoneyFacts::returnOf(Operation::findOrFail($op->id)),$case.' attempt '.$attempts.': no earlier refund survives');
    $inversion=str_starts_with($case,'inversion-');
    // Each attempt writes the whole refund once: nothing of a rolled-back attempt is added to it.
    if($inversion){same(PricingRule::minor($op->amount),$balance($op),$case.' attempt '.$attempts.': the credit row holds this attempt only');}
    if($attempts>$rounds){return;}
    if($case!=='timeout'||$attempts===1){$wait($case.'-locked-'.$attempts);}
    $signal($case.'-credited-'.$attempts);
    // After its credit write the refund needs an invoice the holder took before the customer: a lock order inversion.
    if($inversion){DB::table('invoices')->where('id',(int)file_get_contents($root.'/other-invoice'))->lockForUpdate()->first();}
    else{DB::table('users')->where('id',(int)file_get_contents($root.'/blocker'))->lockForUpdate()->first();}
};
Credit::saved(static function()use(&$armed,$contend):void { if($armed&&$armed['case']!=='funds'){$contend();} });
Operation::updating(static function(Operation $row)use(&$armed,$contend):void {
    if($armed&&$armed['case']==='funds'&&$row->isDirty('state')&&$row->state==='rejected'){$contend();}
});
$orders=[];foreach($cases as $case=>$rounds){$orders[$case]=$order(placeholderComFixtureName('refund-'.$case.'-contention-placeholder.com'));}
// Holding locks route through the installed catalogue contract, which names the real adapters, not the checkout fixture subclasses.
$fixtures=[];foreach([
    \Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartAdmission::class,
    \Paymenter\Extensions\Servers\Domains\Registration\Checkout\CheckoutEligibility::class,
    \Paymenter\Extensions\Servers\Domains\Storefront\Storefront::class,
    \Paymenter\Extensions\Servers\Domains\Registration\Checkout\PayCheck::class,
    \Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\NativeCatalogue::class,
    \Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites::class,
    \Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PriceCatalogue::class,
] as $type){
    if(app()->bound($type)){$fixtures[$type]=app($type);app()->offsetUnset($type);}
}
$ports=new \Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts;app()->instance(\Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts::class,$ports);
$ports->registerInitialManagedRecordObservations(\Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime::initialManagedRecordObservations(...));
DB::transaction(static fn()=>Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks::take($orders['retry']->domain));
foreach($fixtures as $type=>$fixture){app()->instance($type,$fixture);}
$proofs=[];
foreach($cases as $case=>$rounds){
    $op=$orders[$case];
    $account=Account::where('server_id',$op->server_id)->sole();
    file_put_contents($root.'/'.$case.'-domain',(string)$op->domain_id);
    file_put_contents($root.'/'.$case.'-customer',(string)Domain::findOrFail($op->domain_id)->user_id);
    if($case==='busy'){
        // The lock wait comes before any anchor check, so a held order's anchor is enough.
        $signal('busy-ready');$wait('busy-locked-1');$before=$state($op);$d=Domain::findOrFail($op->domain_id);
        $patience(1);
        try{app(RenewalAuthority::class)->capture(new RenewalRequest((int)$d->id,max(1,(int)$d->authority_generation),max(1,(int)$d->confirmed_revision),'2030-01-01',null));$thrown=null;}
        catch(Throwable $error){$thrown=$error;}
        $patience(20);$signal('busy-done');
        same([\Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalBusy::class,1205],[$thrown===null?null:$thrown::class,(int)($thrown?->getPrevious()?->errorInfo[1]??0)],'busy: a lock wait timeout in the authority read is the named retryable error');
        same($before,$state($op),'busy: nothing changed');
        $proofs[]=$case;continue;
    }
    if($case==='own-invoice'){
        $signal($case.'-ready');$wait($case.'-locked');$before=$state($op);$patience(1);
        foreach(['refund'=>fn()=>$refunds->refundHeld($staff,$op->id,'customer_cancelled'),
            'order cancellation'=>fn()=>app(Paymenter\Extensions\Servers\Domains\Registration\Checkout\AcquisitionRetirement::class)->retire((int)$op->domain_id,$staff,null,'Synthetic busy invoice')] as $step=>$run){
            try{$run();$refused=null;}catch(Throwable $error){$refused=$error;}
            same([Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReviewRefused::class,Paymenter\Extensions\Servers\Domains\Money\MoneyDecisions::BUSY],
                [$refused===null?null:$refused::class,$refused?->getMessage()],$case.': staff read that the '.$step.' can be tried again');
        }
        $patience(20);$signal($case.'-done');
        same($before,$state($op),$case.': nothing changed');
        $proofs[]=$case;continue;
    }
    if($case==='receipt'){
        $invoice=(int)$op->invoice_id;$rest=DB::table('invoices')->where('id','<>',$invoice)->pluck('id')->all();$at=now();DB::table('adjustment_notes')->delete();
        DB::table('adjustment_notes')->insert(array_map(static fn(int $i)=>['invoice_id'=>$i%10<3?$invoice:$rest[$i%count($rest)],'type'=>'credit','amount'=>'0.00','created_at'=>$at,'updated_at'=>$at],range(0,99)));
        DB::statement('ANALYZE TABLE '.DB::getTablePrefix().'adjustment_notes');
        $signal($case.'-ready');$wait($case.'-locked');$patience(1);
        $take=static fn()=>Paymenter\Extensions\Servers\Domains\Money\Native\HoldingNativeLocks::receipt($invoice)->invoice->adjustmentNotes->pluck('invoice_id')->all();
        same(array_fill(0,30,$invoice),Paymenter\Extensions\Servers\Domains\Support\FreshTransaction::run($take),$case.': a receipt holds the notes of its own invoice alone');
        same(array_fill(0,30,$invoice),DB::transaction($take),$case.': so does a receipt in a repeatable read');
        $server=App\Models\Server::findOrFail(Domain::findOrFail($op->domain_id)->server_id);
        $settings=static fn()=>Paymenter\Extensions\Servers\Domains\Money\Native\HoldingNativeLocks::rows($server->settings()->getQuery())->pluck('id')->all();$own=$server->settings()->orderBy('id')->pluck('id')->all();
        same($own,Paymenter\Extensions\Servers\Domains\Support\FreshTransaction::run($settings),$case.': a decision holds the settings of its own server alone');
        same($own,DB::transaction($settings),$case.': so does a decision in a repeatable read');
        $patience(20);$signal($case.'-done');$proofs[]=$case;continue;
    }
    if($case==='neighbours'){
        $customer=(int)Domain::findOrFail($op->domain_id)->user_id;$first=(int)DB::table('invoices')->max('id')+1;
        $others=array_map(static fn()=>(int)$person()->id,range(1,10));$at=now();
        foreach(array_chunk(range(0,2999),500) as $some){
            DB::table('invoices')->insert(array_map(static fn(int $i)=>['id'=>$first+$i,'user_id'=>$i%15<2?$customer:$others[$i%10],'status'=>'paid','currency_code'=>'USD','created_at'=>$at,'updated_at'=>$at],$some));
            DB::table('invoice_items')->insert(array_map(static fn(int $i)=>['invoice_id'=>$first+$i,'price'=>'1.00','quantity'=>1,'description'=>'Synthetic hosting','created_at'=>$at,'updated_at'=>$at],$some));
            DB::table('adjustment_notes')->insert(array_values(array_map(static fn(int $i)=>['invoice_id'=>$first+$i,'type'=>'credit','amount'=>'0.00','created_at'=>$at,'updated_at'=>$at],array_filter($some,static fn(int $i)=>$i%4===0))));
        }
        foreach(['invoices','invoice_items','adjustment_notes'] as $table){DB::statement('ANALYZE TABLE '.DB::getTablePrefix().$table);}
        $mine=DB::table('invoices')->where('user_id',$customer)->count();expect($mine>400,'The customer has several hundred invoices');
        $signal($case.'-ready');$wait($case.'-locked');$patience(1);
        $rows=static fn(array $l):array=>[$l['invoices']->count(),$l['invoices']->pluck('user_id')->unique()->all(),$l['items']->count(),$l['invoices']->sum(fn($invoice)=>$invoice->adjustmentNotes->count())];
        $expected=[$mine,[$customer],DB::table('invoice_items')->join('invoices','invoices.id','=','invoice_id')->where('user_id',$customer)->count(),
            DB::table('adjustment_notes')->join('invoices','invoices.id','=','invoice_id')->where('user_id',$customer)->count()];
        // The two ways a decision opens: its own READ COMMITTED transaction, or a caller's with an older view.
        $take=static fn(bool $foreign)=>static fn()=>$rows(Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks::take(Domain::findOrFail($op->domain_id),foreignInvoices:$foreign));
        foreach([false,true] as $foreign){
            same($expected,Paymenter\Extensions\Servers\Domains\Support\FreshTransaction::run($take($foreign)),$case.': the decision holds this customer alone');
            same($expected,DB::transaction($take($foreign)),$case.': so does a decision in a repeatable read');
        }
        same(['amount'=>$op->amount,'currency'=>'USD'],$refunds->refundHeld($staff,$op->id,'customer_cancelled'),$case.': the refund finishes beside every other customer');
        $patience(20);$signal($case.'-done');
        same(PricingRule::minor($op->amount),$balance($op),$case.': the credit is exact, once');
        $proofs[]=$case;continue;
    }
    if($case==='funds'){
        fixtureAcquisitionFundsWait($op, $clock->now()->modify('-4 days'));
        $op->refresh();
        $armed=['case'=>$case,'rounds'=>$rounds,'op'=>$op];$attempts=0;$signal($case.'-ready');
        FundsWaits::sweep($account,$clock->now());$armed=null;
        $reviews=DB::table('domains_obligation_alerts')->where('operation_id',$op->id)->where('code','funds_wait_review')->count();
        same(2,$attempts,'funds: contention is retried once, then deferred');
        same(['held',0],[$op->fresh()->state,$reviews],'funds: nothing closes and no staff review');
        FundsWaits::sweep($account,$clock->now());
        same('rejected',$op->fresh()->state,'funds: the next scan closes it');
        $proofs[]=$case;continue;
    }
    $armed=['case'=>$case,'rounds'=>$rounds,'op'=>$op];$attempts=0;$snapshot=null;$signal($case.'-ready');
    if($case==='timeout'){$patience(1);}
    $result=$refunds->refundHeld($staff,$op->id,'customer_cancelled');$armed=null;$patience(20);
    $repairs=DB::table('domains_obligation_alerts')->where('operation_id',$op->id)->where('code','refund_repair')->count();
    if(str_ends_with($case,'retry')){
        same(2,$attempts,'retry: one deadlock is retried once');
        same(['amount'=>$op->amount,'currency'=>'USD'],$result,'retry: the fresh retry credits');
        same(PricingRule::minor($op->amount),$balance($op),'retry: the credit is exact, once');
        same(0,$repairs,'retry: no repair');
    }else{
        same(2,$attempts,$case.': contention is retried once, then deferred');
        same(null,$result,$case.': a deferred refund reports nothing credited');
        same($snapshot,$state($op),$case.': no credit, funding, operation or audit change after the staff decision');
        same(0,$repairs,$case.': deferred refund needs no repair');
        if($case==='timeout'){$signal('timeout-done');}
        refundTurn();
        same(PricingRule::minor($op->amount),$balance($op),$case.': the next sweep credits exactly once');
        same(0,DB::table('domains_obligation_alerts')->where('operation_id',$op->id)->where('code','refund_repair')->count(),$case.': the sweep records no repair');
    }
    $proofs[]=$case;
}
echo json_encode(['complete'=>true,'role'=>$role,'cases'=>$proofs])."\n";$nativeSuccessful=true;
