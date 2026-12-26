<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// The native fixture reaches all three callers: cached navigation, Filament's filter and the rendered detail page.
require __DIR__.'/native-app.php';
require __DIR__.'/Support/staff-panel.php';
require_once __DIR__.'/Support/fixture-checkpoint.php';
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\{Auth, Cache, DB};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\{ListDomains, ViewDomain};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions;
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;

Carbon::setTestNow('2026-11-02 18:00:00');
staffPanel(); [$released, , $unreleased]=staffData();
$viewer=staffUser([Staff::VIEW]); Auth::setUser($viewer);
$restore=nativeFixtureCheckpoint();
// Review alerts. Isolate them from the independent Orders-off staff task.
Paymenter\Extensions\Servers\Domains\Models\Account::query()->update(['processing_enabled'=>true]);
foreach ([$released, $unreleased] as $d) {
    $op=$d->operations()->sole();
    $policy=$op->policy;
    if ($d->id===$released->id) {
        $policy['staff_actions']=[['action'=>'release','phase'=>'completed','at'=>now()->toAtomString()]];
    }
    $op->update(['state'=>'queued','safe_code'=>null,'policy'=>$policy]);
    ObligationAlerts::record($d,'operation_review',now()->subMinute()->getTimestamp(),(int)$op->id);
}
Cache::flush();
$badge=DomainResource::getNavigationBadge();
$link=DomainResource::getNavigationBadgeUrl();
parse_str(parse_url($link,PHP_URL_QUERY),$parameters);
same(['alerts'=>['isActive'=>'1']],$parameters['filters']??null,'The badge link selects exactly the alert filter');
$page=Livewire::withQueryParams($parameters)->actingAs($viewer)->test(ListDomains::class);
same('Needs attention',$page->instance()->getTable()->getFilter('alerts')->getLabel(),'Staff can select the same Needs attention filter themselves');
expect(str_contains(DomainResource::getNavigationBadgeTooltip(),'open alert'),'Badge title explains the count');
$page->set('tableDeferredFilters',$page->get('tableFilters'))->call('applyTableFilters')->assertSuccessful();
$filtered=$page->instance()->getTableRecords()->pluck('id')->sort()->values()->all();
$cause=DomainDecisions::alertCause('operation_review');
$details=[];
foreach ([$released, $unreleased] as $d) {
    $html=Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$d->id])->assertSuccessful()->html();
    // The page names the request the alert points to, as in the approved domain mock.
    $details[]=str_contains(preg_replace('/\s+/',' ',html_entity_decode(strip_tags($html),ENT_QUOTES)),rtrim(str_replace('Check the request','Check request #'.$d->operations()->sole()->id,$cause),'.'));
}
$actual=[$badge,$filtered,$details];
same(['2',[$released->id,$unreleased->id],[false,true]],$actual,
    'A released review hides its old alert; the fixture with no native service still needs a domain check, and the unreleased alert stays visible: '.json_encode($actual));
// The read rule preserves the alert history, and the existing minute cache still avoids repeated count queries.
same(2,DB::table('domains_obligation_alerts')->whereNull('resolved_at')->count(),'Read paths retain both alert rows');
// Opening the list drops the cached count so the badge matches it (journeys-r2 item 2); the next menu read fills it again.
same('2',DomainResource::getNavigationBadge(),'The badge refills with the list count');
DB::connection()->flushQueryLog(); DB::connection()->enableQueryLog();
same('2',DomainResource::getNavigationBadge(),'Warm badge retains the visible count');
$domainReads=array_filter(DB::connection()->getQueryLog(),fn(array $q)=>str_contains($q['query'],'domains_'));
same([],$domainReads,'Warm badge performs no domain-data reads');
DB::connection()->disableQueryLog();
// An unreadable encrypted funding record keeps an ended request's alert live.
$op=$unreleased->operations()->sole();
MoneyFacts::forge($op,'unreadable');
$ended=clone $unreleased;$ended->status='cancelled';
same(false,ObligationAlerts::outdated((object)['code'=>'operation_review'],$op->fresh(),collect(),$ended),'Unreadable funding preserves the alert without breaking the page');
// An unreadable encrypted policy cannot prove a release, so the released request's alert shows again in the shared read.
$releasedOp=$released->operations()->sole();
same(false,ObligationAlerts::open([$released->id])->where('operation_id',$releasedOp->id)->exists(),'A readable release keeps the alert out of the shared read');
DB::table('domains_operations')->where('id',$releasedOp->id)->update(['policy'=>'unreadable policy']);
same(true,ObligationAlerts::open([$released->id])->where('operation_id',$releasedOp->id)->exists(),'Unreadable policy keeps the alert in the shared read');
same(false,ObligationAlerts::outdated((object)['code'=>'operation_review'],$releasedOp->fresh(),collect(),$released),'Unreadable policy keeps the alert on the detail page');
// Held renewal alerts on the same fixture.
$restore();
$held=[];$renewals=[];
foreach ([$released, $unreleased] as $d) {
    $held[$d->id]=(int)$d->operations()->sole()->id;
    $op=$d->operations()->sole()->replicate()->fill(['action'=>'renew','operation_key'=>'held-alert-'.$d->id,
        'base_expires_at'=>$d->provider_expires_at,'state'=>'queued','policy'=>[]]);
    $op->save(); $renewals[$d->id]=(int)$op->id;
    $policy=$op->policy;
    if ($d->id===$released->id) {
        $policy['staff_actions']=[['action'=>'release','phase'=>'completed','at'=>now()->toAtomString()]];
    }
    $op->update(['state'=>'queued','safe_code'=>null,'policy'=>$policy]);
    ObligationAlerts::record($d,'held_obligation',now()->subMinute()->getTimestamp(),(int)$op->id);
}
Cache::flush();
$badge=DomainResource::getNavigationBadge();
$page=Livewire::actingAs($viewer)->test(ListDomains::class)->filterTable('alerts',true);
$page->set('tableDeferredFilters',$page->get('tableFilters'))->call('applyTableFilters')->assertSuccessful();
$filtered=$page->instance()->getTableRecords()->pluck('id')->sort()->values()->all();
$cause=DomainDecisions::alertCause('held_obligation');
// One Check request #N link at a time (#405): the head names one held request, the Auto-renew row names the held renewal, and History has it as not sent.
$details=[];
foreach ([$released, $unreleased] as $d) {
    $html=Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$d->id])->assertSuccessful()->html();
    $text=preg_replace('/\s+/',' ',html_entity_decode(strip_tags($html),ENT_QUOTES)); preg_match_all('/>\s*Check request #(\d+)\s*</',$html,$links);
    $links=array_map('intval',$links[1]); $named=str_contains(domainPage($html)['auto_renew']['text'],'#'.$renewals[$d->id].' ');
    $told=array_column(array_filter(domainHistory($d,kind:'renew'),static fn(array $e):bool=>$e['request']===$renewals[$d->id]),'outcome');
    $details[]=$d->id===$released->id
        ?['held alert'=>str_contains($text,$cause)||$named||in_array($renewals[$d->id],$links,true)]
        :['links'=>$links,'held renewal named'=>$named,'history'=>$told];
}
$actual=[$badge,$filtered,$details];
same(['2',[$released->id,$unreleased->id],[['held alert'=>false],['links'=>[$held[$unreleased->id]],'held renewal named'=>true,'history'=>['held']]]],$actual,
    'A released renewal alert disappears; both domains still need staff for their held transfers, the unreleased renewal is named beside one held-request link: '.json_encode($actual));
// The read rule preserves the alert history.
same(2,DB::table('domains_obligation_alerts')->whereNull('resolved_at')->count(),'Read paths retain both alert rows');
// Opening the list clears the menu cache; the first badge read after the page must fill it again. The review scenario checks the warm read.
DB::connection()->flushQueryLog(); DB::connection()->enableQueryLog();
same('2',DomainResource::getNavigationBadge(),'The badge refills with the list count');
$coldReads=array_filter(DB::connection()->getQueryLog(),fn(array $q)=>str_contains($q['query'],'domains_'));
expect($coldReads!==[],'Opening the list invalidates the previous badge count');
DB::connection()->disableQueryLog();
Carbon::setTestNow();
$nativeSuccessful=true; echo "Open review and held alerts agree across navigation, filter and detail.\n";
