<?php
// Enom 444f31c owner view parity; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/owned-page-controller.php';
use Paymenter\Extensions\Servers\Domains\Models\Domain;
$maxSld=(str_repeat('a',51).'-placeholder');
$other=commerceUser(); $snapshots=[];
foreach ([0,1] as $i) {
    $name=$i?'other-placeholder.com':$maxSld.'.com';
    $op=$newTransfer(placeholderComFixtureName($name),$i,false,false);$d=$op->domain; storefrontViews();
    $dto=$owners->present($d);$snapshots[]=$dto;
    $unavailable=(new \Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains($clock,new \Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerPorts))->present($d);
    same([],$unavailable->management,'Unavailable capability port grants no management form');expect(!isset($unavailable->actions['setup']),'Unavailable capability port offers no setup form');
    same(['Unpaid','prog','Invoice not paid'],[$dto->status,$dto->tone,$dto->statusReason],'Native unpaid transfer is explicit');
    same(null,$dto->transfer['deadline'],'Unpaid order has no invented UTC cutoff');
    expect($dto->transfer['open'],'Unsent unpaid transfer accepts code');
    same([],$dto->management,'Pending transfers have focused setup, without management forms');
    foreach(['dns','ds','glue','auth_code_display'] as $unsupported){expect(!isset($dto->management[$unsupported]),'Advanced/display forms absent');}
    $serialized=strtolower(json_encode($dto));
    foreach(['fingerprint','server_id','provider_order','profile_id','wholesale','syntheticonly']as$secret){expect(!str_contains($serialized,$secret),'Safe owner DTO: '.$secret);}
    foreach(['show','setup','code']as$page){
        if ($page==='setup' && !$i) { try { $controller->setup($request($user),$d->id); expect(false,'No empty transfer setup step'); } catch (Symfony\Component\HttpKernel\Exception\HttpException $e) { same(404,$e->getStatusCode(),'No-op setup has no page'); } }
        else { $html=$controller->$page($request($user),$d->id)->render();expect(str_contains($html,$d->domain),'Native controller real Blade page '.$page); same(0,storefrontDom($html)->query('//*[contains(@class,"domains-testbar")]')->length,'No owned page has a test banner; the Test tag marks it: '.$page); same(0,storefrontDom($html)->query('//span[contains(@class,"domains-demo-tag--test")]')->length,'Every account here is Test, so the store says Test once and the domain has no tag of its own: '.$page); }
        foreach([$d->id,999999]as$id){try{$controller->$page($request($other),$id);expect(false,'Foreign and missing locator refused');}catch(Illuminate\Database\Eloquent\ModelNotFoundException){}}
    }
    $d->update(['status'=>'active']); $d->service->update(['status'=>'active']); $active=$owners->present($d->fresh());
    // Read-only DNS guidance may remain visible; an unresolved acquisition must offer no actions.
    same([],array_filter($active->management,static fn(array $section):bool=>!empty($section['actions'])),'An unresolved acquisition offers no management form'); expect($active->changesUnavailable,'Unavailable changes get a neutral notice');
    $d->update(['status'=>'transfer_pending']);
    $d->update(['observation'=>['corrections'=>[['section'=>'contacts','state'=>'readback_confirmed_awaiting_review','profile_id'=>'PRIVATE','operation_key'=>$op->operation_key],['section'=>'nameservers','state'=>'closed']]]]);
    $html=$controller->show($request($user),$d->id)->render();
    same([['label'=>'Contacts','state'=>'Under review','date'=>$op->fresh()->updated_at->toIso8601String()],['label'=>'Nameservers','state'=>'Under review','date'=>null]],$owners->present($d->fresh())->progress,'Correction readback never closes original');expect(str_contains($html,'Under review')&&!str_contains($html,'Completed'),'Correction rows render open');expect(!str_contains($html,'PRIVATE'),'No correction evidence leakage');
    // A paid registration still running may differ on nameservers; that is not a change the customer made.
    Illuminate\Support\Facades\DB::table('domains_operations')->where('id',$op->id)->update(['action'=>'register']);
    $running=$d->fresh();$running->observation=['corrections'=>[['section'=>'nameservers','state'=>'unresolved','original_key'=>$op->operation_key]]];
    same([],$owners->present($running)->progress,'A running registration adds no nameserver change to History');
    Illuminate\Support\Facades\DB::table('domains_operations')->where('id',$op->id)->update(['action'=>'transfer']);
    $op->update(['state'=>'held','safe_code'=>'contact_details_required']);
    expect(str_contains($controller->setup($request($user),$d->id)->render(),'Save details and continue'),'Held contact recovery affordance');
    same(1,storefrontDom($controller->setup($request($user),$d->id)->render())->query('//input[@name="contact[address1]"]')->length,'Inline recovery includes the shared address field');
    \Paymenter\Extensions\Servers\Domains\Registration\Checkout\ContactSetup::recoveryWrite(fn()=>$op->update(['safe_code'=>'registry_details_unsupported']));
    expect(!$owners->present($d->fresh())->transfer['open'],'Unsupported held input remains closed');expect(!isset($owners->present($d->fresh())->actions['setup']),'Unsupported hold offers no impossible setup');
    \Paymenter\Extensions\Servers\Domains\Registration\Checkout\ContactSetup::recoveryWrite(fn()=>$op->update(['state'=>'pending','safe_code'=>'transfer_pending']));
    $html=$controller->code($request($user),$d->id)->render();expect(str_contains($html,'Your current registrar may email the domain owner'),'Sent pending transfer is not called a hold');
    expect(!str_contains($html,'Your transfer is on hold.'),'Healthy pending transfer never receives support hold text');
    $op->update(['state'=>'uncertain']);$html=$controller->code($request($user),$d->id)->render();expect(str_contains($html,'You don’t need to do anything.'),'Unknown outcome has no replay affordance');

}
$index=$controller->index($request($user))->render();same(2,storefrontDom($index)->query('//tbody/tr')->length,'Only current native and ledger owner records');
expect(str_contains($index,'data-domains-tone="warn"'),'D3 real summary index actionable status tone');
$r=$request($user);$r->query->add(['q'=>'other','sort'=>'-name','status'=>'under_review']);$page=$controller->index($r);
same(1,$page->getData()['domains']->total(),'Owner search retains the native/ledger predicate, and an old status link opens Current');same(1,$page->getData()['filterCounts'][''],'Current counts only matching owned names');
$r->query->set('q','%');$r->query->set('status','cancelled');same(0,$controller->index($r)->getData()['domains']->total(),'Search wildcard is literal');$clear=route('domains.domains.index',['status'=>'inactive','sort'=>'-name']);
same(1,storefrontDom($controller->index($r)->render())->query('//*[@data-piece="list-empty"]//a[@href="'.$clear.'"]')->length,'Clearing search keeps the selected tab and sort');
same(0,storefrontDom($controller->index($request($other))->render())->query('//tbody/tr')->length,'Cross-owner index empty');
// Only visible owned rows determine the index mix, independently of public seller selection.
foreach ([[$tlds[0]->server_id], []] as $testServers) {
    Illuminate\Support\Facades\DB::table('domains_accounts')->update(['environment'=>'live']);
    Illuminate\Support\Facades\DB::table('domains_accounts')->whereIn('server_id',$testServers)->update(['environment'=>'test']);
    $mixed=$controller->index($request($user))->render();
    // Each test registration carries its own Test tag; the list has no page banner.
    same(count($testServers),storefrontDom($mixed)->query('//tbody/tr/td/span[contains(@class,"domains-demo-tag--test")]')->length,'Owned domain list tags test registrations: '.count($testServers));
    same(0,storefrontDom($mixed)->query('//*[@class="domains-testbar"]')->length,'Owned domain list has no test notice: '.count($testServers));
}
Illuminate\Support\Facades\DB::table('domains_accounts')->update(['environment'=>'test']);
$d=Domain::firstOrFail();Illuminate\Support\Facades\DB::table('services')->where('id',$d->service_id)->update(['user_id'=>$other->id]);
try{$owners->owned($user,$d->id);expect(false,'Native ownership drift refused');}catch(Illuminate\Database\Eloquent\ModelNotFoundException){}
$store=activeFixtureStorefront($offers, $native,$bindings,
    new \Paymenter\Extensions\Servers\Domains\Registration\Checkout\CheckoutEligibility($bindings,$clock,new Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck($rdap)),$clock);
$entry=new Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedTransferController($store);
$r=$request($user);$r->query->set('name',placeholderComFixtureName($maxSld.'.com'));$before=count($state->calls);$data=$entry->show($r)->getData();
same(placeholderComFixtureName($maxSld.'.com'),$data['results'][0]['domain'],'Dedicated transfer entry preserves the exact canonical name');
$html=$entry->show($r)->render();expect(str_contains($html,'Before you start')&&str_contains($html,'data-domains-results'),'Transfer entry uses approved source guidance and existing checked result flow');
same($before,count($state->calls),'Transfer entry GET has no provider I/O');expect(!str_contains($html,'name="action"'),'Unchecked transfer entry has no order form');
$r->query->set('name','sub.example.com');expect($entry->show($r)->getData()['error']!==null,'Transfer entry rejects unoffered/subdomain endings');
$r->query->set('name',['bad']);same([],$entry->show($r)->getData()['results'],'Malformed transfer name creates no intent');
// A visible transfer entry must give a support path without creating a search or purchase when sales are off.
DB::table('domains_sales_policies')->update(['transfer_enabled'=>false]);
Illuminate\Support\Facades\Cache::flush();
config(['settings.tickets_disabled'=>false]);
$r->query->set('name','transfer-placeholder.com');$before=count($state->calls);
$closed=storefrontDom($entry->show($r)->render());
same(1,$closed->query('//a[@href="'.route('tickets.create').'"]')->length,'Closed transfers give an open-ticket path');
same(0,$closed->query('//form[@role="search"] | //input[@name="action"] | //*[@data-domains-results]')->length,'Closed transfers have no search, results or checkout');
same($before,count($state->calls),'Closed transfer entry performs no provider I/O');
DB::table('domains_sales_policies')->update(['transfer_enabled'=>true]);
Illuminate\Support\Facades\Cache::flush();
$unchecked=$newTransfer(placeholderComFixtureName('owner-unchecked-placeholder.com'));$makeTransfer();$state->rdapUnknown=true;$sealed=$engine->execute($unchecked->id);$state->rdapUnknown=false;
same(true,$sealed->acquisitionAttempt()->transferAdmission()['rdap_unchecked'],'Real sealed attempt retains unchecked provenance');
$dto=$owners->present($sealed->domain);expect($dto->transfer['unchecked']&&!$dto->transfer['open'],'Sealed provenance survives the closed editor');
storefrontViews();$calls=$state->calls;$html=$controller->code($request($user),$sealed->domain_id)->render();
expect(str_contains($html,'<dt>Expires</dt><dd>Shows when the transfer finishes</dd>'),'Real presenter-to-Blade preserves unchecked provenance: Expires says when it shows');
same(0,storefrontDom($html)->query('//input[@name="transfer_code"]')->length,'Provenance grants no code editor');same($calls,$state->calls,'Rendering provenance performs no I/O');
foreach(['show','setup','code','index']as$route){$r=Illuminate\Support\Facades\Route::getRoutes()->getByName('domains.domains.'.$route);expect(in_array('auth',$r->gatherMiddleware(),true)&&in_array('web',$r->gatherMiddleware(),true),'Dormant routes have native auth/session boundary');}
$transferRoute=Illuminate\Support\Facades\Route::getRoutes()->getByName('domains.domains.transfer');
expect(in_array('web',$transferRoute->gatherMiddleware(),true),'Public transfer landing keeps the native session boundary');
// The label/tone matrix and list ordering need the same booted owner pages, so they run here instead of booting their own.
require __DIR__.'/Support/owned-tone-cases.php';
require __DIR__.'/Support/owned-list-sorts.php';
$nativeSuccessful=true;echo "Owned DTO, native controllers, real Blade, held/correction/capability, ownership, tone and sort checks passed.\n";
