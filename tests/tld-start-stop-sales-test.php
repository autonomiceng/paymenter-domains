<?php
// Native page regression: the TLD page head starts and stops sales itself.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';require __DIR__.'/Support/staff-tlds.php';
use Illuminate\Support\Facades\Auth;
use Filament\Notifications\Notification;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\TldResource\Pages\ViewTld;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Catalogue\{CallerPorts,Context,Edit,Facts,FactsObserved,Intent,Query,StaffCatalogue,StaffCommands};
use Paymenter\Extensions\Servers\Domains\Contracts\Reads;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\StaffNeeds;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\{RegistrarFacts,StaffSettingsReview,StaffSettingsWrites};
use Paymenter\Extensions\Servers\Domains\Presentation\State;
extract(commerceFixture(true));staffSalesFixture();tldPanel();pinStaffClock($now);$ports=CallerPorts::routed();
app()->instance(StaffSettingsWrites::class,new StaffSettingsWrites($bindings));
$t=$tlds[0];$binding=AccountBindings::binding(Account::where('server_id',$t->server_id)->sole());
$actor=staffUser(array_keys(Staff::permissions()));Auth::setUser($actor);
$offer=static fn(string $action)=>$ports->readOffers(new Query($binding,['com'],$action),Context::Staff)[0];
// Independent synthetic registrar terms, as the registrar would report them.
$ports->apply(new FactsObserved($binding,'com',new Facts(['register'=>[1,3],'renew'=>[1],'transfer'=>[1]],[],true,false,false,'synthetic',$now,$now->modify('+1 day'))),$offer('register')->revision);
$ports->apply(Edit::override($binding,'com',new Intent(sell:false,stops:['register','renew','transfer'])),$offer('register')->revision);
// A daily limit this small leaves customers' searches no calls. That needs staff only while a search can reach the account.
$account=Account::where('server_id',$binding->serverId)->sole();Illuminate\Support\Facades\DB::table('domains_accounts')->where('id',$account->id)->update(['call_limits'=>json_encode(['day'=>2,'minute'=>1000])]);
$paused=static function():array{nextRequest();return array_column(array_filter(Reads::needsStaff(),static fn(array $row):bool=>$row['code']===StaffNeeds::SEARCH_PAUSED),'server');};
// The account page says so in the same cases, and only then offers to raise the limit.
$row=static fn():?State=>RegistrarFacts::calls($account->fresh())['state'];
$head=static fn($page)=>trim(preg_replace('/\s+/',' ',strip_tags($page->instance()->getSubheading()->toHtml())));
$said=static fn($page)=>trim(preg_replace('/\s+/',' ',html_entity_decode(strip_tags(preg_replace('~<(script|style)\b.*?</\1>~si','',$page->html())),ENT_QUOTES)));
// Stopped: Start selling is offered, and its confirm names the prices going on sale.
$page=Livewire::actingAs($actor)->test(ViewTld::class,['record'=>$t->id])->assertActionVisible('start_selling')->assertActionHidden('stop_selling');
expect(str_contains($head($page),'Not for sale')&&str_contains($said($page),'Stopped by staff'),'The page says the state, with its reason');
same([],$paused(),'Nothing on sale leaves no search to pause');same(null,$row(),'The account row has no paused search either');
$page->mountAction('start_selling');
expect(str_contains((string)$page->instance()->getMountedAction()->getModalDescription(),'Register'),'The confirm lists the prices that go on sale');
// A legacy full stop keeps its separate transfer stop, and the notice names the staff step that allows transfers.
$page->callMountedAction()->assertHasNoActionErrors()->assertActionHidden('start_selling')
    ->assertNotified(Notification::make()->success()->title('Change recorded')->body('Transfers stay off. Allow them in More → Change registrar.'));
same(true,$offer('register')->available,'Start selling makes registrations purchasable: '.$offer('register')->reason);
same(['transfer'],json_decode($t->fresh()->catalogue_intent,true)['stops'],'Start selling keeps the separate transfer stop');
same(false,$offer('transfer')->available,'Transfers stay closed after Start selling');
same([$binding->serverId],$paused(),'Once it sells, paused search needs staff');same(State::SearchPaused,$row(),'The account row says so too');
$server=(new \App\Models\Server)->getTable();
foreach([[$server,'enabled',$binding->serverId],['domains_accounts','sales_enabled',$account->id],['domains_accounts','processing_enabled',$account->id]] as [$table,$switch,$id]){
    Illuminate\Support\Facades\DB::table($table)->where('id',$id)->update([$switch=>false]);same([],$paused(),"No search to pause without $table.$switch");same(null,$row(),"The row agrees without $table.$switch");
    Illuminate\Support\Facades\DB::table($table)->where('id',$id)->update([$switch=>true]);
}
same([$binding->serverId],$paused(),'It returns with them');
// For sale: no Start selling; Stop selling ends new orders and keeps renewals.
$page->assertActionVisible('stop_selling');
expect(str_starts_with($head($page),'For sale'),'The head shows the new sale state before the terms');
$page->mountAction('stop_selling')->callMountedAction()->assertHasNoActionErrors()->assertNotified('Change recorded');
$catalogue=StaffCatalogue::routed();$current=$t->fresh();
same([false,true,false],array_map(fn($key)=>$catalogue->setting($current,$key),['register','renew','transfer']),'sale.stop: Stop selling keeps renewals');
same(false,$offer('register')->available,'Stop selling ends registrations');
same([],$paused(),'Stopping the last ending ends the paused search');
// A term saved while sales are paused keeps the pause, and renewals stay on.
$review=new StaffSettingsReview($actor->id,$binding->serverId,null,'acceptance',StaffSettingsReview::ticket($actor->id,$binding->serverId,null,'acceptance',StaffCommands::stamp($binding->serverId)),'');
same([],app(StaffSettingsWrites::class)->run($review,['sell'=>['terms'=>['com'=>['longest'=>3]]]])['failures']??[],'The paused term save is accepted');
$intent=json_decode($t->fresh()->catalogue_intent,true);
same([3,true],[$intent['longest']??null,$intent['salesPaused']??null],'The saved term is kept and sales stay paused');
same([false,true],[$offer('register')->available,$offer('renew')->available],'Registrations stay off and renewals stay on after the term save');
$page->assertActionVisible('start_selling')->assertActionHidden('stop_selling');
$reset=static function(array $intent,bool $sellerTransfers,int $defaultLongest=1)use($t,$binding,$ports,$offer):void{
    $a=Account::where('server_id',$binding->serverId)->sole();$defaults=Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::decode($a->catalogue_defaults);$defaults['defaultLongest']=$defaultLongest;
    Illuminate\Support\Facades\DB::table('domains_accounts')->where('id',$a->id)->update(['catalogue_defaults'=>json_encode($defaults)]);
    Illuminate\Support\Facades\DB::table('domains_tlds')->where('id',$t->id)->update(['catalogue_intent'=>json_encode($intent),'catalogue_published_revision'=>null]);
    Illuminate\Support\Facades\DB::table('domains_sales_policies')->where('tld','com')->update(['transfer_enabled'=>$sellerTransfers]);
    $ports->apply(Edit::republish($binding,'com'),$offer('register')->revision);
};
$reset(['sell'=>false],false);
// Staff who can't change the registrar are told who can allow transfers.
$ports->apply(Edit::override($binding,'com',new Intent(sell:false,stops:['register','renew','transfer'])),$offer('register')->revision);
$starter=staffUser(array_values(array_diff(array_keys(Staff::permissions()),[StaffSettingsReview::permission('seller')])));
Livewire::actingAs($starter)->test(ViewTld::class,['record'=>$t->id])->mountAction('start_selling')->callMountedAction()->assertHasNoActionErrors()
    ->assertNotified(Notification::make()->success()->title('Change recorded')->body('Transfers stay off. Ask staff who can change the registrar.'));
same(['transfer'],json_decode($t->fresh()->catalogue_intent,true)['stops'],'The transfer stop stays for staff without registrar access');
$reset(['sell'=>false],false);
// Visibility and dispatch both use the current native staff grant.
$viewer=staffUser([Staff::VIEW]);
Livewire::actingAs($viewer)->test(ViewTld::class,['record'=>$t->id])->assertActionHidden('start_selling')->assertActionHidden('stop_selling');
$page=Livewire::actingAs($actor)->test(ViewTld::class,['record'=>$t->id])->mountAction('start_selling');
$before=$t->fresh()->catalogue_intent;
$actor->role->update(['permissions'=>[Staff::VIEW]]);$actor->unsetRelation('role');Auth::setUser($actor);
$page->callMountedAction();
same($before,$t->fresh()->catalogue_intent,'Revoking the grant after mount refuses the native dispatch');
Livewire::actingAs($actor)->test(ViewTld::class,['record'=>$t->id])->assertActionHidden('start_selling')->assertActionHidden('stop_selling');
echo "TLD start and stop sales passed.\n";$nativeSuccessful=true;
