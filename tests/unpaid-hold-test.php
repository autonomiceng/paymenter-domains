<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/stored-waits.php';
require_once __DIR__.'/Support/acquisition-evidence-fixture.php';
// Full fixture: expiry has to be proven on the real operations tick and the native invoice, service and credit rows.
require_once __DIR__.'/Support/reserved-fixtures.php';
require __DIR__.'/Support/acquisition-retirement.php';
require __DIR__.'/Support/reminder-mail.php';
use App\Admin\Resources\InvoiceResource\Pages\EditInvoice;
use App\Admin\Resources\InvoiceResource\RelationManagers\TransactionsRelationManager;
use App\Helpers\ExtensionHelper;
use App\Livewire\Invoices\Show;
use App\Models\{Credit,Invoice,InvoiceTransaction,Server,Service};
use Filament\Notifications\Notification;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\{DB,Event,Mail,Queue};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{CatalogueRate, PricingRule};
use Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeServiceRefusal;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts;
use Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds;
use Paymenter\Extensions\Servers\Domains\Operations\WriteHeld;
use Paymenter\Extensions\Servers\Domains\Operations\Work\{RuntimeSchema, RuntimeWork};
use Paymenter\Extensions\Servers\Domains\Mail\DomainNotice;
use Paymenter\Extensions\Servers\Domains\Models\{Account,Operation,Tld};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationWriter,Transition};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{
    AcquisitionRetirement, CheckoutEvidence, PayCheck, UnpaidAcquisitionProof, UnpaidHoldSetting,
};
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\Reminders;

require dirname(__DIR__).'/Domains/routes/web.php';app('router')->getRoutes()->refreshNameLookups();
if(class_exists(RuntimeSchema::class)){RuntimeSchema::install();}
Queue::fake();PayCheck::boot();
app()->instance(Refunds::class,new Refunds($clock));app()->instance(\Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims::class,$claims);
$serverId=(int)$tlds[0]->server_id;$runtime=new RuntimeWork($clock,new RuntimePorts);
$later=static function(int $minutes)use($clock):void {
    $clock->instant=$clock->now()->modify('+'.$minutes.' minutes');Carbon\Carbon::setTestNow($clock->now());Carbon\CarbonImmutable::setTestNow($clock->now());
};
$tick=static function()use($runtime):void {DB::table('domains_runtime_turns')->update(['due_at'=>0]);$runtime->tickOperations();};
$cash=static fn()=>number_format((float)Credit::where('user_id',$user->id)->where('currency_code','USD')->value('amount'),2,'.','');
$open=static fn($op)=>[Invoice::whereKey($op->invoice_id)->value('status'),$op->fresh()->only(['state','safe_code']),$op->domain->fresh()->reservation_name];

$old=$new(placeholderComFixtureName('hold-old-placeholder.com'),paid:false);
$debit=$new(placeholderComFixtureName('hold-debit-placeholder.com'),paid:false);InvoiceTransaction::create(['invoice_id'=>$debit->invoice_id,'amount'=>$debit->amount,'fee'=>'0.00','status'=>'processing']);
$kept=$new(placeholderComFixtureName('hold-kept-placeholder.com'),paid:false);DB::table('domains_operations')->where('id',$kept->id)->update(['state'=>'held','safe_code'=>'processing']);
$sent=$new(placeholderComFixtureName('hold-sent-placeholder.com'),paid:false);$sentToken=fixturePurchaseAttempt($sent, $clock->now());
$later(50);
$young=$new(placeholderComFixtureName('hold-young-placeholder.com'),paid:false);
$later(11);$tick();
same(['cancelled',['state'=>'rejected','safe_code'=>'acquisition_cancelled_unpaid'],null],$open($old),'Past the hold the name is free, on the tick the demo allows');
StoredWait::unpaid($debit,'pending')->check('A bank debit in flight keeps the order');same($debit->domain->domain,$debit->domain->fresh()->reservation_name,'A bank debit in flight keeps its name');
same(0,DB::table('domains_obligation_alerts')->where('domain_id',$debit->domain_id)->count(),'A bank debit in flight asks nobody');
same(['pending',['state'=>'held','safe_code'=>'processing'],$kept->domain->domain],$open($kept),'A saved reason keeps the order');
// Attempted history, not a wait: the row keeps the stored payment pair beside its own retained, sealed attempt.
same([['pending',StoredWait::seed('payment'),$sent->domain->domain],$sentToken->claimKey,true],[$open($sent),$sent->fresh()->acquisitionAttempt()?->claimKey(),$sent->fresh()->acquisitionAttempt()?->sealed()],'A sent attempt keeps the order');
StoredWait::unpaid($young,'pending')->check('Inside the hold nothing changes');same($young->domain->domain,$young->domain->fresh()->reservation_name,'Inside the hold the name stays reserved');
same(1,DB::table('domains_obligation_alerts')->where('domain_id',$sent->domain_id)->where('code','acquisition_retirement_review')->count(),'A refused close goes to staff');
// The full scan still visits a closed order for late money, and finds no renewal or correction to try.
$failed=[];Event::listen(MessageLogged::class,static function($log)use(&$failed):void {if($log->message==='Domains runtime work failed.'){$failed[]=$log->context;}});
DB::table('domains_runtime_turns')->update(['due_at'=>0]);$runtime->tick();
same([],array_values(array_filter($failed,static fn($f)=>$f['row_id']===(int)$old->domain_id)),'A closed order logs no failed work');
$later(40);$tick();same(1,DB::table('domains_obligation_alerts')->where('domain_id',$sent->domain_id)->where('code','acquisition_retirement_review')->count(),'Staff are asked once');
// The customer opens the closed invoice and sees it, with the notice. One who comes back to pay it goes to search.
Livewire::actingAs($user)->test(Show::class,['invoice'=>Invoice::findOrFail($old->invoice_id)]);
same(null,session('domains.closed'),'Opening the closed invoice shows it instead of sending the customer to search');
same('expired',PayCheck::closedOrder($user,Invoice::findOrFail($old->invoice_id))['why']??null,'The invoice says the order expired');
Livewire::withQueryParams(['pay'=>1])->actingAs($user)->test(Show::class,['invoice'=>Invoice::findOrFail($old->invoice_id)])->assertRedirect(route('domains.domains.search',['name'=>$old->domain->domain]));
same('expired',session('domains.closed.why'),'The search page says the order expired');
// Staff shorten the hold; a bad saved value never holds a name forever.
same(UnpaidHoldSetting::DEFAULT,UnpaidHoldSetting::minutes($serverId),'Sixty minutes by default');
$row=Server::findOrFail($serverId)->settings()->create(['key'=>UnpaidHoldSetting::KEY,'value'=>'5','type'=>'integer']);
$short=$new(placeholderComFixtureName('hold-short-placeholder.com'),paid:false);$later(6);$tick();
same('cancelled',Invoice::whereKey($short->invoice_id)->value('status'),'The saved hold applies');
$row->update(['value'=>'0']);same(UnpaidHoldSetting::DEFAULT,UnpaidHoldSetting::minutes($serverId),'A bad saved value uses the default');

// Only a taken name closes automatically after payment.
$refused=$new(placeholderComFixtureName('refused-placeholder.com'));$before=$cash();
$preflight->during=static fn()=>throw new WriteHeld('name_unavailable');$held=$engine->execute($refused->id);$preflight->during=null;
same(['held','name_unavailable'],[$held->state,$held->safe_code],'The refusal holds before the sweep');
$tick();$tick();
same(number_format((float)$before+(float)$refused->amount,2,'.',''),number_format((float)$cash(),2,'.',''),'One credit, once');
same('cancelled',Service::whereKey($refused->service_id)->value('status'),'The refused service closes');
$fresh=$refused->fresh();$o=OwnedDomains::order($fresh->domain,$fresh,Invoice::find($fresh->invoice_id));same(['state'=>'cancelled','kind'=>'registration','credit'=>\Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay::charge((string)$refused->amount).' added to account credit.'],$o,'The customer sees one plain state and the recorded credit');
// A transfer refusal can be fixed by the customer, so it stays with staff.
$transfer=$new(placeholderComFixtureName('refused-transfer-placeholder.com'),action:'transfer');DB::table('domains_operations')->where('id',$transfer->id)->update(['state'=>'held','safe_code'=>'name_unavailable']);
$tick();same('held',$transfer->fresh()->state,'A refused transfer keeps its hold');

// A premium name or missing local support still needs a staff decision.
$billing = staffUser(['admin.domains.manage', 'admin.invoices.update']);
foreach (['premium_name', 'order_not_supported'] as $code) {
    $order = $new(placeholderComFixtureName(str_replace('_', '-', $code).'-placeholder.com'));
    $preflight->during = static fn () => throw new WriteHeld($code);
    $held = $assertNoSend($order);
    $preflight->during = null;
    $before = nativeFinancialSnapshot($held);
    $tick(); $tick();
    same(['held', $code], [$held->refresh()->state, $held->safe_code], 'The paid registration stays with staff');
    same($before, nativeFinancialSnapshot($held), 'The sweep leaves the service, reservation and payment intact');
    $returned = app(Refunds::class)->refundHeld($billing, $held->id, 'staff_review');
    same(['amount' => $held->amount, 'currency' => 'USD'], $returned, 'Staff can still cancel and refund the paid line');
    same(null, app(Refunds::class)->creditRejected($held->id), 'The return cannot be applied twice');
}

// A form left open pays a closed order. Each path ends in credit for each payment, once, and nothing starts.
Mail::fake();$paidEvents=0;Event::listen(App\Events\Invoice\Paid::class,function()use(&$paidEvents):void {$paidEvents++;});
(new Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeDomainGuard(new \Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\HolderPricing(),$clock))->boot();AcquisitionRetirement::boot();app()->instance(Reminders::class,new Reminders($clock,$bindings));
$mails=static fn()=>Mail::queued(DomainNotice::class)->filter(fn($m)=>$m->emailTemplate->key==='domains_domain_order_refunded')->count();
$plus=static fn(string $cash,string ...$more)=>PricingRule::decimal(array_sum(array_map(PricingRule::minor(...),[$cash,...$more])));
$alerts=static fn($op)=>DB::table('domains_obligation_alerts')->where('domain_id',$op->domain_id)->where('code','acquisition_late_money')->count();
$closed=static fn($op)=>[Invoice::whereKey($op->invoice_id)->value('status'),Service::whereKey($op->service_id)->value('status'),$op->domain->fresh()->reservation_name];
$shut=static function($op)use($retirement):void {$retirement->closeUnpaid((int)$op->invoice_id,PayCheck::notice('expired'));};
foreach(['register','transfer'] as $action){
    $late=$new(placeholderComFixtureName('late-'.$action.'-placeholder.com'),paid:false,action:$action);$before=$cash();$sent=$mails();
    $hadCode = isset($late->payload['epp']);
    $shut($late);
    if ($action === 'transfer') {
        expect($hadCode && !array_key_exists('epp', $late->fresh()->payload), 'Unpaid closure clears the saved code');
    }
    ExtensionHelper::addPayment($late->invoice_id,null,amount:$late->amount);$tick();$tick();
    same(['cancelled','cancelled',null],$closed($late),$action.': the invoice stays closed, nothing starts and the name stays free');
    same($plus($before,$late->amount),$cash(),$action.': a full late payment becomes credit once');
    $retirement->inspect($late->domain_id);same([$sent+1,0,0],[$mails(),$paidEvents,$alerts($late)],$action.': one credit mail, no paid mail and nothing for staff');
    $fresh=$late->fresh();expect(str_contains(OwnedDomains::order($fresh->domain,$fresh,Invoice::find($fresh->invoice_id))['credit']??'',Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay::charge((string)$late->amount)),$action.': the customer sees the recorded credit amount');
}
Livewire::withQueryParams(['checkPayment'=>''])->actingAs($user)->test(Show::class,['invoice'=>Invoice::findOrFail($late->invoice_id)])->assertRedirect(route('domains.domains.search',['name'=>$late->domain->domain]));
same('paid_late',session('domains.closed')['why']??null,'A customer back from the pay form is not told they were not charged');Livewire::withQueryParams([]);
Notification::assertNotNotified(NativeServiceRefusal::CLOSED_INVOICE);

$parts=$new(placeholderComFixtureName('late-parts-placeholder.com'),paid:false);$before=$cash();$sent=$mails();$shut($parts);
ExtensionHelper::addPayment($parts->invoice_id,null,amount:'1.00');$tick();$tick();
same([$plus($before,'1.00'),$sent+1],[$cash(),$mails()],'A partial late payment becomes credit once');
ExtensionHelper::addFailedPayment($parts->invoice_id,null,amount:'1.00');ExtensionHelper::addProcessingPayment($parts->invoice_id,null,amount:'2.00',transactionId:'late-debit');ExtensionHelper::addPayment($parts->invoice_id,null,amount:'0.50');$tick();
same([$plus($before,'1.50'),$sent+2],[$cash(),$mails()],'A declined card or a debit in flight is not money yet');
$rest=PricingRule::decimal(PricingRule::minor($parts->amount)-350);ExtensionHelper::addPayment($parts->invoice_id,null,amount:'2.00',transactionId:'late-debit');ExtensionHelper::addPayment($parts->invoice_id,null,amount:$rest);$tick();$tick();
same([$plus($before,$parts->amount),$sent+3],[$cash(),$mails()],'Later payments credit only themselves');
same(['cancelled','cancelled',null],$closed($parts),'The payment that clears the balance starts nothing');

// Real checkout: two names and hosting on one invoice, so the stale form pays the old total while the rest sits on a new invoice.
$cart=commerceCart($user);commerceAdd($cart,$product,placeholderComFixtureName('late-mixed-one-placeholder.com'));commerceAdd($cart,$product,placeholderComFixtureName('late-mixed-two-placeholder.com'));
$hosting=commerceHosting();$cart->items()->create(['product_id'=>$hosting->id,'plan_id'=>$hosting->plans()->sole()->id,'config_options'=>[],'checkout_config'=>[],'quantity'=>1]);
commerceCheckout($user,$cart);$before=$cash();$bill=Invoice::findOrFail(Paymenter\Extensions\Servers\Domains\Models\Domain::where('domain','late-mixed-one-placeholder.com')->sole()->operations()->sole()->invoice_id);$total=(string)$bill->total;
$moved=$retirement->closeUnpaid((int)$bill->id,PayCheck::notice('expired'))['invoice'];$service=DB::table('invoice_items')->where('invoice_id',$moved)->value('reference_id');
ExtensionHelper::addPayment($bill->id,null,amount:$total);$tick();$tick();
same($plus($before,$total),$cash(),'The old total becomes credit once, however many names it held');
same(['cancelled','pending','pending'],[Invoice::whereKey($bill->id)->value('status'),Invoice::whereKey($moved)->value('status'),Service::whereKey($service)->value('status')],'The hosting waits on its own invoice and is not started by the old one');

$refused=$new(placeholderComFixtureName('late-refused-placeholder.com'),paid:false);$before=$cash();$shut($refused);
expect(DB::transaction(fn()=>\Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationWriter::at($clock->now())->claim((int)$refused->id,\Paymenter\Extensions\Servers\Domains\Operations\Authority\AcquisitionAttempt::key($refused->action),$clock->now()->modify('+360 seconds'))) instanceof \Paymenter\Extensions\Servers\Domains\Operations\Authority\AttemptToken,'A worker claimed the request');
ExtensionHelper::addPayment($refused->invoice_id,null,amount:$refused->amount);$tick();
same([$before,1],[$cash(),$alerts($refused)],'A request that may have started stops the credit and staff are told');

// Rows Paid before the invoice guard: core already started the services, so credit on top would pay twice. A person decides.
$stale=$new(placeholderComFixtureName('late-stale-paid-placeholder.com'),paid:false);$before=$cash();$sent=$mails();$shut($stale);ExtensionHelper::addPayment($stale->invoice_id,null,amount:$stale->amount);
DB::table('invoices')->where('id',$stale->invoice_id)->update(['status'=>'paid']);DB::table('services')->where('id',$stale->service_id)->update(['status'=>'active']);$tick();
same([$before,$sent,1],[$cash(),$mails(),$alerts($stale)],'An invoice already Paid gets no credit and staff are told');

// Real checkout across two accounts: both sweeps see the one payment, which credits once.
$other=$tlds[1];$binding=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(Account::where('server_id',$other->server_id)->sole());$kept=fixtureOfferFacts($binding);
$net=Tld::create(tldColumns(['server_id'=>$other->server_id,'registrar_key'=>$other->registrar_key,'account_fingerprint'=>$other->account_fingerprint,'tld'=>'net','catalogue_intent'=>\Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::json(new \Paymenter\Extensions\Servers\Domains\Catalogue\Intent(sell:true,longest:1,transfers:true)),'enabled'=>true,'min_years'=>1,'max_years'=>1]));
$accepted=fixtureObserveOfferFacts($fixturePorts,$fixtureClock,$binding,$kept->endings+['net'=>['register'=>[1],'renew'=>[1],'transfer'=>[1],'registry'=>true,'renewal_safe'=>true]]);
$rates=array_map(fn($a)=>new CatalogueRate($a,1,'6.00','synthetic',$clock->now(),$clock->now()->modify('+1 day')),['register','renew','transfer']);
fixtureObserveOfferEntry($fixturePorts,$fixtureClock,$binding,'net',$rates);
activeFixtureRepublish($fixturePorts,$fixtureClock,$net->id,$clock->now());
// A newly added ending has no previous seller row: select it through the current writer.
$netPorts=$fixturePorts;$netQuery=new \Paymenter\Extensions\Servers\Domains\Catalogue\Query($binding,['net'],'register');
$netPorts->apply(\Paymenter\Extensions\Servers\Domains\Catalogue\Edit::seller($binding,'net',['register','transfer']),
    $netPorts->readOffers($netQuery,\Paymenter\Extensions\Servers\Domains\Catalogue\Context::Staff)[0]->revision);
$cart=commerceCart($user);commerceAdd($cart,$product,placeholderComFixtureName('late-accounts-placeholder.com'));commerceAdd($cart,$native->product($net->fresh(),'register'),reservedFixtureName('example.net'));commerceCheckout($user,$cart);
$pair=Paymenter\Extensions\Servers\Domains\Models\Operation::whereIn('domain_id',Paymenter\Extensions\Servers\Domains\Models\Domain::whereIn('domain',['late-accounts-placeholder.com','example.net'])->pluck('id'))->orderBy('id')->get();
same(2,$pair->pluck('server_id')->unique()->count(),'One invoice, two accounts');$bill=Invoice::findOrFail($pair[0]->invoice_id);$total=(string)$bill->total;$before=$cash();$sent=$mails();
$retirement->closeUnpaid((int)$bill->id,PayCheck::notice('expired'));ExtensionHelper::addPayment($bill->id,null,amount:$total);$tick();$tick();
foreach($pair as $op){$retirement->inspect($op->domain_id);}
same([$plus($before,$total),$sent+1,0,0],[$cash(),$mails(),$alerts($pair[0]),$alerts($pair[1])],'One payment becomes one whole credit and one mail, and nothing for staff');

// Staff marking a closed invoice Paid, or recording a payment on it, are told why it stays closed. Other invoices stay quiet.
staffPanel();$billing=staffUser(['admin.invoices.view','admin.invoices.viewAny','admin.invoices.update','admin.invoice_transactions.viewAny','admin.invoice_transactions.create']);
Livewire::actingAs($billing)->test(EditInvoice::class,['record'=>$late->invoice_id])->fillForm(['status'=>'paid'])->call('save');
same('cancelled',Invoice::whereKey($late->invoice_id)->value('status'),'Staff Paid does not reopen a closed order');Notification::assertNotified(NativeServiceRefusal::CLOSED_INVOICE);
fixtureNotifications();
Livewire::actingAs($billing)->test(TransactionsRelationManager::class,['ownerRecord'=>Invoice::findOrFail($late->invoice_id),'pageClass'=>EditInvoice::class])->callTableAction('create',data:['amount'=>'0.10','fee'=>'0.00']);
same('cancelled',Invoice::whereKey($late->invoice_id)->value('status'),'A payment staff record stays on the closed path');Notification::assertNotified(NativeServiceRefusal::CLOSED_INVOICE);
// Under the balance core never saves the invoice; a payment that clears it saves it twice. Each gets one notice.
$small=$new(placeholderComFixtureName('late-small-placeholder.com'),paid:false);$shut($small);
$viewer=staffUser([...$billing->role->permissions,'admin.domains.view']);
foreach([[$billing,'1.00'],[$viewer,(string)bcsub((string)$small->amount,'1.00',2)]]as[$actor,$paying]){
    Livewire::actingAs($actor)->test(TransactionsRelationManager::class,['ownerRecord'=>Invoice::findOrFail($small->invoice_id),'pageClass'=>EditInvoice::class])->callTableAction('create',data:['amount'=>$paying,'fee'=>'0.00']);
    $notice=collect(fixtureNotifications())->where('title',NativeServiceRefusal::CLOSED_INVOICE)->sole();
    same($actor===$billing,str_contains($notice['body'],'Ask staff'),'Only staff without Domains access need someone else to check the return');
    expect(str_contains($notice['body'],'payment return'),'Both roles get the payment return step');
}
same('cancelled',Invoice::whereKey($small->invoice_id)->value('status'),'Paying it off keeps it closed');

// Funding is encrypted, so 100 settled orders cannot be skipped in SQL: the cursor still reaches an order behind them, then wraps for a new payment on an old one.
// Each settled order is its own closed checkout: domain, service, invoice line and sealed record, with its late payment already credited.
$refunds=app(Refunds::class);$account=Account::where('server_id',$serverId)->sole();$tick();
$raw=static fn(string $table,$id):array=>(array)DB::table($table)->find($id);$lateOp=$late->fresh();$creditId=(int)Credit::where('user_id',$user->id)->where('currency_code','USD')->value('id');
$copy=['domains_domains'=>$raw('domains_domains',$late->domain_id),'services'=>$raw('services',$late->service_id),'invoices'=>$raw('invoices',$late->invoice_id),'invoice_items'=>$raw('invoice_items',$late->invoice_item_id),'domains_operations'=>$raw('domains_operations',$late->id)];
$properties=DB::table('properties')->where('model_type',(new Service)->getMorphClass())->where('model_id',$late->service_id)->orderBy('id')->get()->map(static fn($p)=>array_diff_key((array)$p,['id'=>1]));
$notes=DB::table('adjustment_notes')->where('invoice_id',$late->invoice_id)->get()->map(static fn($n)=>array_diff_key((array)$n,['id'=>1]));
$tables=['domains_domains','services','invoices','invoice_items','invoice_transactions','domains_operations'];$ids=array_map(static fn(string $table):int=>(int)DB::table($table)->max('id'),$tables);
$batch=array_fill_keys([...$tables,'properties','adjustment_notes'],[]);$settled=[];
$copiedHolding=clone $lateOp->domain;
$copiedOperation=clone $lateOp;
$snapshot=$copiedHolding->snapshot;
$policy=$copiedOperation->policy;
for($i=1;$i<=110;$i++){
    [$domainId,$serviceId,$invoiceId,$itemId,$paidId,$opId]=array_map(static fn(int $max)=>$max+$i,$ids);$paidId=$ids[4]+2*$i-1;$name=placeholderComFixtureName('settled-'.$i.'-placeholder.com');$settled[]=$domainId;
    $checkout=[...$snapshot['checkout'],'service_id'=>$serviceId,'invoice_id'=>$invoiceId,'invoice_item_id'=>$itemId,'name'=>$name];
    $copiedHolding->id=$domainId;
    $copiedHolding->snapshot=[...$snapshot,'checkout'=>$checkout];
    $batch['domains_domains'][]=[...$copy['domains_domains'],'id'=>$domainId,'domain'=>$name,'sld'=>'settled-'.$i.'-placeholder','service_id'=>$serviceId,'snapshot'=>$copiedHolding->getAttributes()['snapshot']];
    $batch['services'][]=[...$copy['services'],'id'=>$serviceId,'label'=>$name];
    foreach($properties as $p){$batch['properties'][]=[...$p,'model_id'=>$serviceId,...($p['key']==='domain'?['value'=>$name]:[])];}
    $batch['invoices'][]=[...$copy['invoices'],'id'=>$invoiceId,'number'=>null];
    $batch['invoice_items'][]=[...$copy['invoice_items'],'id'=>$itemId,'invoice_id'=>$invoiceId,'reference_id'=>$serviceId];
    foreach($notes as $note){$batch['adjustment_notes'][]=[...$note,'invoice_id'=>$invoiceId,'number'=>null];}
    $batch['invoice_transactions'][]=['id'=>$paidId,'invoice_id'=>$invoiceId,'amount'=>'1.00','fee'=>'0.00','status'=>'succeeded','transaction_id'=>null,'is_credit_transaction'=>false];
    $batch['invoice_transactions'][]=['id'=>$paidId+1,'invoice_id'=>$invoiceId,'amount'=>'-1.00','fee'=>'0.00','status'=>'succeeded',
        'transaction_id'=>MoneyFacts::creditKey($opId,'late:0',$creditId,[$paidId=>100]),'is_credit_transaction'=>true];
    $key='invoice-item:'.$itemId;
    $copiedOperation->policy=[...$policy,CheckoutEvidence::DIGEST=>CheckoutEvidence::digest($copiedHolding,$checkout)];
    $batch['domains_operations'][]=[...$copy['domains_operations'],'id'=>$opId,'operation_key'=>$key,'domain_id'=>$domainId,'service_id'=>$serviceId,'invoice_id'=>$invoiceId,'invoice_item_id'=>$itemId,
        'policy'=>$copiedOperation->getAttributes()['policy'],
        ...MoneyFacts::returned(null,late:true)];
}
foreach($batch as $table=>$rows){foreach(array_chunk($rows,50) as $chunk){DB::table($table)->insert($chunk);}}
DB::transaction(static function () use ($settled,$clock): void {
    $writer=new OperationWriter($clock);
    foreach(Operation::whereIn('domain_id',$settled)->get() as $op){
        same(Transition::Applied,$writer->recordTerminal((int)$op->id,'unpaid_closed',UnpaidAcquisitionProof::terminalEvidence($op)),'Record settled closure');
    }
});
$repairs=static fn():int=>DB::table('domains_obligation_alerts')->where('code','refund_repair')->count();$repairsBefore=$repairs();
// Inspecting settled history reads invoice payments and peer credits in batches, without moving money. Each domain still reads its own requests, in these two shapes only.
$requests=['select * from domains_operations where domains_operations.domain_id = ? and domains_operations.domain_id is not null and action in (?, ?)',
    'select exists(select * from domains_operations where domains_operations.domain_id = ? and domains_operations.domain_id is not null and safe_code = ?) as exists'];
$historyQueries=$requestReads=0;$countHistory=true;
DB::listen(static function($query)use(&$historyQueries,&$requestReads,&$countHistory,$requests):void {
    $sql=str_replace(['"','`','[',']'],'',$query->sql);
    if(!$countHistory||!preg_match('/^select .* from (?:invoices|invoice_transactions|domains_operations)\b/i',$sql)){return;}
    if(in_array($sql,$requests,true)){$requestReads++;}else{$historyQueries++;}
});
$settledCash=$cash();$seen=$retirement::observe($settled);foreach($settled as $id){$retirement->inspect((int)$id,$seen);}$countHistory=false;
expect($historyQueries>0&&$historyQueries<=8&&$requestReads<=2*count($settled),'Settled history inspection batches invoice, payment and peer reads; queries='.$historyQueries.', request reads='.$requestReads);
same($settledCash,$cash(),'Inspecting the settled cursor history moves no money');
$behind=$new(placeholderComFixtureName('late-behind-placeholder.com'),paid:false);$shut($behind);ExtensionHelper::addPayment($behind->invoice_id,null,amount:$behind->amount);$before=$cash();
// The first pass fills a whole page with older orders; a payment on one of them after it waits for the pass that starts again from the beginning.
$refunds->creditRetired($account);ExtensionHelper::addPayment($parts->invoice_id,null,amount:'0.25');$refunds->creditRetired($account);
same($plus($before,$behind->amount),$cash(),'Every order gets its turn behind 100 settled ones');
$refunds->creditRetired($account);
same($plus($before,$behind->amount,'0.25'),$cash(),'After the last page the cursor starts again and credits the older order');
same($repairsBefore,$repairs(),'Settled orders pass the closed-order check, so staff get no money-return check');
echo "Unpaid hold, refused orders and late money passed.\n";$nativeSuccessful=true;
