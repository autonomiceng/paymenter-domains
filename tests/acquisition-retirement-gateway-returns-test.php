<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/acquisition-retirement.php';
use App\Models\{Service,ServiceCancellation};
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Operation};
use Illuminate\Support\Facades\{Auth,DB};
use Paymenter\Extensions\Servers\Domains\Services\{AcquisitionRetirement,DomainReservations,NativeCancellation,NativeIntentSchema};
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffHoldingReview;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeIdentity;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\ReminderSchema;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\UnpaidAcquisitionProof;
use Paymenter\Extensions\Servers\Domains\Admin\Support\AcquisitionActions;
AcquisitionRetirement::boot();
// Native gateway reversals are expected closure activity, not new late money or a second Domains return.
require __DIR__.'/Support/money-receipt.php'; class_alias(MoneyReceiptGateway::class,'Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe');MoneyReceiptGateway::$lost=false;
$gateway=App\Models\Gateway::create(['extension'=>'AeStripe','name'=>'Money receipt fixture','type'=>'gateway','enabled'=>true]);
$automatic=$new(placeholderComFixtureName('closed-auto-return-placeholder.com'),paid:false);$cancel($automatic);$retirement->inspect($automatic->domain_id);
$bill=App\Models\Invoice::findOrFail($automatic->invoice_id);
App\Models\InvoiceTransaction::withoutEvents(fn()=>App\Models\InvoiceTransaction::create(['invoice_id'=>$bill->id,'amount'=>'1.00','fee'=>'0.00','status'=>'succeeded','gateway_id'=>$gateway->id,'transaction_id'=>'receipt_closed_auto']));
MoneyReceiptGateway::automatic($bill,'receipt_closed_auto',100);
$returns=app(Paymenter\Extensions\Servers\Domains\Services\Refunds::class);$account=Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$automatic->server_id)->firstOrFail();
$adopted=static fn()=>array_map(fn($a)=>[$a['receipt'],$a['amount_minor'],$a['gateway_key']],MoneyFacts::lateReturns($automatic->fresh())[0]['allocations']??[]);$state=static fn()=>[$adopted(),MoneyReceiptGateway::$sends,DB::table('credits')->orderBy('id')->get()->all()];
$returns->creditRetired($account);same([[['receipt_closed_auto',100,'excess']],1],[$adopted(),MoneyReceiptGateway::$sends],'The first attempt adopts one exact gateway return');
$first=$state();$returns->creditRetired($account);$retirement->inspect($automatic->domain_id);same($first,$state(),'Repeating adopts and sends nothing new and adds no account credit');
$record=\Paymenter\Extensions\Servers\Domains\Services\InvoiceMoney::project((int)$bill->id);
same([0,true],[$record['pool'],$record['settled']],'Closed receipt and native reversal settle together');
expect(UnpaidAcquisitionProof::terminal($automatic->fresh(),$automatic->domain->fresh()),'Return results preserve retained no-send proof');
same(0,DB::table('domains_obligation_alerts')->where('domain_id',$automatic->domain_id)->whereIn('code',['refund_repair','acquisition_late_money'])->whereNull('resolved_at')->count(),'Expected gateway reversal creates no new repair step');
same(1,MoneyReceiptGateway::$sends,'Gateway owns the only closed acquisition return');
// The closed-order sweep refuses a return field no reader accepts: a review refusal with a staff repair, no money or gateway call.
$staysLogs=[];\Illuminate\Support\Facades\Log::listen(static function($event)use(&$staysLogs,$automatic):void {if($event->message==='Domains late payment stays with staff.'&&($event->context['operation_id']??null)===(int)$automatic->id){$staysLogs[]=$event->context;}});
$validRaw=MoneyFacts::stored($automatic);MoneyFacts::forge($automatic,'unreadable');
$rows=static fn(string $table)=>DB::table($table)->orderBy('id')->get()->map(static fn($row)=>(array)$row)->all();$money=[$rows('credits'),$rows('invoice_transactions')];$sends=MoneyReceiptGateway::$sends;
same([],$returns->creditRetired($account),'An unreadable closed-order return is not reported as credited');
same([true],array_map(static fn($l)=>is_a($l['exception_class'],DomainException::class,true),$staysLogs),'An unreadable closed-order return is a review refusal, not an error: '.json_encode(array_column($staysLogs,'exception_class')));
expect(DB::table('domains_obligation_alerts')->where('operation_id',$automatic->id)->where('code','refund_repair')->whereNull('resolved_at')->exists(),'An unreadable closed-order return keeps a staff repair');
same($money,[$rows('credits'),$rows('invoice_transactions')],'An unreadable closed-order return moves no money');
same($sends,MoneyReceiptGateway::$sends,'An unreadable closed-order return sends no gateway return');
MoneyFacts::restore($automatic,$validRaw);

$conflict = $new(placeholderComFixtureName('closed-foreign-terminal-placeholder.com'), paid: false);
$cancel($conflict);
$retirement->inspect($conflict->domain_id);
expect(UnpaidAcquisitionProof::terminal($conflict->fresh(), $conflict->domain->fresh()), 'The fixture recorded an unpaid closure');
$terminal=DB::table('domains_operation_evidence')->where('operation_id', $conflict->id)->where('kind', 'terminal');$source=$terminal->value('source');$terminal->update(['source' => 'reply']);
App\Models\InvoiceTransaction::withoutEvents(fn () => App\Models\InvoiceTransaction::create([
    'invoice_id' => $conflict->invoice_id, 'amount' => '1.00', 'fee' => '0.00', 'status' => 'succeeded',
]));
$before = [$rows('credits'), $rows('invoice_transactions'), MoneyReceiptGateway::$sends];
expect(!in_array($conflict->domain_id, $returns->creditRetired($account), true), 'A conflicting terminal audit cannot credit a late payment');
same($before, [$rows('credits'), $rows('invoice_transactions'), MoneyReceiptGateway::$sends], 'A conflicting terminal audit moves no money');
same([], MoneyFacts::lateReturns($conflict->fresh()), 'The sweep does not open a return for a conflicting terminal audit');
$repair=fn()=>DB::table('domains_obligation_alerts')->where('operation_id',$conflict->id)->where('code','refund_repair')->whereNull('resolved_at')->exists();
expect($repair(),'Failed terminal proof records repair');
$terminal->update(['source'=>$source]);
$balance=fn()=>Paymenter\Extensions\Servers\Domains\Services\PricingRule::minor((string)(App\Models\Credit::where('user_id',$conflict->domain->user_id)->where('currency_code','USD')->value('amount')??'0.00'));
$prior=$balance();$returns->creditRetired($account);$returns->creditRetired($account);
$recovered=[$repair(),$balance(),MoneyReceiptGateway::$sends,count(MoneyFacts::lateReturns($conflict->fresh()))];
same([false,$prior+100,$before[2],1],$recovered,'A proved credit-only retry clears its repair and credits once: '.json_encode($recovered));
$nativeSuccessful=true;
