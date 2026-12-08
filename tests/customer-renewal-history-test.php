<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// A renewal is a change to the domain, so the owner's History lists it once paid.
require __DIR__.'/Support/renewal-execution.php';
require_once __DIR__.'/Support/money-receipt.php';
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Services\{PricingRule, Refunds, RenewalCycles};
$earlyTime=new DateTimeImmutable('2027-09-26T12:00:00Z');
[$renewal,$d,,$creditInvoice]=$makeRenewal(placeholderComFixtureName('customer-renewal-history-placeholder.com'),false,1,false,static fn()=>$clock->instant=$earlyTime);
$clock->instant=$earlyTime;
require __DIR__.'/Support/owner-pages.php';
$rows=static fn()=>array_values(array_filter($owners->present($d->fresh())->progress,static fn($row)=>$row['label']==='Renewal'));
same([],$rows(),'An unpaid renewal invoice is not a change yet');
foreach (['queued'=>'In progress','succeeded'=>'Completed'] as $state=>$word) {
    Illuminate\Support\Facades\DB::table('domains_operations')->where('id',$renewal->id)->update(['state'=>$state]);
    same([$word],array_column($rows(),'state'),'History lists a '.$state.' renewal');
}
// Ended and stopped renewals read the request word staff read, through the owner page.
$cases=[['rejected',null,'Failed'],['held',null,'Under review'],['uncertain',null,'Under review'],['rejected','renewal_cancelled_unpaid','Cancelled']];
foreach ($cases as [$state,$code,$word]) {
    Illuminate\Support\Facades\DB::table('domains_operations')->where('id',$renewal->id)->update(['state'=>$state,'safe_code'=>$code]);
    same([[$word,null]],array_map(static fn($row)=>[$row['state'],$row['note']],$rows()),'History reads a '.$state.($code?' '.$code:'').' renewal as '.$word);
}
// Restore the unpaid projection fixture, then close its actual invoice and return a late payment through the native paths.
DB::table('domains_operations')->where('id',$renewal->id)->update(['state'=>'awaiting_payment','safe_code'=>null]);
DB::transaction(fn()=>$creditInvoice->fresh()->update(['status'=>'cancelled']));$cycles->closeEarlyUnpaid($d->id);
same(['cancelled',0,true],[$creditInvoice->fresh()->status,PricingRule::minor($creditInvoice->fresh()->total),RenewalCycles::closedEarly($renewal->fresh())],'The early unpaid invoice closes with its native note');
$cash=fn()=>PricingRule::minor((string)($user->credits()->where('currency_code','USD')->value('amount')??'0.00'));$before=$cash();
$payment=DB::transaction(fn()=>App\Helpers\ExtensionHelper::addPayment($creditInvoice,null,'12.50','0.00','renewal-history-late')->fresh()->getRawOriginal());
$refunds=new Refunds($clock);$refunds->creditRejected($renewal->id);
$return=MoneyReceiptGateway::signedCredit($renewal,'late:0',[$payment['id']=>1250])->getRawOriginal();
$history=fn()=>$creditInvoice->transactions()->orderBy('id')->get()->map->getRawOriginal()->all();$late=$renewal->fresh()->funding['late_credits'];
same([[$payment,$return],$before+1250,1],[$history(),$cash(),count($late)],'The original payment and exact signed return are retained');
$refunds->creditRejected($renewal->id);
same([[$payment,$return],$before+1250,$late],[$history(),$cash(),$renewal->fresh()->funding['late_credits']],'Replay preserves the actual late payment return and Credit');
same([['Cancelled','Paid after this invoice closed. We added $12.50 to account credit. You can apply it on an invoice.']],
    array_map(static fn($row)=>[$row['state'],$row['note']],$rows()),'A closed early renewal with late money names the account credit');
$nativeSuccessful=true; echo "Customer renewal history passed.\n";
