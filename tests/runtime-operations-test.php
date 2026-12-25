<?php
// Offline operations-only runtime regression.
declare(strict_types=1);
require __DIR__.'/Support/transfer-fixture.php';
use Illuminate\Support\Facades\{Cache,DB,Queue};
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\{RuntimeComposition, RuntimePorts};
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteFeatures;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalAcceptance;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\{Registration,Management};
use Paymenter\Extensions\Servers\Domains\Jobs\RunOperation;

$cart=commerceCart($user);commerceAdd($cart,$native->product($tlds[0],'register'),placeholderComFixtureName('operation-sweep-seed-placeholder.com'));commerceCheckout($user,$cart)->assertHasNoErrors();
$seed=Domain::where('domain','operation-sweep-seed-placeholder.com')->sole()->operations()->sole();
$seed->update(['state'=>'held','safe_code'=>'staff_review_required']);$domain=$seed->domain;
$original=(array)DB::table('domains_operations')->find($seed->id);unset($original['id']);
$features=new WriteFeatures(transfer:true);$makeTransfer(0,$features);$offline=static fn()=>throw new LogicException('Unused wire');
$ports=app(RuntimePorts::class);$ports->register($binding->fingerprint,fn()=>RuntimeComposition::make($binding,$freshBindings,$clock,$features,$accepted,new RenewalAcceptance($binding,true,true,25),new TransferPrecheck($rdap),new Registration($binding,$offline),$protocol,$offline,new Management($binding,$offline)));
app()->instance(TransferInputs::class,$inputs);
$ids=[];$worker=new RuntimeWork($clock,$ports);
for($i=0;$i<28;$i++){
    if($i===4){
        $transfer=$newTransfer(placeholderComFixtureName('operation-priority-placeholder.com'));$worker->operation($transfer->id);$transfer->refresh();
        $policy=$transfer->policy;$policy['reconciliation']['capacity_wait_since']=$clock->now()->getTimestamp()-120;
        DB::table('domains_operations')->where('id',$transfer->id)->update(['policy'=>encrypt(json_encode($policy),false)]);
        $clock->instant=$clock->now()->modify('+10 minutes');
    }
    $ids[]=DB::table('domains_operations')->insertGetId([...$original,'invoice_item_id'=>null,'operation_key'=>'operation-sweep-'.$i,'state'=>'queued',
        'authority_generation'=>$i===0?(int)$original['authority_generation']+1:$original['authority_generation']]);
}
$missed=$newTransfer(placeholderComFixtureName('operation-missed-paid-placeholder.com'),0,false,true);
DB::table('invoices')->where('id',$missed->invoice_id)->update(['status'=>'paid']);App\Models\InvoiceTransaction::create(['invoice_id'=>$missed->invoice_id,'amount'=>$missed->amount,'fee'=>'0.00','status'=>'succeeded']);
Queue::fake();
$tables=['domains_domains','domains_tlds','domains_prices','domains_observation_work','invoices','invoice_items','invoice_transactions','services','credits'];
$snapshot=static fn()=>array_map(static fn($t)=>DB::table($t)->orderBy('id')->get()->toJson(),$tables);
$before=$snapshot();$extra=0;$narrow=new RuntimePorts;$narrow->registerInitialManagedRecordObservations(static function()use(&$extra){$extra++;});
$runtime=new RuntimeWork($clock,$narrow);$seen=static fn()=>Queue::pushed(RunOperation::class)->map(fn($job)=>$job->operationId)->unique()->values()->all();
// The first reordered transfer enters dispatch; time then runs out while all lower IDs still await their visit.
$interrupted=false;
Operation::retrieved(static function($op)use($transfer,$clock,&$interrupted){
    if(!$interrupted&&$op->id===$transfer->id&&in_array('enqueue',array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS,40),'function'),true)){
        $interrupted=true;$clock->instant=$clock->now()->modify('+781 seconds');
    }
});
$runtime->tickOperations();expect($interrupted,'The priority transfer reached actual dispatch');
same([$transfer->id],$seen(),'Interrupted reordered page has not entered any lower operation');
for($turn=0;$turn<5;$turn++){Cache::flush();$clock->instant=$clock->now()->modify('+61 seconds');$runtime->tickOperations();}
expect(!in_array($ids[0],$seen(),true)&&!array_diff([...array_slice($ids,1),$missed->id],$seen()),'Every eligible lower ID and the missed paid order recover through wrap');
$beforeRepeat=Queue::pushed(RunOperation::class)->count();$runtime->tickOperations();same($beforeRepeat,Queue::pushed(RunOperation::class)->count(),'An early repeated account turn remains deferred');
same(0,$extra,'Operation mode does not run optional observations');
same($before,$snapshot(),'Operation mode leaves domains, prices, native money and optional schedules untouched');
$writes=$state->calls;(new RunOperation($missed->id))->handle($worker);
$worker->invoice($missed->invoice_id);(new RunOperation($missed->id))->handle($worker);
same([...$writes,'TP_CreateOrder'],$state->calls,'Recovered native paid receipt and repeated hook/job use one physical send');
$runtime->tick();
DB::table('domains_operations')->insert([...$original,'invoice_item_id'=>null,'operation_key'=>'unreadable-priority','state'=>'queued','policy'=>'unreadable']);
foreach(['renewal_definitely_unsent','registration_correction_required'] as $code){
    $id=DB::table('domains_operations')->insertGetId([...$original,'invoice_item_id'=>null,'operation_key'=>$code,'action'=>$code==='renewal_definitely_unsent'?'renew':'register','state'=>$code==='renewal_definitely_unsent'?'held':'succeeded','safe_code'=>$code]);
    for($turn=0;$turn<3&&!in_array($id,$seen(),true);$turn++){Cache::flush();$clock->instant=$clock->now()->modify('+61 seconds');$runtime->tickOperations();}
    expect(in_array($id,$seen(),true),'Existing held renewal and correction work remain dispatchable');
}
// Changes that were never sent go first, and time can run out on them too. The next one waits for another pass.
$free=array_map(static fn($i)=>DB::table('domains_operations')->insertGetId([...$original,'invoice_item_id'=>null,'operation_key'=>'free-'.$i,'state'=>'queued','safe_code'=>null,'funding_basis'=>'non_billable_management']),[0,1]);$entered=[];
Operation::retrieved(static function($op)use($free,$clock,&$entered){
    if(!in_array($op->id,[...array_diff($free,$entered)],true)||!in_array('enqueue',array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS,40),'function'),true)){return;}
    $entered[]=$op->id;$clock->instant=$clock->now()->modify('+781 seconds');
});
Cache::flush();$clock->instant=$clock->now()->modify('+61 seconds');$runtime->tickOperations();same([$free[0]],$entered,'No change starts after the time ran out');
$nativeSuccessful=true;echo "Bounded operations-only dispatch, missed paid hook, producer isolation passed.\n";
