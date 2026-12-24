<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/stored-waits.php';
// A renewal is a change to the domain, so the owner's History lists it once paid.
require __DIR__.'/Support/renewal-execution.php';
require_once __DIR__.'/Support/money-receipt.php';
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalCycles;
$earlyTime=new DateTimeImmutable('2027-09-26T12:00:00Z');
$early=static fn()=>$clock->instant=$earlyTime;
// Label-only checks read stored states on their own renewal, so the financial path keeps its native billed row.
[$labels,$labelDomain,,$labelInvoice]=$makeRenewal(placeholderComFixtureName('customer-renewal-labels-placeholder.com'),false,1,false,$early);
[$renewal,$d,,$creditInvoice]=$makeRenewal(placeholderComFixtureName('customer-renewal-history-placeholder.com'),false,1,false,$early);
$clock->instant=$earlyTime;
require __DIR__.'/Support/owner-pages.php';
$rows=static fn($domain=null)=>array_values(array_filter($owners->present(($domain??$d)->fresh())->progress,static fn($row)=>$row['label']==='Renewal'));
same([],$rows(),'An unpaid renewal invoice is not a change yet');
// What happened, by key and newest first, with the invoices each step names.
$events=static function($domain)use($owners):array{$html=view('domains::partials.activity',['domain'=>$owners->present($domain->fresh())])->render();return array_map(static fn($step)=>[$step['state'],$step['links']],domainPage($html)['history']??[]);};
same([1,[route('invoices.show',$creditInvoice)]],[count(array_column($events($d),1,0)['acquired']),array_column($events($d),1,0)['invoiced']],'An unpaid renewal: its invoice beside the registration');
$paying=DB::table('invoice_transactions')->insertGetId(['invoice_id'=>$creditInvoice->id,'amount'=>'1.00','fee'=>'0.00','status'=>'processing','created_at'=>'2027-09-27 10:00:00','updated_at'=>'2027-09-27 10:00:00']);
expect(in_array(['payment',[]],$events($d),true),'A payment on its way');DB::table('invoice_transactions')->where('id',$paying)->delete();
DB::transaction(fn()=>Paymenter\Extensions\Servers\Domains\Audit\Audit::append($d->id,'owner_auto_renew',['actor_id'=>(int)$user->id,'data'=>['enabled'=>false]],type:'domain',owner:(int)$user->id));
// A staff change and a previous owner's changes must neither appear nor crowd out the owner's event.
DB::transaction(function()use($d,$user){
    $other=(int)$user->id+1;
    foreach ([[$other,$user->id],[$user->id,$other],...array_fill(0,20,[$other,$other])] as [$actor,$owner]) {
        Paymenter\Extensions\Servers\Domains\Audit\Audit::append($d->id,'owner_auto_renew',['actor_id'=>$actor,'data'=>['enabled'=>true]],type:'domain',owner:$owner);
    }
});
same(['auto_renew_off'],array_values(array_filter(array_column($events($d),0),static fn($event)=>str_starts_with($event,'auto_renew_'))),'Only this owner’s own switch changes, before applying the event limit');
StoredWait::unpaid($renewal,'pending')->check('The renewal waits for its unpaid invoice');same('pending',$creditInvoice->fresh()->status,'The renewal waits for its unpaid invoice');
DB::table('domains_operations')->where('id',$labels->id)->update(['state'=>'queued']);
same([Paymenter\Extensions\Servers\Domains\Presentation\RequestStatus::SET['in_progress'][0]],array_column($rows($labelDomain),'state'),'History lists a queued renewal');
DB::table('domains_operations')->where('id',$labels->id)->update(['state'=>'succeeded','completed_at'=>'2027-09-28 10:00:00']);
same([[],['renewed',[route('invoices.show',$labelInvoice)]]],[$rows($labelDomain),current(array_filter($events($labelDomain),static fn($step)=>$step[0]==='renewed'))],'A finished renewal is one event with its invoice');
DB::table('domains_operations')->where('id',$labels->id)->update(['completed_at'=>null]);
// Ended and stopped renewals read the request word staff read, through the owner page.
$cases=[['rejected',null,'Failed'],['held',null,'Under review'],['uncertain',null,'Under review'],['rejected','renewal_cancelled_unpaid','Cancelled']];
foreach ($cases as [$state,$code,$word]) {
    DB::table('domains_operations')->where('id',$labels->id)->update(['state'=>$state,'safe_code'=>$code]);
    same([[$word,null]],array_map(static fn($row)=>[$row['state'],$row['note']],$rows($labelDomain)),'History reads a '.$state.($code?' '.$code:'').' renewal as '.$word);
}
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
same([['Cancelled','Paid after this invoice closed. We added $12.50 to account credit.']],
    array_map(static fn($row)=>[$row['state'],$row['note']],$rows()),'A closed early renewal with late money names the account credit');
$nativeSuccessful=true; echo "Customer renewal history passed.\n";
