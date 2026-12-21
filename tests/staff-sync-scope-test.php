<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// Sync prices covers the whole account, including the retained retry after a failed read.
require __DIR__.'/native-app.php';require __DIR__.'/Support/staff-tlds.php';require __DIR__.'/Support/offer-commerce.php';
use Illuminate\Support\Facades\Auth;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\WhatYouSell;
use Paymenter\Extensions\Servers\Domains\Admin\Actions\SettingsActions;
use Paymenter\Extensions\Servers\Domains\Catalogue\{CatalogueActivation,OfferState,StaffCatalogue,StaffCommands};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;
extract(offerCommerceFixture());tldPanel();pinStaffClock($now);$t=$tlds[0];$server=(int)$t->server_id;
config(['domains.enom_identity.environment'=>'test','domains.enom_catalogue.enabled'=>true]);
Auth::setUser(staffUser([Staff::VIEW,Staff::POLICY,Review::permission('import')]));
$page=SettingsActions::syncAll($server,tld:(string)$t->tld);
same('Sync prices for every TLD on this account?',$page->getModalHeading(),'The TLD page names the scope in the question');
same('Gets current costs from the registrar for every TLD this account sells, not only .'.$t->tld.'. It runs in the background.',$page->getModalDescription(),'It says the sync is not only this TLD');
same('Sync prices',SettingsActions::syncAll($server)->getModalHeading(),'The account-wide button keeps its heading');
$livewire=new class {public array $mountedActions=['sync'];};
Illuminate\Support\Facades\DB::statement("CREATE TRIGGER reject_sync BEFORE UPDATE OF offer_work ON domains_accounts BEGIN SELECT RAISE(ABORT, 'synthetic sync refusal'); END");
try {
    foreach([(string)$t->tld,null] as $scope){
        $key=Review::ticket((int)Auth::id(),$server,null,'import',Review::stamp($server,null));
        fixtureNotifications();$livewire->mountedActions=['sync'];
        (SettingsActions::syncAll($server,tld:$scope)->getActionFunction())(['review_key'=>$key],$livewire);
        $notifications=fixtureNotifications();same(1,count($notifications),'A routed refusal emits one notice');$notice=reset($notifications);
        same(["Couldn't sync prices",'danger'],[$notice['title'],$notice['status']],'A routed refusal emits danger without success');
        same('Check this page, then try again. If it fails again, open System checks on the registrar account.',$notice['body'],'A routed sync refusal uses safe staff guidance');
        $history=Review::historyRows(App\Models\Server::findOrFail($server));$last=end($history);
        same(['Sync TLD prices','completed'],[$last['action'],$last['phase']],'The review completed before the account checkpoint refused sync');
        same([],$livewire->mountedActions,'A routed refusal clears mounted actions');
    }
} finally {Illuminate\Support\Facades\DB::statement('DROP TRIGGER reject_sync');}
$account=Illuminate\Support\Facades\DB::table('domains_accounts')->where('server_id',$server);
$at=app(Clock::class)->now()->getTimestamp();
foreach([600=>'warning',0=>'success'] as $delay=>$status){
    $work=OfferState::json(['catalogue_generation'=>CatalogueActivation::generation(),'feed_due'=>$at+$delay,'tries'=>1]);
    $account->update(['offer_work'=>$work,'offer_feed_failure'=>'read_failed','offer_feed_failed_at'=>$at-60]);
    $list=new WhatYouSell;$list->account=$server;$list->reviewStamp=StaffCommands::stamp($server);
    fixtureNotifications();$list->syncNow();
    same([$status],array_column(fixtureNotifications(),'status'),'The account list distinguishes scheduled retries from due work');
    $key=Review::ticket((int)Auth::id(),$server,null,'import',Review::stamp($server,null));
    ($page->getActionFunction())(['review_key'=>$key],$livewire);
    same([$status],array_column(fixtureNotifications(),'status'),'The TLD action reports the same retry state');
    same($at+$delay,StaffCatalogue::routed()->progress($server)['due_at'],'Manual sync preserves the existing retry time');
}
$nativeSuccessful=true;echo "Staff sync scope passed\n";
