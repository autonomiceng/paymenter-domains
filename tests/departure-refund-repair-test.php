<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Synthetic receipt evidence only.
declare(strict_types=1);
require __DIR__.'/departure-late-receipt.php';
use App\Models\{Gateway,Invoice};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;

$nativeSuccessful=false;
require __DIR__.'/Support/money-receipt.php';
class DepartureRepairGateway extends MoneyReceiptGateway {
    public static bool $unreadable=false;
    public static array $ledger=[];
    public function receiptLedgerProjection(Invoice $invoice):array {return $this->receiptLedger($invoice);}
    public function receiptLedger(Invoice $invoice):array {
        if(self::$unreadable){throw new DomainException('Synthetic unreadable receipt evidence.');}
        return [...array_filter(self::$ledger,fn($e)=>$e['invoice_id']===(int)$invoice->id),...parent::receiptLedger($invoice)];
    }
}
class_alias(DepartureRepairGateway::class,'Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe');
Gateway::create(['extension'=>'AeStripe','name'=>'Synthetic credit receipt','type'=>'gateway','enabled'=>true]);
App\Helpers\ExtensionHelper::addPayment($invoice->fresh(),'AeStripe','1.20','0.00','departed-repair-receipt');
$before=$cash($owner);MoneyReceiptGateway::$lost=false;
$returned=static fn()=>[$cash($owner),array_column(MoneyReceiptGateway::$returns,'amount_minor')];
$open=static fn(string $code)=>DB::table('domains_obligation_alerts')->where('operation_id',$renewal->id)->where('code',$code)->whereNull('resolved_at')->count();
foreach(['unreadable','conflicting'] as $case){
    DepartureRepairGateway::$unreadable=$case==='unreadable';
    $entry=['invoice_id'=>(int)$invoice->id,'user_id'=>$owner,'currency'=>'USD','payment_intent_id'=>'departed-repair-receipt',
        'allocation_key'=>'excess','state'=>'reserved','amount_minor'=>120];
    DepartureRepairGateway::$ledger=$case==='conflicting'?[$entry,[...$entry,'amount_minor'=>119]]:[];
    $failed=false;try{$refunds->creditRejected((int)$renewal->id);}catch(DomainException){$failed=true;}
    same(true,$failed,'Invalid departed receipt evidence refuses credit: '.$case);
    same(1,$open('refund_repair'),'Failed departed receipt keeps its request repair: '.$case);
    $status=Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions::status($d->fresh());
    same(['transferred_away',true,'refund_repair',(int)$renewal->id],[$status['key'],$status['act'],$status['alert'],$status['request']],
        'The departed holding keeps its live repair actionable: '.$case);
    same($before,$cash($owner),'Failed departed receipt moves no money: '.$case);
}
DepartureRepairGateway::$unreadable=false;DepartureRepairGateway::$ledger=[];
DB::transaction(fn()=>ObligationAlerts::record($d->fresh(),'funds_wait_review',$clock->now()->getTimestamp(),(int)$renewal->id));
same(1,$open('funds_wait_review'),'The receipt also has a retained funds review');
$refunds->creditRejected((int)$renewal->id);
same([$before,[120]],$returned(),'Recovered departed receipt returns exactly its available share to its card');
same([0,0],[$open('refund_repair'),$open('funds_wait_review')],'Successful departed recovery clears both repair codes');
$status=Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions::status($d->fresh());
same([false,null],[$status['act'],$status['alert']],'Settled departed money leaves no staff step');
$refunds->creditRejected((int)$renewal->id);
same([$before,[120]],$returned(),'Recovered departed receipt cannot be returned twice');
echo "Departed receipt failures keep repair alerts and successful recovery resolves them.\n";
$nativeSuccessful=true;
