<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/adoption-confirm.php';
require __DIR__.'/storefront.php';
require_once __DIR__.'/fixture-cases.php';
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Data\Adoption\StaffContext;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains;
use Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerPorts;
use Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperations;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\{DomainBilling, RenewalCycles};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Http\FormKeys;
use Paymenter\Extensions\Servers\Domains\Http\Controllers\{OwnedDomainController, OwnerRenewalController};
use Illuminate\Http\Request;

/** The original customer matrix, partitioned without replacing native finance; several parts share one prepared fixture. */
function adoptionCustomerScenario(string ...$parts): void
{
if($parts===[]||array_diff($parts,['display','renewal','replacements'])!==[]){throw new InvalidArgumentException('Unknown adoption customer partition');}
extract(adoptionCommitFixture(registrars:['enom'])); require dirname(__DIR__,2).'/Domains/routes/owned.php'; storefrontViews();
$old=App\Models\Invoice::create(['user_id'=>$owner->id,'currency_code'=>'USD','status'=>'paid','number'=>'H-100']);
$old->items()->create(['reference_type'=>$service->getMorphClass(),'reference_id'=>$service->id,'description'=>'Historical registration','quantity'=>1,'price'=>'13.00']);
DB::table('invoices')->where('id',$old->id)->update(['number'=>'H-100']);
$collision=App\Models\Invoice::create(['user_id'=>$owner->id,'currency_code'=>'USD','status'=>'paid']);DB::table('invoices')->where('id',$collision->id)->update(['number'=>(string)$old->id]);
$r=$reader->preview($target,new StaffContext($staff->id,'Verified original customer',true));$a=$r;$d=$commit->confirm($a->ticket(), $staff);
approvedEnomLiveFixture($binding->serverId, renewals: true); // New renewal invoices need a Live account that is listed, on and renewing.
config(['settings.company_name'=>' <Synthetic & Company> ']);
$billing=new DomainBilling($bindings,$guard,$clock,catalogue: $GLOBALS['caps']??null);$owners=new OwnedDomains($clock,new OwnerPorts(),billing:$billing);$dto=$owners->present($d);
$prepared=get_defined_vars();
$run=static function(string $part)use($prepared):void {extract($prepared);
if($part==='display'){
same('Off',$dto->renewal,'DNR badge');same('Completed',$dto->progress[0]['state'],'Adoption activity');same($old->fresh()->number,$dto->history[0]['number'],'Batch native invoice number');
same(route('invoices.show',$old->fresh()),$dto->history[0]['url'],'Historical URL uses native number route key despite numeric ID collision');
$issued=DB::table('invoices')->where('id',$old->id)->value('created_at');DB::table('invoices')->where('id',$old->id)->update(['created_at'=>'2026-01-15 09:00:00']);same('2026-01-15',$owners->present($d)->history[0]['date'],'History dates an unpaid-by-gateway invoice by its issue date');
$paidAt=DB::table('invoice_transactions')->insertGetId(['invoice_id'=>$old->id,'amount'=>'13.00','fee'=>'0.00','status'=>'succeeded','created_at'=>'2026-01-20 10:00:00','updated_at'=>'2026-01-20 10:00:00']);
same('2026-01-20',$owners->present($d)->history[0]['date'],'History dates a paid invoice by its payment');DB::table('invoice_transactions')->where('id',$paidAt)->delete();DB::table('invoices')->where('id',$old->id)->update(['created_at'=>$issued]);
$html=view('domains::show',['domain'=>$dto])->render();
expect(!str_contains($html,'Company&gt; Registration')&&!str_contains($html,'<Synthetic & Company>'),'Detail has no registration badge and never renders the company unescaped');$page=domainPage($html);
same(['off',null,[route('tickets.create')]],[$page['auto_renew']['state'],$page['auto_renew']['opens'],$page['keep_support']['links']],'An imported stop keeps Auto-renew off and links to support in the header');
same([['paid',[$dto->history[0]['url']]],['completed',[]]],array_map(static fn($step)=>[$step['state'],$step['links']],$page['history']),'Adoption and the historical invoice are visible in activity');
same('cancellation',$dto->renewalOff,'Native cancellation takes precedence over adopted stop');
DB::transaction(function()use($d,$bindings):void {
$l=\Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks::take($d);$l['cancel']=collect();
$l['domain']=clone $l['domain'];$policy=$l['domain']->renewal_policy;
$l['domain']->renewal_policy=[...$policy,'owner_auto_renew'=>false,'renewals_stopped'=>true];
same('staff',\Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalStop::offReason($l),'Staff takes precedence over adopted and owner');
$l['domain']->renewal_policy=[...$policy,'owner_auto_renew'=>false];
expect(\Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalStop::blocked($l),'Original adopted do-not-renew is a hard stop without cancellation');
same('adopted',\Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalStop::offReason($l),'Adopted reason when no cancellation or staff stop');
try{\Paymenter\Extensions\Servers\Domains\Renewal\Cycle\DomainBilling::requireAuthority($l,$bindings,true);expect(false,'Adopted manual authority refused');}
catch(\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeIneligible $e){same(\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeReason::LifecycleNotReady,$e->reason,'Adopted authority refuses for lifecycle');}
});
$preference=new \Paymenter\Extensions\Servers\Domains\Renewal\Cycle\OwnerAutoRenew($clock);
$refused=false;try{$preference->set($owner,$d->id,true);}catch(DomainException){$refused=true;}expect($refused,'Adopted DNR switch cannot be toggled');
same([],$owners->present($d)->autoRenew,'Adopted hard stop hides switch');same([],$owners->present($d)->renewNow,'Adopted hard stop hides manual request');
$text=strip_tags(preg_replace('~<(script|style)\b[^>]*>.*?</\1>~si','',$html));foreach(['account-enom','synthetic-secret','provider_domain_id','account_fingerprint']as$private){expect(!str_contains($text,$private),'Customer excludes private registrar account details');}
$money=scenarioMoney();$clock->time=new DateTimeImmutable('2027-10-21T00:00:00Z');$expired=$owners->present($d);same(['Expired','err'],[$expired->status,$expired->tone],'Read-only expired display');same($dto->history,$expired->history,'Expired history remains accessible');same('example.com',$d->fresh()->reservation_name,'Expired name stays reserved');same($money,scenarioMoney(),'Presentation never rewrites finances');
try{$owners->owned($other,$d->id);expect(false,'Cross-owner detail must refuse');}catch(Illuminate\Database\Eloquent\ModelNotFoundException){}
return;
}
config(['settings.company_name'=>' ']);
// Separate serialized renewal-on adoption, retaining the same native service and history.
DB::table('domains_domains')->where('id',$d->id)->delete();
DB::table('service_cancellations')->where('service_id',$service->id)->delete();$clock->time=new DateTimeImmutable('2026-10-19T00:00:00Z');
$r=$reader->preview($target,$context);same('ready',$r->code,'Fresh renewal-on customer fixture');$a=$r;$d=$commit->confirm($a->ticket(), $staff);
if($part==='renewal'){
foreach (['2027-10-12'=>'2027-10-13','2027-10-13'=>null,'2027-10-14'=>null] as $today=>$due) {
 $clock->time=new DateTimeImmutable($today.'T00:00:00Z');$projected=$owners->present($d->fresh(),false);
 same($due===null?'review':null,$projected->renewalInvoice['state']??null,'Only a renewal past its cutoff asks for a review '.$today);
 $page=domainPage(view('domains::show',['domain'=>$projected])->render());same([$due===null?'review':null,[],false],[$page['invoice']['state']??null,$page['invoice']['links']??[],isset($page['due'])],'The page promises no invoice or due date before one is issued '.$today);
}
// The list reads the clock the site binds, as production does. Both pages must agree with billing near midnight on either side of UTC.
app()->instance(Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,$clock);
foreach (['2027-10-13T00:30:00+05:30'=>null,'2027-10-12T23:30:00-07:00'=>'2027-10-13'] as $local=>$due) {
 $clock->time=new DateTimeImmutable($local);$projected=$owners->present($d->fresh(),false);
 $listed=(new \Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainSummaries)->one($owner,$d->id,$clock->now()->getTimestamp());
 same($due===null,($projected->renewalInvoice['state']??null)==='review','Detail reads the billing clock date '.$local);
 same($due===null,$listed->renewalInvoiceReview,'Domains list agrees with the domain page at '.$local);
}
}
$clock->time=new DateTimeImmutable('2027-09-25T00:00:00Z');
fixtureRules($product->server, ['early_renewal'=>true]);
$invoice=$billing->invoice($d->id,$owner);$op=Operation::where('invoice_id',$invoice->id)->sole();
fixtureRules($product->server, ['due_days'=>10]);
foreach(['Management\\Records\\DnsTemplatesSchema','Storefront\\Search\\PublicQuotaSchema'] as $schema){('Paymenter\\Extensions\\Servers\\Domains\\'.$schema)::install();}
$session=app('request')->session();
$request=static function(string $method,string $path,array $data=[])use($owner,$session):Request {
    $r=Request::create($path,$method,$data);$r->setUserResolver(fn()=>$owner);$r->setLaravelSession($session);return $r;
};
$show=static fn()=>(new OwnedDomainController($owners))->show($request('GET','/domains/'.$d->id),$d->id)->render();
if($part==='renewal'){
$issued=$owners->present($d->fresh(),false);same('2027-10-13',$issued->renewalDue,'Issued due remains frozen after setting edit');
$page=domainPage(view('domains::show',['domain'=>$issued])->render());same([[route('invoices.show',$invoice)],['2027-10-13']],[$page['invoice']['links'],$page['due']['dates']],'The issued invoice is one link, with its frozen due date');
$c=App\Models\ServiceCancellation::create(['service_id'=>$service->id,'type'=>'end_of_period','reason'=>'Stop the next renewal after issued debt']);
$stopped=$owners->present($d->fresh(),false);same('Off',$stopped->renewal,'Later stop turns future renewal off');same('pending',$stopped->renewalInvoice['state'],'Issued debt remains visible after later stop');
$page=domainPage($show());
same(['off','keep',[route('domains.domains.keep',$d->id)]],[$page['auto_renew']['state'],$page['auto_renew']['opens'],$page['auto_renew']['forms']],'A later stop can be withdrawn before the due date');
same(['pending',[route('invoices.show',$invoice)],['2027-10-13']],[$page['invoice']['state'],$page['invoice']['links'],$page['due']['dates']],'The issued invoice stays open with its due date');
DB::table('invoices')->where('id',$invoice->id)->update(['status'=>'paid']);
$paid=$owners->present($d->fresh(),false);same('paid',$paid->renewalInvoice['state'],'Paid debt presented distinctly');
$page=domainPage($show());
same(['paid',false,false],[$page['invoice']['state'],isset($page['due']),isset($page['renew'])],'Paid renewal remains visible, with no second payment');
same($stopped->expiry,$paid->expiry,'Payment alone does not advance the registrar expiry');
return;
}
$c=App\Models\ServiceCancellation::create(['service_id'=>$service->id,'type'=>'end_of_period','reason'=>'Stop the next renewal after issued debt']);
DB::table('invoices')->where('id',$invoice->id)->update(['status'=>'paid']);
// The adopted page uses the current cycle for both retained debt and replacement requests.
$c->delete();$controller=new OwnerRenewalController($owners,$billing);
$post=static function()use($controller,$request,$d,$billing){$r=$request('POST','/domains/'.$d->id.'/renew',['years'=>'1','expiry'=>$d->fresh()->provider_expires_at->format('Y-m-d'),'totals'=>array_column(rescue(fn()=>$billing->renewalChoices($d->fresh())['lines']??[],[],false),'total','years')]);
    $r->request->set('_request_key',FormKeys::issue($r,'owner:'.$d->id.':renew'));return $controller->renew($r,$d->id);};
$debt=static fn()=>serialize([scenarioMoney(),Operation::where('domain_id',$d->id)->get()->map->getRawOriginal()->all()]);
$renewUrl=route('domains.domains.renew',$d->id);
$renewOpen=route('domains.domains.show',$d->id).'?edit=renew#edit-renew';
$renewalControls=static fn(string $html)=>storefrontDom($html)->query('//form[@action="'.$renewUrl.'"]|//*[@formaction="'.$renewUrl.'"]|//a[@href="'.$renewOpen.'"]|//dialog[@id="edit-renew"]|//select[@id="renew-years"]')->length;
// Where the page leads to pay, wherever that link is. History only names past invoices.
$payLinks=static fn(string $html)=>array_map(static fn($a)=>$a->value,iterator_to_array(storefrontDom($html)->query('//a[not(ancestor::section[@id="history"])]/@href[contains(.,"/invoices/")]')));
DB::table('invoices')->where('id',$invoice->id)->update(['status'=>'pending']);
$cycles=new RenewalCycles($bindings,$clock);$cycles->retireUnpaid($op->id);
same(['state'=>'cancelled'],$owners->present($d->fresh(),false)->renewalInvoice,'Adopted retired cycle remains visible without forms');
config(['settings.credits_auto_use'=>false]);
foreach(['unpaid','refund'] as $replacementCase){
    $before=$debt();$dto=$owners->present($d->fresh());$html=$show();
    same([],$dto->renewalInvoice,'Adopted replaceable cycle does not suppress form: '.$replacementCase);
    expect(isset($dto->renewNow['url']),'Adopted replacement request admitted: '.$replacementCase);
    $form=storefrontDom($html);
    same(1,$form->query('//dialog[@id="edit-renew"]/form[@method="POST" and @action="'.$renewUrl.'"]')->length,'One adopted replacement form: '.$replacementCase);
    same(1,$form->query('//dialog[@id="edit-renew"]//button[@type="submit"]')->length,'Adopted replacement submit: '.$replacementCase);
    same(1,$form->query('//dialog[@id="edit-renew"]//input[@name="_request_key"]')->length,'Adopted replacement has native intent: '.$replacementCase);
    same(['1'],array_map(static fn($option)=>$option->getAttribute('value'),iterator_to_array($form->query('//dialog[@id="edit-renew"]//select[@name="years"]/option'))),'Adopted replacement remains annual: '.$replacementCase);
    expect(!isset(domainPage($html)['invoice']),'Adopted replacement page has no stale cycle status: '.$replacementCase);
    same($before,$debt(),'Adopted replacement page is read-only: '.$replacementCase);
    $response=$post();$replacement=Operation::where('domain_id',$d->id)->where('action','renew')->orderByDesc('id')->firstOrFail();
    same($op->operation_key.':replacement:'.($replacementCase==='unpaid'?1:2),$replacement->operation_key,'Adopted replacement has its own cycle key: '.$replacementCase);
    same(route('invoices.show',['invoice'=>$replacement->invoice_id,'pay'=>1]),$response->getTargetUrl(),'Adopted POST returns replacement invoice: '.$replacementCase);
    $after=$debt();same($response->getTargetUrl(),$post()->getTargetUrl(),'Adopted replacement POST retry returns same invoice: '.$replacementCase);same($after,$debt(),'Adopted retry creates no duplicate debt: '.$replacementCase);
    $html=$show();$pending=domainPage($html);$url=route('invoices.show',App\Models\Invoice::findOrFail($replacement->invoice_id));
    same([[$url],[$response->getTargetUrl()]],[$pending['invoice']['links'],$pending['pay']['links']],'Only Pay opens the replacement payment dialog: '.$replacementCase);
    $shown=$owners->present($d->fresh());
    $steps=collect($pending['history']);
    same([[[$url]],1],[$steps->where('state','invoiced')->pluck('links')->all(),$steps->pluck('links')->flatten()->filter(fn($link)=>$link===$url)->count()],'The issued renewal links its invoice once in History');
    same([false,null,'off',[route('account.payment-methods')]],[$shown->autoPay,$shown->autoPayCovers,$pending['auto_pay']['state']??null,$pending['auto_pay']['links']??[]],'An unlinked service gives the owner the payment settings');
    expect($renewalControls($html)===0,'Adopted current debt replaces request form: '.$replacementCase);
    $item=App\Models\InvoiceItem::findOrFail($replacement->invoice_item_id);$rawItem=$item->getRawOriginal();
    DB::table('invoice_items')->where('id',$item->id)->update(['price'=>'0.01']);$html=$show();
    same(['review',[],0],[domainPage($html)['invoice']['state'],$payLinks($html),$renewalControls($html)],'Adopted invalid retained item shows review and nothing to pay: '.$replacementCase);
    DB::table('invoice_items')->where('id',$item->id)->update($rawItem);

    if($replacementCase==='refund'){break;}
    // A real native payment and staff refund preserve the old debt before replacement review.
    App\Helpers\ExtensionHelper::addPayment($replacement->invoice_id,null,$replacement->amount);
    $replacement->fresh()->update(['state'=>'held']);
    DB::table('roles')->where('id',$staff->role_id)->update(['permissions'=>json_encode([...$permissions,'admin.invoices.update','admin.invoice_transactions.create','admin.domains.operations.replacement'])]);
    (new Refunds($clock))->refundHeld($staff->fresh(),$replacement->id,'staff_review');
    $ticket=StaffOperationReview::ticket($staff->id,$d->id,$replacement->id,'replacement',StaffOperationReview::stamp($replacement->fresh(),$d->fresh()),$clock);
    (new StaffOperations($clock))->run($staff->fresh(),$d->id,$replacement->id,'replacement',$ticket,'Allow replacement after unsent renewal refund');
    $reviewedId=$replacement->id;$reviewed=$replacement->fresh()->getRawOriginal();
}
same($reviewed,Operation::findOrFail($reviewedId)->getRawOriginal(),'Adopted replacement retains reviewed refund evidence');
};
if(count($parts)===1){$run($parts[0]);return;}
nativeFixtureCases(array_combine($parts,array_map(static fn(string $part)=>static fn()=>$run($part),$parts)),$prepared);
}
