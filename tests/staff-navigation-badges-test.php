<?php
// Menu counts: each one is the page's own "needs a person" filter, and zero shows nothing. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/stored-waits.php';
require __DIR__.'/native-app.php';
require __DIR__.'/Support/staff-panel.php';
use Illuminate\Support\Facades\{Auth, DB, Log};
use Illuminate\Support\Carbon;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\{DomainResource, OperationResource};
use Paymenter\Extensions\Servers\Domains\Admin\Support\Staff;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Services\ObligationAlerts;
staffPanel(); [$held, $done, $long]=staffData(); Auth::setUser(staffUser([Staff::VIEW]));
Carbon::setTestNow('2026-11-02 18:00:00');
$advance=fn()=>Carbon::setTestNow(now()->addSeconds(61));
$badges=fn()=>[DomainResource::getNavigationBadge(), OperationResource::getNavigationBadge()];
$op=fn($domain)=>Operation::where('domain_id',$domain->id);

// the two held transfers need staff without saved alert rows.
same(['2','2'],$badges(),'Two held transfers count as requests and domains needing attention');
same(['warning','warning'],[DomainResource::getNavigationBadgeColor(),OperationResource::getNavigationBadgeColor()],'Both counts ask a person to act');
$op($long)->update(['state'=>'uncertain']);$advance();
same('2',OperationResource::getNavigationBadge(),'Under review counts too');
// Awaiting payment waits on the customer, and a request left behind by an older registration is not on the list.
$op($long)->update(StoredWait::seed('payment'));$op($held)->update(['authority_generation'=>2]);
same('2',OperationResource::getNavigationBadge(),'Changed requests wait for the minute cache');
$advance();
same(null,OperationResource::getNavigationBadge(),'Nothing to act on: no count');

// The retained cancelled order on $long still needs staff without an alert row.
// Two alerts on $done add one domain to that existing attention count.
ObligationAlerts::record($done,'unknown_expiry',time());ObligationAlerts::record($done,'missing_obligation',time());
$advance();
same('2',DomainResource::getNavigationBadge(),'The alerted domain and the cancelled order each need staff');
same(null,OperationResource::getNavigationBadge(),'Quiet requests are cached too');
DB::table('domains_obligation_alerts')->where('domain_id',$done->id)->update(['resolved_at'=>time()]);
same('2',DomainResource::getNavigationBadge(),'Resolved alerts wait for the minute cache');
$advance();
same('1',DomainResource::getNavigationBadge(),'Resolved alerts leave the cancelled order in the count');

// Install keys do not reuse another site's warm count.
$op($held)->update(['authority_generation'=>1]);
config(['app.url'=>'http://another-install.invalid']);
same('1',OperationResource::getNavigationBadge(),'Each install has its own cache key');
// Without staff access there is no count to read.
Auth::setUser(staffUser([]));
same([null,null],$badges(),'No count without access');
// A broken count is omitted, logged once and cannot break the sidebar.
Auth::setUser(staffUser([Staff::VIEW]));$advance();Log::spy();
DB::connection()->beforeExecuting(function($sql):void {
    if(str_contains($sql,'domains_obligation_alerts')){throw new \RuntimeException('Synthetic count failure');}
});
same(null,DomainResource::getNavigationBadge(),'A failed count is hidden');
same(null,DomainResource::getNavigationBadge(),'A repeat failed count is hidden');
Log::shouldHaveReceived('warning')->once();
Carbon::setTestNow();
// Counts cap visually without changing the actionable query or permission checks.
same('99+', \Paymenter\Extensions\Servers\Domains\Admin\Support\NavigationCount::read('cap-fixture',fn()=>124),'Large count is capped');
same(null, \Paymenter\Extensions\Servers\Domains\Admin\Support\NavigationCount::read('zero-fixture',fn()=>0),'Zero has no count');
$nativeSuccessful=true;echo "Menu counts match their page filters.\n";
