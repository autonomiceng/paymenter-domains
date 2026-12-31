<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/stored-waits.php';
// A renewal reaches the owner's History once paid; money that came too late, when it went back.
require __DIR__.'/Support/renewal-execution.php';
require_once __DIR__.'/Support/money-receipt.php';
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds;
use Paymenter\Extensions\Servers\Domains\Presentation\Reader;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalCycles;
$earlyTime=new DateTimeImmutable('2027-09-26T12:00:00Z');
$early=static fn()=>$clock->instant=$earlyTime;
[$renewal,$d,,$creditInvoice]=$makeRenewal(placeholderComFixtureName('customer-renewal-history-placeholder.com'),false,1,false,$early);
$clock->instant=$earlyTime;
require __DIR__.'/Support/owner-pages.php';
same([],domainHistory($d,Reader::Customer,'renew'),'An unpaid renewal invoice is not a change yet');
DB::transaction(fn()=>Paymenter\Extensions\Servers\Domains\Audit\Audit::append($d->id,'owner_auto_renew',['actor_id'=>(int)$user->id,'data'=>['enabled'=>false]],type:'domain',owner:(int)$user->id));
// A previous owner's changes must neither appear nor crowd out the owner's event.
DB::transaction(function()use($d,$user){
    $other=(int)$user->id+1;
    foreach ([[$user->id,$other],...array_fill(0,100,[$other,$other])] as [$actor,$owner]) {
        Paymenter\Extensions\Servers\Domains\Audit\Audit::append($d->id,'owner_auto_renew',['actor_id'=>$actor,'data'=>['enabled'=>true]],type:'domain',owner:$owner);
    }
});
same([[['on'=>false],'You']],array_map(static fn($e)=>[$e['facts'],$e['who']],domainHistory($d,Reader::Customer,'auto_renew')),'Only this owner’s own switch changes, before applying the event limit');
StoredWait::unpaid($renewal,'pending')->check('The renewal waits for its unpaid invoice');same('pending',$creditInvoice->fresh()->status,'The renewal waits for its unpaid invoice');
// The untouched unpaid renewal closes its actual invoice and returns a late payment through the native paths.
DB::transaction(fn()=>$creditInvoice->fresh()->update(['status'=>'cancelled']));$cycles->closeEarlyUnpaid($d->id);
same(['cancelled',0,true],[$creditInvoice->fresh()->status,PricingRule::minor($creditInvoice->fresh()->total),RenewalCycles::closedEarly($renewal->fresh())],'The early unpaid invoice closes with its native note');
$cash=fn()=>PricingRule::minor((string)($user->credits()->where('currency_code','USD')->value('amount')??'0.00'));$before=$cash();
$payment=DB::transaction(fn()=>App\Helpers\ExtensionHelper::addPayment($creditInvoice,null,'12.50','0.00','renewal-history-late')->fresh()->getRawOriginal());
$refunds=new Refunds($clock);$refunds->creditRejected($renewal->id);
$return=MoneyReceiptGateway::signedCredit($renewal,'late:0',[$payment['id']=>1250])->getRawOriginal();
$history=fn()=>$creditInvoice->transactions()->orderBy('id')->get()->map->getRawOriginal()->all();$late=MoneyFacts::returnRecords($renewal->fresh());
same([[$payment,$return],$before+1250,1],[$history(),$cash(),count(MoneyFacts::lateReturns($renewal->fresh()))],'The original payment and exact signed return are retained');
$refunds->creditRejected($renewal->id);
same([[$payment,$return],$before+1250,$late],[$history(),$cash(),MoneyFacts::returnRecords($renewal->fresh())],'Replay preserves the actual late payment return and Credit');
same([[],[['action'=>'renew','card'=>0,'credit'=>1250]]],[domainHistory($d,Reader::Customer,'renew'),array_column(domainHistory($d,Reader::Customer,'refund'),'facts')],'The closed renewal did nothing, and its late money went to account credit');
$entry=domainHistory($d,Reader::Customer,'refund')[0];
foreach (['123-ABC'=>'Invoice 123-ABC','INV-123'=>'INV-123'] as $number=>$label) {
    $entry['invoice']=[$number,route('invoices.show',$creditInvoice)];
    $html=view('domains::components.history',['entries'=>[$entry],'shown'=>1])->render();
    same($label,storefrontDom($html)->evaluate('string(//a[@class="domains-a"])'),'History gives the invoice link a clear name');
}
// The customer reads the registrar without its name: a capital where the words stand alone, none inside a sentence.
$words=new \Paymenter\Extensions\Servers\Domains\Holding\History\HistoryWords('enom','the registrar');
$line=static fn(string $outcome):string=>(string)$words->lines('nameservers',$outcome,['to'=>[]],false)[0];
same(['The registrar','To the registrar'],[$line('refused'),$line('done')],'The generic registrar starts its own line with a capital');
$nativeSuccessful=true; echo "Customer renewal history passed.\n";
