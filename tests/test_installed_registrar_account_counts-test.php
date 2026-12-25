<?php
// The registrar account page: each count links to a list showing exactly those rows, and amber means staff act; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/stored-waits.php';
require __DIR__.'/native-app.php';require __DIR__.'/Support/staff-tlds.php';
use Illuminate\Support\Facades\{Auth,Cache};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ListDomains;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ListOperations;
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\RegistrarFacts;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions;
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain,Operation};
extract(commerceFixture(true));tldPanel();Carbon\Carbon::setTestNow($now);$server=(int)$tlds[0]->server_id;
$staff=staffUser([Staff::VIEW,Staff::POLICY]);Auth::setUser($staff);
$account=Account::where('server_id',$server)->sole();
$bind=['server_id'=>$server,'registrar_key'=>$account->registrar_key,'account_fingerprint'=>$account->account_fingerprint];
// One domain per request, so every request is bound to its own domain as the Registrar requests list requires.
$request=static function(string $name,string $action,string|array $state,array $extra=[])use($bind):Operation {
    static $n=0;$n++;
    $d=Domain::create([...$bind,'domain'=>$name.'.com','sld'=>$name,'tld'=>'com','user_id'=>900+$n,'service_id'=>900+$n,'status'=>'registration_pending']);
    return Operation::create([...$bind,'domain_id'=>$d->id,'service_id'=>$d->service_id,'authority_generation'=>$d->authority_generation,
        'operation_key'=>'counts-'.$n,'action'=>$action,...(is_array($state)?$state:['state'=>$state]),'payload'=>[],'policy'=>[],'cost'=>[],...MoneyFacts::blank(),...$extra]);
};
$unconfirmed=$request('counts-paid-unconfirmed','register','uncertain',['funding_basis'=>'paid_invoice']);
$request('counts-held-renewal','renew','held',['safe_code'=>'renewal_definitely_unsent']);
$request('counts-unconfirmed-change','update_nameservers','uncertain');
$heldOrder=$request('counts-held-order','register','held');
$request('counts-unpaid','renew',StoredWait::seed('payment'));
$pendingDone=$request('counts-done','transfer','succeeded');
// A request whose domain moved to another service is not listed, so it is not counted either.
$moved=$request('counts-moved','renew','queued');Domain::whereKey($moved->domain_id)->update(['service_id'=>999]);

$html=Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$server])->assertSuccessful()->html();
// The rows a page link opens: the real list with the link's own filters.
$listed=static function(string $href,string $list)use($staff):int {
    parse_str((string)parse_url(html_entity_decode($href),PHP_URL_QUERY),$query);
    return Livewire::actingAs($staff)->withQueryParams($query)->test($list)->assertSuccessful()->instance()->getTableRecords()->total();
};
// The switch row, found by its anchor, links its count of open requests to exactly those rows of the list.
$open=Dom\HTMLDocument::createFromString($html,LIBXML_NOERROR)->querySelector('#switch-orders a[href]');
expect(preg_match('/^\s*5\b/',(string)$open?->textContent)===1,'Open requests count the listed open rows: '.$open?->textContent);
same(5,$listed((string)$open?->getAttribute('href'),ListOperations::class),'The count opens exactly the open requests');
// Ticking only On hold on the list shows only the held order, not every other request.
same(1,$listed(RegistrarFacts::requestsUrl($server,['on_hold']),ListOperations::class),'On hold alone lists only held requests');

// Domain alerts: the count, the Open alerts filter and the rows use one rule.
$alerted=static function(string $name,string $status,string $state,string $action='update_nameservers')use($bind):Domain {
    static $m=0;$m++;
    $d=Domain::create([...$bind,'domain'=>$name.'.com','sld'=>$name,'tld'=>'com','user_id'=>950+$m,'service_id'=>950+$m,'status'=>$status]);
    $op=Operation::create([...$bind,'domain_id'=>$d->id,'service_id'=>$d->service_id,'authority_generation'=>$d->authority_generation,
        'operation_key'=>'alerts-'.$m,'action'=>$action,'state'=>$state,'payload'=>[],'policy'=>[],'cost'=>[],...MoneyFacts::blank()]);
    ObligationAlerts::record($d,'operation_review',now()->subMinute()->getTimestamp(),(int)$op->id);
    return $d;
};
$live=$alerted('alerts-live','active','queued');
$doneAlert=$alerted('alerts-done','active','succeeded');      // Its review is outdated, but its missing expiry still needs staff.
$alerted('alerts-cancelled','cancelled','queued'); // The row reads Cancelled and shows no alert.
$held=$alerted('alerts-held','registration_pending','held','register'); // The row's step is the hold; it still waits on staff.
Cache::flush();
// The account page's System checks row: its count and its View domains link.
$alerts=\Paymenter\Extensions\Servers\Domains\Staff\Settings\AccountChecklist::alerts($account);
// include visible staff tasks without a saved alert, including missing expiry.
$expected=[$unconfirmed->domain_id,$heldOrder->domain_id,$pendingDone->domain_id,$live->id,$doneAlert->id,$held->id];
same('6',$alerts['value'],'The count includes all six domains whose visible note needs staff');
parse_str((string)parse_url((string)$alerts['buttons'][0]->getUrl(),PHP_URL_QUERY),$query);
$records=Livewire::actingAs($staff)->withQueryParams($query)->test(ListDomains::class)->assertSuccessful()->instance()->getTableRecords();
same($expected,collect($records->items())->pluck('id')->sort()->values()->all(),'View domains opens exactly the domains needing staff');
expect(DomainDecisions::status($live)['alert']!==null&&DomainDecisions::status($held)['act'],'Each listed row asks staff to act');
same('6',(string)DomainResource::getNavigationBadge(),'The menu badge counts the same rows');
echo "Registrar account counts and links agree.\n";$nativeSuccessful=true;
