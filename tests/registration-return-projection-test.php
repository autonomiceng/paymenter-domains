<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Native reserved return plans and customer wording.
declare(strict_types=1);
$fixtureReadyRegistration = true;
require __DIR__.'/Support/operation-fixture.php';
require_once __DIR__.'/Support/fixture-checkpoint.php';
require __DIR__.'/Support/money-receipt.php'; class_alias(MoneyReceiptGateway::class,'Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe');
require __DIR__.'/Support/owner-pages.php';
use App\Models\{Credit,Gateway,InvoiceTransaction,Role};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Presentation\{DomainListRow,DomainPage,StatusPill};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainSummaries;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\ReminderSchedules;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\Reminders;
use Paymenter\Extensions\Servers\Domains\Money\Returns\{ReceiptReturns, ReceiptReversals, Refunds};
$staff=commerceUser();$staff->update(['role_id'=>Role::create(['name'=>'Return reviewer','permissions'=>['admin.domains.manage','admin.invoices.update']])->id]);
$gateway=Gateway::create(['extension'=>'AeStripe','name'=>'Synthetic return','type'=>'gateway','enabled'=>true]);
MoneyReceiptGateway::$lost=false;MoneyReceiptGateway::$outcome='pending';$refunds=new Refunds($clock);
$failures=[];config(['settings.tickets_disabled'=>true,'domains.support_url'=>null]);
$reviewText=['Refund needs review','Our team is checking the payment return. Contact support with the invoice number.'];
// Rendering may read advisory ledger evidence, but must never take money locks (locked ledger reads) or send a return.
$gatewayWork=static fn()=>[MoneyReceiptGateway::$ledgerCalls-MoneyReceiptGateway::$projectionCalls,MoneyReceiptGateway::$sends];
$quiet=static function(callable $render,string $label)use(&$failures,$gatewayWork){
    $calls=$gatewayWork();
    try{return $render();}
    finally{if($calls!==$gatewayWork()){$failures[]=$label.': rendering took money locks or sent a return';}}
};
// Staff summary, customer wording and the list row each say the return needs review, independently.
$reviewed=static function(Operation $saved,string $label)use($owners,$user,$clock,$quiet,$reviewText,&$failures):void{
    $quiet(function()use($saved,$label,$owners,$user,$clock,$reviewText,&$failures){
        same($reviewText,ReceiptReturns::summary($saved->fresh()),$label.': staff summary needs a check');
        $dto=$owners->present($saved->domain->fresh());
        same($reviewText[1],$dto->order['return']??null,$label.': customer reads the review wording');
        $note=DomainPage::expires($dto,null,null)['note']??'';
        if(preg_match('/refunded|account credit|returning what you paid/',$note)){$failures[]=$label.': expiry note claims a return';}
        $now=$clock->now()->getTimestamp();$summaries=new DomainSummaries;
        expect($summaries->one($user,$saved->domain_id,$now)!==null,$label.': single summary exists');
        $row=$summaries->listed($user,$now)['managed:'.$saved->domain_id]??null;
        expect($row!==null,$label.': customer list projects the order');
        expect(StatusPill::key($row->statusState)!=='cancelled',$label.': default customer list keeps the order in view');
        try{ReceiptReversals::forInvoice(App\Models\Invoice::findOrFail($saved->invoice_id));$failures[]=$label.': staff credit context attributes a malformed plan';}
        catch(DomainException $e){expect(str_contains(strtolower($e->getMessage()),'invoice'),$label.': staff credit context points to payment history for review');}
    },$label);
};
// Every projection runs with unrelated orders in the same customer's list and money history.
$orders=[];
foreach(['register','transfer'] as $action){
    foreach(['paid'=>true,'unpaid'=>false] as $key=>$paid){
        $orders[$action][$key]=$new('return-projection-'.$action.'-'.$key.'-placeholder.com',$paid,true,$action)->id;
    }
}
$restoreOrders=nativeFixtureCheckpoint();
$initialGateway=[MoneyReceiptGateway::$returns,MoneyReceiptGateway::$claimed];
foreach(['register','transfer']as$action){
foreach(['split','returned','credited',null] as $index=>$expected){
    $restoreOrders();[MoneyReceiptGateway::$returns,MoneyReceiptGateway::$claimed]=$initialGateway;
    $op=Operation::findOrFail($orders[$action][$expected===null?'unpaid':'paid']);
    $op->update(['state'=>'held','safe_code'=>'staff_review']);
    $bridge=$expected==='split'?100:0;$total=PricingRule::minor($op->amount);
    if(in_array($expected,['split','returned'],true)){
        DB::table('invoice_transactions')->where('invoice_id',$op->invoice_id)->update(['gateway_id'=>$gateway->id,'transaction_id'=>'synthetic-receipt-'.$index,'amount'=>PricingRule::decimal($total-$bridge)]);
        if($bridge){InvoiceTransaction::create(['invoice_id'=>$op->invoice_id,'amount'=>'1.00','fee'=>'0.00','status'=>'succeeded']);}
    }
    $beforeCredit=PricingRule::minor((string)Credit::sum('amount'));$workBefore=$gatewayWork();
    if($expected!==null){$refunds->refundHeld($staff,$op->id,'customer_cancelled');}
    else{$op->update(['state'=>'rejected']);$op->domain->update(['status'=>$action==='transfer'?'transfer_rejected':'registration_rejected']);}
    $saved=$op->fresh();$plan=MoneyFacts::returnOf($saved);$record=MoneyFacts::returnRecords($saved)['refund']??null;
    if(in_array($expected,['split','returned'],true)){
        same([$bridge,$total-$bridge,'synthetic-receipt-'.$index],[$plan['bridge'],$plan['allocations'][0]['amount_minor'],$plan['allocations'][0]['receipt']],'The actual native return plan retains its exact split');
        same($beforeCredit+$bridge,PricingRule::minor((string)Credit::sum('amount')),'Only the incapable receipt becomes credit');
        expect($gatewayWork()[0]>$workBefore[0],'The return decision reads the ledger under locks');
        $reads=MoneyReceiptGateway::$projectionCalls;$quiet(fn()=>\Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney::project((int)$op->invoice_id),$action.': advisory money'); expect(MoneyReceiptGateway::$projectionCalls>$reads,'Advisory money uses the projection');
    }
    $money=$nativeMoney();$sends=MoneyReceiptGateway::$sends;
    for($repeat=0;$repeat<2;$repeat++){$quiet(function()use(&$failures,&$html,&$dto,$owners,$saved,$expected,$action,$index,$user,$clock,$total){
        $dto=$owners->present($saved->domain->fresh());
        same($expected==='credited'?ReceiptReturns::credited($total):null,$dto->order['credit']??null,'Only recorded account credit shows, with its amount: '.($expected??'no payment'));
        $expires=Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::expires($dto,null,null);
        if(($expires['value']??null)!==($action==='transfer'?'Not transferred':'Not registered')){$failures[]=$action.':'.$index.': rejected expiry lost after return';}
        $html=view('domains::management.owner-renew',['domain'=>$dto,'summary'=>null,'support'=>null])->render();$dom=storefrontDom($html);
        if(!str_contains($html,$action==='transfer'?'Not transferred':'Not registered')){$failures[]=$action.':'.$index.': real Blade lacks rejected expiry';}
        if($dom->query('//dd/span[contains(@class,"domains-sub") and not(normalize-space())]')->length){$failures[]=$action.':'.$index.': empty expiry subline';}
        expect(!str_contains($html,'Renewal price')&&!str_contains($html,'<dt>Auto-renew '),'Rejected acquisitions offer no future renewal');
        $summaries=new DomainSummaries;$now=$clock->now()->getTimestamp();
        foreach(['single'=>$summaries->one($user,$saved->domain_id,$now),'list'=>$summaries->listed($user,$now)['managed:'.$saved->domain_id]??null] as $kind=>$summary){
            expect($summary!==null,'Rejected acquisition has a '.$kind.' summary');
            $renew=DomainListRow::renewal($summary);expect($renew['value']!=='On'&&$renew['note']===null,'Rejected acquisition '.$kind.' row has no On price or renewal promise');
        }
        expect(!str_contains($html,'after the next sync')&&!str_contains($html,'Pay invoice'),'No future expiry or renewal payment promise');
        if(in_array($expected,['split','returned'],true)){same(false,$dto->order['returned']??null,'A pending gateway plan is not shown as finished');}
    },$action.':'.$index.': render');}
    same($money,$nativeMoney(),'Repeated projection changes no native money history');same($sends,MoneyReceiptGateway::$sends,'Rendering never sends a return');
    same($record,MoneyFacts::returnRecords($saved->fresh())['refund']??null,'Rendering never rewrites retained allocation authority');
    if($expected===null){
        if($action==='transfer'){expect(str_contains($html,'The domain stays at your current registrar.'),'Note-only rejected transfer remains visible');}
        else{config(['domains.support_url'=>'https://support.example.test/domains']);$supportOnly=view('domains::management.owner-renew',['domain'=>$dto,'summary'=>null,'support'=>'https://support.example.test/domains'])->render();expect(str_contains($supportOnly,'Contact support'),'Support-only rejected registration remains visible');config(['domains.support_url'=>null]);}
    }
    if(in_array($expected,['split','returned'],true)){
        // A return field no reader accepts; credit rows unlike their shares are covered by money-invariant-test.php.
        $faults=['unreadable'=>['unreadable']];
        $raw=MoneyFacts::stored($saved);
        foreach($faults as $kind=>$fault){MoneyFacts::restore($saved,$raw);MoneyFacts::forge($saved,...$fault);
            $reviewed($saved,$action.':'.$index.': pending '.$kind);
            same($money,$nativeMoney(),'Malformed funding projection writes no money');same($sends,MoneyReceiptGateway::$sends,'Malformed funding projection never sends a return');}
        MoneyFacts::restore($saved,$raw);
        foreach($plan['allocations']as$allocation){MoneyReceiptGateway::complete(App\Models\Invoice::findOrFail($op->invoice_id),$allocation['key']);}
        $refunds->creditRejected($op->id);
        [$done,$completed]=$quiet(fn()=>[$done=$owners->present($saved->domain->fresh()),DomainPage::expires($done,null,null)],$action.':'.$index.': completed render');
        if(($completed['value']??null)!==($action==='transfer'?'Not transferred':'Not registered')){$failures[]=$action.':'.$index.': completed return loses rejection';}
        expect(($done->order['returned']??false)&&str_contains($done->order['return']??'',Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay::charge($total-$bridge)),'A completed gateway return is finished and shows its recorded card amount');
        $money=$nativeMoney();$allocations=MoneyFacts::evidence($op->fresh());$sends=MoneyReceiptGateway::$sends;
        $refunds->creditRejected($op->id);$quiet(fn()=>$owners->present($saved->domain->fresh()),$action.':'.$index.': repeated completed render');
        same([$money,$allocations,$sends],[$nativeMoney(),MoneyFacts::evidence($op->fresh()),MoneyReceiptGateway::$sends],'Completed recovery and render preserve money and allocations');
        // After the gateway finished, a malformed bridge still keeps the order in review and a staff repair open.
        Illuminate\Support\Facades\Mail::fake();ReminderSchedules::enroll($op->server_id);$notices=new Reminders($clock,$bindings);
        $raw=MoneyFacts::stored($op);$repair=fn()=>DB::table('domains_obligation_alerts')->where('operation_id',$op->id)->where('code','refund_repair')->whereNull('resolved_at')->exists();
        foreach($faults as $kind=>$fault){$label=$action.':'.$index.': completed '.$kind;
            MoneyFacts::restore($op,$raw);$refunds->creditRejected($op->id);
            expect(!$repair(),$label.': a valid completed plan resolves its repair');
            MoneyFacts::forge($op,...$fault);$before=MoneyFacts::evidence($op->fresh());$money=$nativeMoney();$sends=MoneyReceiptGateway::$sends;
            try{$refunds->creditRejected($op->id);}catch(DomainException){} // Its refusal says to review the invoice.
            expect($repair(),$label.': automatic recovery keeps the staff repair open');
            same([$money,$before,$sends],[$nativeMoney(),MoneyFacts::evidence($op->fresh()),MoneyReceiptGateway::$sends],$label.': recovery of a malformed plan moves no money or sends a return');
            $reviewed($op,$label);expect($repair(),$label.': rendering leaves the staff repair open');
            same(false,$notices->remind($op->domain_id),$label.': no account credit notice for a malformed plan');
        }
        MoneyFacts::restore($op,$raw);
        same($expected==='split',$notices->remind($op->domain_id),'Only a valid split plan sends its account credit notice');
    }
}}
foreach($failures as$failure){echo 'FAIL: '.$failure."\n";}expect($failures===[],implode('; ',$failures));
echo "Native reserved return destinations passed\n";$nativeSuccessful=true;
