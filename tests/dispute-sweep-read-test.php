<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/operation-fixture.php';
use App\Models\Gateway;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Services\{HoldingLocks, InvoiceMoney, ReminderSchema};
use Paymenter\Extensions\Servers\Domains\Money\Returns\DisputeRecoveries;

class ReadDisputeGateway extends \App\Classes\Extension\Gateway {
    public static array $loss=[];
    public function pay(\App\Models\Invoice $invoice,$total){return '';}
    public function lostDisputes(int $afterAt,string $afterKey,int $limit):array{return $afterAt<1?[self::$loss]:[];}
}
class_alias(ReadDisputeGateway::class,'Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe');
ReminderSchema::install();
$op=$new('dispute-read-placeholder.com');
$gateway=Gateway::create(['extension'=>'AeStripe','name'=>'Synthetic Stripe','type'=>'gateway','enabled'=>true]);
DB::table('invoice_transactions')->where('invoice_id',$op->invoice_id)->update(['gateway_id'=>$gateway->id,'transaction_id'=>'synthetic_loss']);
ReadDisputeGateway::$loss=['invoice_id'=>(int)$op->invoice_id,'user_id'=>(int)$user->id,'currency'=>'USD','payment_intent_id'=>'synthetic_loss',
    'allocation_key'=>'stripe:dispute:synthetic_loss','state'=>'lost','amount_minor'=>100,'updated_at'=>1];
$before=$nativeMoney();
commerceReject(fn()=>InvoiceMoney::project((int)$op->invoice_id));
commerceReject(fn()=>DB::transaction(fn()=>InvoiceMoney::load(HoldingLocks::take($op->domain),(int)$op->invoice_id)));
$recovery=new DisputeRecoveries($clock);$recovery->sweep();$recovery->sweep();
expect(InvoiceMoney::ownerHeld((int)$user->id),'A readable loss holds the account even without the money contract');
same(1,DB::table('domains_obligation_alerts')->where('operation_id',$op->id)->where('code','dispute_recovery')->whereNull('resolved_at')->count(),'Incomplete gateway retains retry evidence');
same($before,$nativeMoney(),'Incomplete gateway authorizes no change to native money');
$nativeSuccessful=true;echo "Readable lost dispute checks passed.\n";
