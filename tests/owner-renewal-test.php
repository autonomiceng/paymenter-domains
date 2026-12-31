<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/operation-row.php';
require_once __DIR__.'/Support/stored-waits.php';
use App\Models\Invoice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Queue};
use Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnerRenewalController;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Presentation\TermChoice;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains;
use Paymenter\Extensions\Servers\Domains\Operations\Work\{RuntimeIneligible, RuntimeReason};
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalCycles;
// Real native checkout, controller rendering and locked financial rows need the installed fixture.
$registrationNames=['owner-renew-placeholder.com','owner-renew-late-placeholder.com','owner-last-day-on-placeholder.com','owner-last-day-off-placeholder.com','owner-late-credited-placeholder.com'];
require __DIR__.'/Support/owner-renewal-fixture.php';
// Complete the independent native registrations before renewal cases advance the fake clock.
$lastDays=[];
foreach ([true,false] as $autoRenew) {
    [$registration]=$prepare(placeholderComFixtureName('owner-last-day-'.($autoRenew?'on':'off').'-placeholder.com'));
    same('succeeded',$reconcile->run($registration->id)->state,'Late owner registration confirmed');
    $lastDays[(int)$autoRenew]=$registration->domain()->firstOrFail();
}
[$creditedSource]=$prepare(placeholderComFixtureName('owner-late-credited-placeholder.com'));same('succeeded',$reconcile->run($creditedSource->id)->state,'Domain ready');
storefrontViews();
$clock->instant=new DateTimeImmutable('2027-09-01T12:00:00Z');
// Off: no form, no key in use, and a direct POST refuses with plain copy and no debt.
$setting('early_renewal',false);
same([],$owners->present($d->fresh())->renewNow,'Manual renewals off hide the request');
$html=$page($d);$noRenewalForm($html,$d,'Off page shows no renewal form');
$before=$ledger();$refused($d,['years'=>'1'],'You can’t renew online right now. Contact support to renew this domain.');
same($before,$ledger(),'Off request creates no invoice');

// No exact multi-year quotes: offer annual renewal while preserving the registry horizon checks.
$setting('early_renewal',true);$dto=$owners->present($d->fresh());
same(['url'=>route('domains.domains.renew',$d->id),'terms'=>[1],'order_by'=>'2027-10-17'],$dto->renewNow,'setting.early-renewal: Request offers horizon-bounded terms until the day before expiry');
$html=$page($d);
$assertRenewalForm=static function(string $html)use($d):void {
 $dom=storefrontDom($html);$forms=$dom->query('//form[@method="POST" and @action="'.route('domains.domains.renew',$d->id).'"]');same(1,$forms->length,'One actual owner renewal POST form');
 $form=$forms->item(0);same(1,$dom->query('.//input[@name="_request_key"]',$form)->length,'Request key belongs to that form');
 $button=$dom->query('.//button[@type="submit" and not(@disabled)]',$form);same(1,$button->length,'Renewal form has one enabled submit');
};$assertRenewalForm($html);
$form=storefrontDom($html);$options=$form->query('//select[@id="renew-years"]/option');
same(['1'],array_map(fn($option)=>$option->getAttribute('value'),iterator_to_array($options)),'Owner form offers exactly the supported annual term');
$option=$options->item(0);expect(str_starts_with(trim($option->textContent),TermChoice::years(1))&&preg_match('/\$[0-9]+\.[0-9]{2}$/',trim($option->textContent))===1,'Owner form visibly pairs the term and its exact total');
foreach (range(2,10) as $years) { same(0,$form->query('//select[@id="renew-years"]/option[@value="'.$years.'"]')->length,'Unsupported longer term is not offered'); }

// Term bounds and malformed input refuse before or at billing; none creates debt.
$before=$ledger();
foreach(['0','01','abc','',' 2','2.0','-1','100'] as $years){$refused($d,['years'=>$years],'Choose how many years to renew for.');}
$refused($d,[],'Choose how many years to renew for.');$refused($d,['years'=>['2']],'Choose how many years to renew for.');
foreach(['10','11','99'] as $years){$refused($d,['years'=>$years],'Domains can be registered for at most 10 years ahead. Choose a shorter term.');}
foreach (range(2,9) as $years) { $refused($d,['years'=>(string)$years],'Renewals longer than 1 year aren’t available for this domain yet. Renew for 1 year at a time.'); }
same($before,$ledger(),'Refused terms create no invoice');

// Foreign owner, wrong intent and another domain's key are refused before billing.
try{$controller->renew($req($d,['years'=>'1'],$other),$d->id);expect(false,'Foreign owner refused');}catch(Illuminate\Database\Eloquent\ModelNotFoundException){}
$replay(fn()=>$controller->renew($req($d,['years'=>'1'],null,'nameservers'),$d->id));
$wrong=$req($late,['years'=>'1']);$replay(fn()=>$controller->renew($wrong,$d->id));
same($before,$ledger(),'Foreign and mismatched intents create no invoice');

// Processing off is an internal refusal: generic copy, no reason code.
$bindings->setProcessing($server->id,false);
same([],$owners->present($d->fresh())->renewNow,'Processing off hides the request');
$noRenewalForm($page($d),$d,'Processing off page has no request');$refused($d,['years'=>'1'],OwnerRenewalController::UNAVAILABLE);$bindings->setProcessing($server->id, true, syntheticActivation());
same($before,$ledger(),'Paused processing creates no invoice');
// Raw rows retain invalid authority that normal model guards would refuse.
$policy=$d->fresh()->renewal_policy;
foreach (['spending','anchor','prior','price','service','domain'] as $case) {
    $rawDomain=$d->fresh()->getRawOriginal();$rawSource=$source->fresh()->getRawOriginal();$rawService=$d->service->fresh()->getRawOriginal();
    if($case==='spending'){$d->update(['renewal_policy'=>[...$policy,'automatic_spend_paused'=>true]]);}
    if($case==='anchor'){$d->update(['renewal_policy'=>[...$policy,'billing_anchor'=>[]]]);}
    $prior=null;
    if($case==='prior'){
        $prior=Operation::create(operationRow(['domain_id'=>$d->id,'service_id'=>$d->service_id,'server_id'=>$d->server_id,
            'registrar_key'=>$d->registrar_key,'account_fingerprint'=>$d->account_fingerprint,'authority_generation'=>$d->authority_generation,
            'operation_key'=>'owner-unresolved-nameservers','action'=>'nameservers','term'=>1,'state'=>'uncertain']));
        same($rawSource,$source->fresh()->getRawOriginal(),'Separate prior outcome keeps completed anchor valid');
    }
    if($case==='price'){DB::table('domains_domains')->where('id',$d->id)->update(['price_mode'=>'complimentary']);}
    if($case==='service'){$d->service->fresh()->update(['status'=>'suspended']);}
    if($case==='domain'){$d->update(['status'=>'cancelled']);}
    $unchanged=$ledger();same([],$owners->present($d->fresh())->renewNow,'Ineligible request hidden: '.$case);
    $noRenewalForm($page($d),$d,'Ineligible page has no renewal form: '.$case);
    $refused($d,['years'=>'1'],OwnerRenewalController::UNAVAILABLE);same($unchanged,$ledger(),'Ineligible page and POST preserve debt: '.$case);
    DB::table('domains_domains')->where('id',$d->id)->update($rawDomain);
    if($prior){DB::table('domains_operations')->where('id',$prior->id)->delete();}
    DB::table('services')->where('id',$d->service_id)->update($rawService);
}

// A form bills only the expiry and the total it showed; one that was opened before either changed creates nothing.
$inputs=[];foreach(storefrontDom($page($d))->query('//form[@data-renewal-form]//input[@type="hidden"]') as $input){$inputs[$input->getAttribute('name')]=$input->getAttribute('value');}
same([$d->provider_expires_at->format('Y-m-d'),$shown($d)['totals'][1]],[$inputs['expiry']??null,$inputs['totals[1]']??null],'The form carries what it shows');
$before=$ledger();
foreach([['totals'=>['1'=>'1.00']],['totals'=>[]],['expiry'=>'2026-10-18'],['expiry'=>['2027-10-18']]] as $old){$refused($d,['years'=>'1']+$old,Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnerRenewalController::CHANGED);}
same($before,$ledger(),'domain.renew-price: An outdated form creates no invoice');
// Success sends the owner to the invoice; duplicates return the same invoice.
Carbon\Carbon::setTestNow($clock->now());
$first=$req($d,['years'=>'1']);$stale=clone $first;$response=$controller->renew($first,$d->id);
$op=Operation::where('domain_id',$d->id)->where('action','renew')->sole();$invoice=Invoice::findOrFail($op->invoice_id);
same(route('invoices.show',['invoice'=>$invoice,'pay'=>1]),$response->getTargetUrl(),'domain.renew: Owner lands on the renewal invoice');
StoredWait::unpaid($op,'pending')->check('Requested term, due date and owner recorded');same([1,'2027-10-11',(int)$user->id,'pending'],[(int)$op->term,$invoice->due_at->format('Y-m-d'),(int)$invoice->user_id,$invoice->status],'Requested term, due date and owner recorded');
same('Domain renewal: owner-renew-placeholder.com (1 year, Oct 18, 2027 to Oct 18, 2028)',$invoice->items->sole()->description,'Invoice names the requested term');
$replay(fn()=>$controller->renew($stale,$d->id));$issued=$ledger();
same(route('invoices.show',['invoice'=>$invoice,'pay'=>1]),$controller->renew($req($d,['years'=>'1']),$d->id)->getTargetUrl(),'Fresh duplicate returns the same invoice');
same($issued,$ledger(),'Duplicate submit creates no second invoice');
$refused($d,['years'=>'3'],'This domain already has a renewal invoice for a different term. Pay that invoice, or contact support to change it.');
same($issued,$ledger(),'Different term on an issued cycle creates no invoice');
same(['invoice'=>route('invoices.show',$invoice)],$owners->present($d->fresh())->renewNow,'Issued cycle links its invoice instead of a form');
$issuedPage=domainPage($page($d));$noRenewalForm($page($d),$d,'Issued page has no second request');
$close=RenewalCycles::earlyCloseAt($op,$clock->now());
same('2027-09-08 12:00:00',$close?->format('Y-m-d H:i:s'),'The unpaid week ends before regular billing');
same([[route('invoices.show',$invoice)],false],[$issuedPage['invoice']['links'],isset($issuedPage['due'])],'The early invoice link has no competing due day');
same(1,substr_count(implode(' ',array_column($issuedPage['notices'],'text')),$close->setTimezone(new DateTimeZone('UTC'))->format('M j, Y, g:i A T')),'The notice shows the cancellation time once');
$setting('early_renewal',false);
same(['invoice'=>route('invoices.show',$invoice)],$owners->present($d->fresh())->renewNow,'Off retains the issued-invoice link');
same(route('invoices.show',['invoice'=>$invoice,'pay'=>1]),$controller->renew($req($d,['years'=>'1']),$d->id)->getTargetUrl(),'Turning requests off still returns the issued invoice');
same($issued,$ledger(),'Off duplicate creates nothing');$setting('early_renewal',true);

// Auto-renew off: billing refuses manual requests for a stopped renewal, so the page offers none; turning it on restores the form.
$policy=$late->fresh()->renewal_policy??[];$late->update(['renewal_policy'=>[...$policy,'renewals_stopped'=>true]]);$dto=$owners->present($late->fresh());
same(['Off',[]],[$dto->renewal,$dto->renewNow],'Auto-renew off hides the request billing refuses');
$html=$page($late);$noRenewalForm($html,$late,'Auto-renew off page shows no renewal form');
$refused($late,['years'=>'1'],OwnerRenewalController::UNAVAILABLE);same($issued,$ledger(),'Auto-renew off request creates no invoice');
$late->update(['renewal_policy'=>$policy]);$dto=$owners->present($late->fresh());
same(['On',[1]],[$dto->renewal,$dto->renewNow['terms']??null],'Auto-renew on offers the request again');

// Outside the calendar: hidden on the expiry date and refused with plain copy.
$clock->instant=new DateTimeImmutable('2027-10-17T23:00:00Z');expect($owners->present($late->fresh())->renewNow!==[],'Last request day still offers renewal');
$clock->instant=new DateTimeImmutable('2027-10-18T00:00:00Z');same([],$owners->present($late->fresh())->renewNow,'Expiry date hides the request');
$refused($late,['years'=>'1'],'This domain is too close to its expiry date to renew online. Contact support to renew it.');
same($issued,$ledger(),'Outside calendar creates no invoice');
same(1,Invoice::whereIn('id',Operation::where('action','renew')->pluck('invoice_id'))->count(),'Exactly one renewal invoice issued');

// Cycle states: paid, review and cancelled invoices each show one status; a retired unpaid cycle offers a replacement request.
$clock->instant=new DateTimeImmutable('2027-09-01T12:00:00Z');$cycle=static fn($domain=null)=>$owners->present(($domain??$d)->fresh())->renewNow;
$shows=static function(string $state,array $links,string $label,$domain=null)use($page,$d,$noRenewalForm):void {$domain??=$d;$html=$page($domain);$read=domainPage($html);
    same([$state,$links,false],[$read['invoice']['state'],$read['invoice']['links'],isset($read['due'])],$label.' shows its state and where it leads');$noRenewalForm($html,$domain,$label.' shows no form');
    same(count(preg_grep('~/invoices/~',$links)),storefrontDom($html)->query('//a[contains(@href,"/invoices/")][not(ancestor::section[@id="history"])]')->length,$label.' offers no other way to pay');};
// Paid and held labels read stored states on the late domain's own renewal, so the native cycle keeps its billed debt.
$controller->renew($req($late,['years'=>'1']),$late->id);$label=Operation::where('domain_id',$late->id)->where('action','renew')->sole();
DB::table('invoices')->where('id',$label->invoice_id)->update(['status'=>'paid']);same(['status'=>'paid'],$cycle($late),'Paid cycle shows payment received');
$shows('paid',[route('invoices.show',Invoice::findOrFail($label->invoice_id))],'Paid page',$late);
DB::table('invoices')->where('id',$label->invoice_id)->update(['status'=>'pending']);DB::table('domains_operations')->where('id',$label->id)->update(['state'=>'held']);
same(['status'=>'review'],$cycle($late),'Held cycle shows review');$shows('review',[],'Review page',$late);
StoredWait::unpaid($op,'pending')->check('The native cycle still waits on its unpaid invoice');same('pending',$invoice->fresh()->status,'The native cycle still waits on its unpaid invoice');
DB::transaction(fn()=>$invoice->fresh()->update(['status'=>'cancelled']));$cancelled=$ledger();
same(['status'=>'cancelled'],$cycle(),'Cancelled invoice shows its status');$support=[\Paymenter\Extensions\Servers\Domains\Presentation\Missing::supportUrl()];$shows('cancelled',$support,'Cancelled page');
$refused($d,['years'=>'2'],OwnerRenewalController::CANCELLED);same($cancelled,$ledger(),'Cancelled cycle request creates no invoice');
MoneyFacts::retireUnpaid($op, $clock);
DB::table('invoice_transactions')->insert(['invoice_id'=>$invoice->id,'amount'=>$op->amount,'fee'=>'0.00','status'=>'succeeded','created_at'=>now(),'updated_at'=>now()]);
same(['status'=>'review'],$cycle(),'Retired cycle with payment history shows review');DB::table('invoice_transactions')->where('invoice_id',$invoice->id)->delete();
$clock->instant=new DateTimeImmutable('2027-10-18T00:00:00Z');same(['status'=>'cancelled'],$cycle(),'Retired unpaid cycle remains visible after cutoff');
$shows('cancelled',[],'Retired cutoff page');
same(1,storefrontDom($page($d))->query('//*[@id="auto-renew"]//a[@href="'.$support[0].'"]')->length,'The Auto-renew row leads to support instead');
$clock->instant=new DateTimeImmutable('2027-09-01T12:00:00Z');$setting('early_renewal',false);
same(['status'=>'cancelled'],$cycle(),'Retired unpaid cycle remains visible with requests off');$setting('early_renewal',true);
fixtureRules($server, ['due_days'=>'invalid']);same(['status'=>'cancelled'],$cycle(),'Retired unpaid cycle remains visible with invalid calendar');fixtureRules($server, ['due_days'=>null]);
same([1],$cycle()['terms']??null,'Retired unpaid cycle offers a replacement request');
$html=$page($d);same(false,isset(domainPage($html)['invoice']),'Retired page shows the form, not the status');$assertRenewalForm($html);
// Replacement proof covers every debt, even beyond one page or under an unexpected key.
$copies=[];$copyInvoices=[];$copyItems=[];
$duplicate=static function(Operation $original,string $key,?string $base=null)use(&$copyInvoices,&$copyItems):Operation {
    $invoice=Invoice::findOrFail($original->invoice_id)->getRawOriginal();unset($invoice['id'],$invoice['number']);
    $invoiceId=DB::table('invoices')->insertGetId($invoice);$copyInvoices[]=$invoiceId;
    $item=\App\Models\InvoiceItem::findOrFail($original->invoice_item_id)->getRawOriginal();unset($item['id']);$item['invoice_id']=$invoiceId;
    $itemId=DB::table('invoice_items')->insertGetId($item);$copyItems[]=$itemId;
    $copy=$original->replicate();$copy->operation_key=$key;$copy->invoice_id=$invoiceId;$copy->invoice_item_id=$itemId;
    if($base!==null){$copy->base_expires_at=$base;}$copy->save();
    // Each copy carries its own closure row, as its retirement would record it.
    $terminal=[...(Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAttempt::of($original)->terminal()['evidence']??[]),'operation_key'=>$key,'invoice_id'=>$invoiceId];
    DB::transaction(fn()=>Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationWriter::at(new DateTimeImmutable('now',new DateTimeZone('UTC')))
        ->recordTerminal((int)$copy->id,'renewal_cancelled_unpaid',$terminal));
    return $copy;
};
for($i=1;$i<=101;$i++){
    $copy=$duplicate($op->fresh(),$i===101?'owner-cycle-unexpected':$op->operation_key.':replacement:'.$i);$copies[]=$copy->id;
}
foreach([1,2] as $pass){
    same(null,$bounded(fn()=>OwnedDomains::renewalCycle($d->fresh())),'Every retired debt permits replacement: '.$pass);
    same(['status'=>'cancelled'],$bounded(fn()=>OwnedDomains::renewalCycle($d->fresh(),true)),'Large retired cycle retains its status: '.$pass);
}
DB::table('domains_operations')->where('id',$copy->id)->update(['safe_code'=>'needs_review']);
same(['status'=>'review'],$bounded(fn()=>OwnedDomains::renewalCycle($d->fresh())),'Unexpected-key debt on the second page blocks replacement');
DB::table('domains_operations')->where('id',$copy->id)->update(['safe_code'=>'renewal_cancelled_unpaid']);
DB::table('domains_operations')->where('id',$copy->id)->update(['base_expires_at'=>'not-a-date']);
same(['status'=>'review'],$bounded(fn()=>OwnedDomains::renewalCycle($d->fresh())),'Malformed retained expiry still requires review');
same(['status'=>'review'],$bounded(fn()=>OwnedDomains::renewalCycle($d->fresh(),true)),'Malformed retained expiry has no cancelled fallback');
DB::table('domains_operations')->where('id',$copy->id)->update(['base_expires_at'=>$op->getRawOriginal('base_expires_at')]);
DB::table('domains_operations')->where('id',$op->id)->update(['safe_code'=>'needs_review']);
same(['status'=>'review'],$bounded(fn()=>OwnedDomains::renewalCycle($d->fresh())),'Old debt outside the newest 100 blocks replacement');
DB::table('domains_operations')->where('id',$op->id)->update(['safe_code'=>'renewal_cancelled_unpaid']);
DB::table(Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationSchema::EVIDENCE)->whereIn('operation_id',$copies)->delete();DB::table('domains_operations')->whereIn('id',$copies)->delete();
DB::table('invoice_items')->whereIn('id',$copyItems)->delete();DB::table('invoices')->whereIn('id',$copyInvoices)->delete();
$response=$controller->renew($req($d,['years'=>'1']),$d->id);$replacement=Operation::where('domain_id',$d->id)->where('action','renew')->orderByDesc('id')->first();
$replacementUrl=route('invoices.show',Invoice::findOrFail($replacement->invoice_id));
same([$op->operation_key.':replacement:1',1,$replacementUrl.'?pay=1'],[$replacement->operation_key,(int)$replacement->term,$response->getTargetUrl()],'Replacement request lands on its own invoice');
same(['invoice'=>$replacementUrl],$cycle(),'Replacement cycle links its invoice');
$savedTime=$clock->instant;$rawReplacement=$replacement->getRawOriginal();
$clock->instant=new DateTimeImmutable('2027-10-18T00:00:00Z');
DB::table('domains_operations')->where('id',$replacement->id)->update(['state'=>'uncertain']);$unchanged=$ledger();
foreach([1,2] as $pass){
    same(['status'=>'review'],$bounded(fn()=>$cycle()),'Expired replacement preserves uncertain outcome: '.$pass);
    same($unchanged,$ledger(),'Repeated replacement read preserves retired and current debt: '.$pass);
}
DB::table('domains_operations')->where('id',$replacement->id)->update($rawReplacement);$clock->instant=$savedTime;
same(['invoice'=>$replacementUrl],$cycle(),'Restored replacement still owns its invoice');
// Newer history for other cycles cannot hide the current invoice.
$copies=[];$copyInvoices=[];$copyItems=[];
for($i=0;$i<105;$i++){
    $copy=$duplicate($op->fresh(),'renew:'.$d->id.':g'.$d->authority_generation.':2026-10-18:replacement:'.$i,'2026-10-18');$copies[]=$copy->id;
}
foreach([strtoupper($replacement->operation_key),strtoupper($op->operation_key),$op->operation_key.'0:replacement:1'] as $key){
    $copy=$duplicate($op->fresh(),$key);$copies[]=$copy->id;
}
same(['invoice'=>$replacementUrl],$bounded(fn()=>$cycle()),'Large unrelated history preserves the current invoice');
$html=$page($d);expect(str_contains($html,'(Unpaid)'),'Large history page still links the current invoice');
DB::table(Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationSchema::EVIDENCE)->whereIn('operation_id',$copies)->delete();DB::table('domains_operations')->whereIn('id',$copies)->delete();
DB::table('invoice_items')->whereIn('id',$copyItems)->delete();DB::table('invoices')->whereIn('id',$copyInvoices)->delete();

// Late annual requests share the preview's expiry limit with the writer.
foreach ([true,false] as $autoRenew) {
    $lastDay=$lastDays[(int)$autoRenew];
    $lastDay->update(['renewal_policy'=>[...($lastDay->renewal_policy??[]),'owner_auto_renew'=>$autoRenew]]);
    $clock->instant=new DateTimeImmutable('2027-10-17T23:59:59Z');
    same(['terms'=>[1],'order_by'=>'2027-10-17'],array_intersect_key($billing->renewalChoices($lastDay),['terms'=>1,'order_by'=>1,'late'=>1]),'Last-day preview: '.($autoRenew?'On':'Off'));
    $response=$controller->renew($req($lastDay,['years'=>'1']),$lastDay->id);
    $lastOp=Operation::where('domain_id',$lastDay->id)->where('action','renew')->sole();$lastInvoice=Invoice::findOrFail($lastOp->invoice_id);
    same(route('invoices.show',['invoice'=>$lastInvoice,'pay'=>1]),$response->getTargetUrl(),'Last-day POST accepts annual request');
    same('2027-10-17',$lastInvoice->due_at->format('Y-m-d'),'Late invoice is due today');
    same($lastInvoice->id,$billing->invoice($lastDay->id,$user,1)->id,'Late duplicate reuses invoice');
    if($autoRenew){same($lastInvoice->id,$billing->invoice($lastDay->id)->id,'Scheduled billing reuses late manual cycle');}
    else{same(null,$billing->invoice($lastDay->id),'Owner Off still skips scheduled billing');}
    same(1,Operation::where('domain_id',$lastDay->id)->where('action','renew')->count(),'One late cycle invoice');
    $clock->instant=new DateTimeImmutable('2027-10-18T00:00:00Z');$before=$ledger();
    same(['status'=>'review'],$owners->present($lastDay->fresh())->renewNow,'Expiry hides the payment link and shows review until the debt closes');
    $expired=domainPage($page($lastDay));
    same([false,[]],[isset($expired['pay']),$expired['invoice']['links']],'Expiry leaves no payment action');
    same('pending',$lastInvoice->fresh()->status,'Owner page leaves pending debt unchanged');
    $refused($lastDay,['years'=>'2'],'This domain is too close to its expiry date to renew online. Contact support to renew it.');
    same($before,$ledger(),'Expired duplicate and page are read-only');
}

// Owner copy for every billing refusal hides reasons and internal messages.
foreach([[new RuntimeIneligible(RuntimeReason::SpendingPaused),OwnerRenewalController::UNAVAILABLE],[new RuntimeIneligible(RuntimeReason::LifecycleNotReady),OwnerRenewalController::UNAVAILABLE],
    [new RuntimeIneligible(RuntimeReason::MissingAnchor),OwnerRenewalController::UNAVAILABLE],[new DomainException('Domain renewal is unavailable.'),OwnerRenewalController::UNAVAILABLE],
    [new DomainException('Renewal is off for this adopted registration.'),'Auto-renew is off for this domain. Contact support if you want to renew it.'],
    [new RuntimeException('Renewal term exceeds the registry horizon.'),OwnerRenewalController::UNAVAILABLE]] as [$error,$copy]){same($copy,OwnerRenewalController::refusal($error),'Owner copy for '.$error->getMessage());}
foreach([[null,'This domain already has a renewal invoice for a different term. Pay that invoice, or contact support to change it.'],['cancelled',OwnerRenewalController::CANCELLED],
    ['review','This renewal is under review. Contact support if you need an update on this renewal.']] as [$state,$copy]){same($copy,OwnerRenewalController::refusal(new DomainException('Existing renewal obligation requires review.'),$state),'Issued cycle copy for '.($state??'term'));}
foreach([Paymenter\Extensions\Servers\Domains\Jobs\RunOperation::class,App\Jobs\Server\CreateJob::class] as $job){Queue::assertNotPushed($job);}
// Money that lands on a closed early invoice: the customer page says where it went.
$setting('early_renewal',true);$retire=new RenewalCycles($bindings,$clock);$refunds=new \Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds($clock);
$domain=$creditedSource->domain()->firstOrFail();
$clock->instant=new DateTimeImmutable('2027-08-01T12:00:00Z');$closed=Carbon\Carbon::withTestNow($clock->now(),fn()=>$billing->invoice($domain->id,$user,1));$op=Operation::where('invoice_id',$closed->id)->sole();DB::table('domains_operations')->where('id',$op->id)->update(['created_at'=>'2027-08-01 12:00:00']);
$clock->instant=new DateTimeImmutable('2027-08-09T12:00:00Z');$retire->closeEarlyUnpaid($domain->id);same('cancelled',$closed->fresh()->status,'The week closes the invoice');
App\Helpers\ExtensionHelper::addPayment($closed->id,null,'1.00');$refunds->creditRejected($op->id);
expect(str_contains($page($domain),'$1.00 added to account credit'),'Customer page says where the money went');
echo "Owner renewal off, terms, foreign, replay, success, duplicate, issued link, auto-renew off, cycle states and calendar refusals passed.\n";$nativeSuccessful=true;
