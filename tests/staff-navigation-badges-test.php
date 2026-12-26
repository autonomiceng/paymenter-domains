<?php
// Menu counts: held transfers are counted, and staff without access see no count. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/staff-panel.php';
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Carbon;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\{DomainResource, OperationResource};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainQueries;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
staffPanel(); [$held, $done, $long]=staffData(); Auth::setUser(staffUser([Staff::VIEW]));
Carbon::setTestNow('2026-11-02 18:00:00');
$badges=fn()=>[DomainResource::getNavigationBadge(), OperationResource::getNavigationBadge()];

// the two held transfers need staff without saved alert rows.
same(['2','2'],$badges(),'Two held transfers count as requests and domains needing attention');
same((string)DomainQueries::openAlertCount(Domain::query()),DomainResource::getNavigationBadge(),'staff.attention-count: See in the menu how many domains need staff.');
// Without staff access there is no count to read.
Auth::setUser(staffUser([]));
same([null,null],$badges(),'No count without access');
Carbon::setTestNow();
$nativeSuccessful=true;echo "Menu counts show only to staff with access.\n";
