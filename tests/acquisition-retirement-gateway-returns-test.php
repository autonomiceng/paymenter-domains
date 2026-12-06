<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/acquisition-retirement.php';
use App\Models\{Service,ServiceCancellation};
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Operation};
use Illuminate\Support\Facades\{Auth,DB};
use Paymenter\Extensions\Servers\Domains\Services\{AcquisitionRetirement,DomainReservations,HoldingLocks,NativeCancellation,NativeIdentity,NativeIntentSchema,ReminderSchema,StaffHoldingReview};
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
$adopted=static fn()=>array_map(fn($a)=>[$a['receipt'],$a['amount_minor'],$a['gateway_key']],$automatic->fresh()->funding['late_credits'][0]['allocations']??[]);$state=static fn()=>[$adopted(),MoneyReceiptGateway::$sends,DB::table('credits')->orderBy('id')->get()->all()];
$returns->creditRetired($account);same([[['receipt_closed_auto',100,'excess']],1],[$adopted(),MoneyReceiptGateway::$sends],'The first attempt adopts one exact gateway return');
$first=$state();$returns->creditRetired($account);$retirement->inspect($automatic->domain_id);same($first,$state(),'Repeating adopts and sends nothing new and adds no account credit');
$record=\Paymenter\Extensions\Servers\Domains\Services\InvoiceMoney::project((int)$bill->id);
same([0,true],[$record['pool'],$record['settled']],'Closed receipt and native reversal settle together');
expect(UnpaidAcquisitionProof::terminal($automatic->fresh(),$automatic->domain->fresh()),'Return results preserve retained no-send proof');
same(0,DB::table('domains_obligation_alerts')->where('domain_id',$automatic->domain_id)->whereIn('code',['refund_repair','acquisition_late_money'])->whereNull('resolved_at')->count(),'Expected gateway reversal creates no new repair step');
same(1,MoneyReceiptGateway::$sends,'Gateway owns the only closed acquisition return');
// The closed-order sweep checks a malformed retained plan before outstanding allocations: staff repair, no error, money or gateway call.
$staysLogs=[];\Illuminate\Support\Facades\Log::listen(static function($event)use(&$staysLogs,$automatic):void {if($event->message==='Domains late payment stays with staff.'&&($event->context['operation_id']??null)===(int)$automatic->id){$staysLogs[]=$event->context;}});
$validRaw=$automatic->fresh()->getRawOriginal('funding');$bad=$automatic->fresh()->funding;$bad['late_credits'][0]['allocations'][0]=[...$bad['late_credits'][0]['allocations'][0],'amount_minor'=>'not-an-amount','key'=>'domains:closed:unobserved'];
DB::table('domains_operations')->where('id',$automatic->id)->update(['funding'=>Illuminate\Support\Facades\Crypt::encryptString(json_encode($bad))]);
$rows=static fn(string $table)=>DB::table($table)->orderBy('id')->get()->map(static fn($row)=>(array)$row)->all();$money=[$rows('credits'),$rows('invoice_transactions')];$sends=MoneyReceiptGateway::$sends;
same([],$returns->creditRetired($account),'A malformed closed-order plan is not reported as credited');
same([],$staysLogs,'A malformed closed-order plan is checked before allocation arithmetic');
expect(DB::table('domains_obligation_alerts')->where('operation_id',$automatic->id)->where('code','refund_repair')->whereNull('resolved_at')->exists(),'A malformed closed-order plan keeps a staff repair');
same($money[0],$rows('credits'),'A malformed closed-order plan adds no credit');
same($money[1],$rows('invoice_transactions'),'A malformed closed-order plan writes no payment row');
same($sends,MoneyReceiptGateway::$sends,'A malformed closed-order plan sends no gateway return');
// An account-credit return with unreadable coverage is checked before the sweep reads what it credited: staff repair, no error.
DB::table('domains_obligation_alerts')->where('operation_id',$automatic->id)->where('code','refund_repair')->update(['resolved_at'=>$clock->now()->getTimestamp()]);$creditOnly=$automatic->fresh()->funding;
$creditOnly['late_credits']=[['payments'=>[['id'=>(int)App\Models\InvoiceTransaction::where('transaction_id','receipt_closed_auto')->value('id'),'amount_minor'=>[100]]],
    'amount'=>'1.00','currency'=>'USD','to'=>'account_credit','credit_id'=>null,'at'=>$clock->now()->format(DATE_ATOM)]];
DB::table('domains_operations')->where('id',$automatic->id)->update(['funding'=>Illuminate\Support\Facades\Crypt::encryptString(json_encode($creditOnly))]);
same([],$returns->creditRetired($account),'Unreadable account-credit coverage is not reported as credited');
same([DomainException::class],array_column($staysLogs,'exception_class'),'Unreadable account-credit coverage is a review refusal, not an error');
expect(DB::table('domains_obligation_alerts')->where('operation_id',$automatic->id)->where('code','refund_repair')->whereNull('resolved_at')->exists(),'Unreadable account-credit coverage keeps a staff repair');
same([$money[0],$money[1]],[$rows('credits'),$rows('invoice_transactions')],'Unreadable account-credit coverage moves no money');
same($sends,MoneyReceiptGateway::$sends,'Unreadable account-credit coverage sends no gateway return');
DB::table('domains_operations')->where('id',$automatic->id)->update(['funding'=>$validRaw]);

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
same([], $conflict->fresh()->funding['late_credits'] ?? [], 'The sweep does not open a return for a conflicting terminal audit');
$repair=fn()=>DB::table('domains_obligation_alerts')->where('operation_id',$conflict->id)->where('code','refund_repair')->whereNull('resolved_at')->exists();
expect($repair(),'Failed terminal proof records repair');
$terminal->update(['source'=>$source]);
$balance=fn()=>Paymenter\Extensions\Servers\Domains\Services\PricingRule::minor((string)(App\Models\Credit::where('user_id',$conflict->domain->user_id)->where('currency_code','USD')->value('amount')??'0.00'));
$prior=$balance();$returns->creditRetired($account);$returns->creditRetired($account);
$recovered=[$repair(),$balance(),MoneyReceiptGateway::$sends,count($conflict->fresh()->funding['late_credits']??[])];
same([false,$prior+100,$before[2],1],$recovered,'A proved credit-only retry clears its repair and credits once: '.json_encode($recovered));
$nativeSuccessful=true;
