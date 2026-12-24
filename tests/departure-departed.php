<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Registrar and payment transports are synthetic.
declare(strict_types=1);
require __DIR__.'/departure-credit.php';
use App\Models\User;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions;
use Paymenter\Extensions\Servers\Domains\Presentation\{State,StatusPill};
use Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainSummaries;

$nativeSuccessful=false;
// The synthetic registration was charged a different amount. Staff reviewed that charge here, so the departure leaves
// nothing to do; an unreviewed charge stays in Needs attention (departure-money-review-attention-test).
Illuminate\Support\Facades\DB::table('domains_obligation_alerts')->where('domain_id',$d->id)->where('code','operation_review')->whereNull('resolved_at')->update(['resolved_at'=>$clock->now()->getTimestamp()]);
// The departure above is confirmed as moved to another registrar, with the paid unsent renewal returned as credit.
$owner=User::findOrFail($d->user_id);
$row=(new DomainSummaries)->listed($owner,$clock->now()->getTimestamp())['managed:'.$d->id]??null;
expect($row!==null,'The departed domain stays with its owner');
$pill=StatusPill::summary($row);
same(['Transferred away','Moved to another registrar'],[$pill['label']??null,$pill['reason']??null],'Customers read the saved departure as transferred away with its reason');
// A departed domain belongs only to the ended tab.
foreach(['Audit\\EventSchema','Management\\Records\\DnsTemplatesSchema','Storefront\\Search\\PublicQuotaSchema','Holding\\Identity\\NativeIntentSchema'] as $schema){('Paymenter\\Extensions\\Servers\\Domains\\'.$schema)::install();}
require dirname(__DIR__).'/Domains/routes/web.php';require dirname(__DIR__).'/Domains/routes/owned.php';app('router')->getRoutes()->refreshNameLookups();view()->addNamespace('domains',dirname(__DIR__).'/Domains/resources/views');
$listed=static function(string $query)use($owner):array{
    $request=Illuminate\Http\Request::create('/domains'.$query);$request->setUserResolver(static fn()=>$owner);
    $data=app(Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedDomainController::class)->index($request)->getData();
    return [array_map(static fn($row)=>$row->name,$data['domains']->items()),$data['filterCounts']['inactive']??0,$data['filterCounts']['']??0];};
same([[],1,0],$listed(''),'The departed domain remains counted but is absent from Current');
same([[$d->domain],1,0],$listed('?status=inactive'),'The ended tab lists the departed domain');
same([[],1,0],$listed('?q='.urlencode($d->domain)),'Searching Current does not bring back a departed domain');
same([[$d->domain],1,0],$listed('?status=inactive&q='.urlencode($d->domain)),'Searching Ended keeps its match');
// Staff read the same word and reason, with no step, on the list and the domain page.
$status=DomainDecisions::status($d->fresh());
same(['transferred_away','Transferred away','Moved to another registrar',null,false],[$status['key'],$status['label'],$status['reason'],$status['step'],$status['act']],'Staff read the saved departure with nothing to do');
same(State::TransferredAway,State::tryFrom($status['key']),'The staff head shows the transferred away status');
// The staff page reads the saved departure: its staff note and who confirmed it, without the review's sections.
$staffName=trim($staff->first_name.' '.$staff->last_name);
Livewire\Livewire::actingAs($staff)->test(ViewDomain::class,['record'=>$d->id])->assertSuccessful()
    ->assertSee($d->fresh()->renewal_policy['departure']['note'])->assertSee($staffName)
    // Nothing on the page changes the departed domain: no registrar read, departure step or free renewal is offered.
    ->assertActionHidden('sync_now')->assertActionHidden('check_departure')->assertActionHidden('confirm_departure')
    ->assertActionHidden('resume_observation')->assertActionHidden('complimentary_renewal');
same([false,[]],[DomainDecisions::syncNow($d->fresh()),array_values(array_filter(\Paymenter\Extensions\Servers\Domains\Admin\Actions\HoldingActions::make($d->fresh()),fn($a)=>$a->isVisible()))],
    'A departed domain offers no sync and no renewal invoice action');
// History keeps the departure's saved outcomes, with the exact saved credit, after the earlier registrar reads.
$saved=$d->fresh()->renewal_policy['departure'];
$departed=array_values(array_filter(Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainHistory::entries($d->fresh()),fn($r)=>is_array($r)&&str_starts_with((string)($r['__key']??''),'departed-')));
$name=(fn(string $n)=>ctype_digit($n)?'Invoice #'.$n:$n)(Paymenter\Extensions\Servers\Domains\Admin\Support\Facts::invoiceName((int)$invoice->id));
same([5,true,true],[count($departed),str_contains((string)$departed[1]['event'],$name),str_contains((string)$departed[4]['sub'],$d->fresh()->user->email)],'History lists the confirmation, the closed invoice, the credit, the released name and the email');
same(trim($staff->first_name.' '.$staff->last_name)?:'Staff',$departed[0]['by'],'The confirmation row names the staff member who confirmed');
expect(str_contains((string)$departed[2]['sub'],'$'.number_format($saved['credit_minor']/100,2)),'The Added to account credit row carries the saved credit amount');
// Our own nameservers are listed by name, as they were before the departure was confirmed.
$fresh=$d->fresh();$hosts=['ns1.site-dns.example.net','ns2.site-dns.example.net'];$p=$fresh->observation;
if(isset($p['sections']['nameservers'])){$p['sections']['nameservers']['facts']['nameservers']=$hosts;}else{$p['nameservers']['nameservers']=$hosts;}
$was=$fresh->only(['observation','renewal_policy']);$seed=static fn(array $values)=>$d->fresh()->forceFill($values)->saveQuietly();
$seed(['observation'=>$p,'renewal_policy'=>[...$fresh->renewal_policy,'departure'=>[...$fresh->renewal_policy['departure'],'dns_case'=>'other']]]);
$listsHosts=static fn()=>array_map(static fn($host)=>str_contains(Livewire\Livewire::actingAs($staff)->test(ViewDomain::class,['record'=>$d->id])->html(),$host),$hosts);
same([false,false],$listsHosts(),'Nameservers elsewhere stay unnamed');
$profile=Illuminate\Support\Facades\DB::transaction(fn()=>Paymenter\Extensions\Servers\Domains\Models\DnsTemplate::create(['name'=>'Site DNS','nameservers'=>$hosts,'enabled'=>true,'edited_by'=>$staff->id,'reason'=>'Synthetic site default']));
fixtureClearBusinessChoice(Paymenter\Extensions\Servers\Domains\Management\Records\SiteDnsDefault::KEY);fixtureBusinessChoice(Paymenter\Extensions\Servers\Domains\Management\Records\SiteDnsDefault::KEY,(string)$profile->id);
same([true,true],$listsHosts(),'Our own nameservers show by name');$seed($was);
// A dispute lost after the departure opens an account hold on the departed domain. Billing offers Release hold, which clears it.
require_once __DIR__.'/Support/money-receipt.php';
class_alias(MoneyReceiptGateway::class,'Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe');
App\Models\Gateway::create(['extension'=>'AeStripe','name'=>'Synthetic Stripe','type'=>'gateway','enabled'=>true]);
MoneyReceiptGateway::disputeObservation(['invoice_id'=>$op->invoice_id,'allocation_key'=>'stripe:dispute:synthetic_departed','state'=>'lost','amount_minor'=>100]);
$hold=hash('sha256','stripe:dispute:synthetic_departed');
$staff->role->update(['permissions'=>[...$staff->role->permissions,Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview::permission('release'),'admin.invoices.update']]);
$page=Livewire\Livewire::actingAs($staff->fresh())->test(ViewDomain::class,['record'=>$d->id])->assertSuccessful();
// The request page's Payment row links to the hold's anchor, so Release hold must be drawn there, not only registered.
$holdDom=new DOMDocument;@$holdDom->loadHTML('<?xml encoding="utf-8"?>'.$page->html());
$anchor=(new DOMXPath($holdDom))->query('//*[@id="'.\Paymenter\Extensions\Servers\Domains\Admin\Actions\AccountMoneyHoldActions::ANCHOR.'"]')->item(0);
expect($anchor!==null&&str_contains($holdDom->saveHTML($anchor),"mountAction('release_money_hold_".$hold."'"),'The departed page draws Release hold at the account hold anchor');
$page->callAction('release_money_hold_'.$hold)->assertHasNoActionErrors();
expect(!\Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney::ownerHeld((int)$d->user_id),'Release hold on a departed domain clears its account hold');
echo "A confirmed departure reads as transferred away on customer, list and staff pages, with its saved history.\n";
$nativeSuccessful=true;
