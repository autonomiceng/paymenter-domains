<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use App\Models\Server;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount;
use Paymenter\Extensions\Servers\Domains\Presentation\StaffTime;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarSetup;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\RegistrarFacts;

$registrarsPart='list';require __DIR__.'/Support/registrar-pages.php';
$nativeSuccessful=false;
// Failed balance reads remain visible with otherwise matched account credentials.
$server=Server::findOrFail($enom->server_id);fixtureBalance((int)$server->id,['last_error_code'=>'read_failed']);
expect($bindings->configurationAvailable((int)$server->id),'Saved credentials still match');
$cause=RegistrarFacts::balance($enom)['cause'];
$note=static function()use($staff,$server):string {
    $page=Livewire::actingAs($staff)->test(RegistrarSetup::class)->assertSuccessful();
    return (string)$page->instance()->getTable()->getColumn('note')->record($server)->getState();
};
$shown=$note();
expect($cause!==null&&str_contains($shown,$cause),'registrar.balance: Failed balance check names its recovery step');
// The account page has the button in the row, so the step isn't said twice there.
$onPage=Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$server->id])->assertSuccessful()->assertActionVisible('checkBalance');
expect(!str_contains(html_entity_decode($onPage->html()),$cause),'The Balance row with the button leaves the step out');
// A past settings failure on a now matched account needs a new check, not a credential change.
$attempt=$clock->now()->getTimestamp()+120;
fixtureBalance((int)$server->id,['last_error_code'=>'configuration_unavailable','attempted_at'=>$attempt]);
$failed=Livewire::actingAs($staff)->test(RegistrarSetup::class)->assertSuccessful();
$dom=new DOMDocument;@$dom->loadHTML($failed->html());
$url=RegistrarAccount::getUrl(['account'=>$server->id,'review'=>'balance']).'#balance';
same(1,(new DOMXPath($dom))->query('//a[@href="'.$url.'" and contains(.,"Review balance")]')->length,'Failed balance links to the affected account check');
$matched=RegistrarFacts::balance($enom);
same(null,$matched['value'],'The previous balance stays hidden after a failed check');
$detail=Livewire::actingAs($staff)->withQueryParams(['review'=>'balance'])->test(RegistrarAccount::class,['account'=>$server->id])->assertSuccessful();
$detail->assertSeeHtml('id="balance"')->assertSee(\Paymenter\Extensions\Servers\Domains\Admin\Support\RegistrarRows::sentence(StaffTime::at($attempt)))->assertActionVisible('checkBalance');
// What each state changes in the switch and login rows. A saved login never reads as missing.
$html=static fn()=>Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$server->id])->assertSuccessful()->html();
$rows=static fn(string $html)=>array_map(static fn(string $row)=>panelRowText($html,$row),['switch'=>'Registrar requests','login'=>'API credentials','connection'=>'API connection']);
$ok=\Paymenter\Extensions\Servers\Domains\Presentation\State::Ok->label();$unset=\Paymenter\Extensions\Servers\Domains\Presentation\State::NotSet->label();$requests=(bool)$enom->fresh()->processing_enabled;
$switch=static fn(bool $on)=>\Illuminate\Support\Facades\DB::table('domains_accounts')->where('id',$enom->id)->update(['processing_enabled'=>$on]);
$mode=config('domains.enom_identity.environment');config(['domains.enom_identity.environment'=>'test']);
$switch(true);$on=$html();$healthy=$rows($on);
same($ok,panelRowValue($on,'API connection'),'A working login is OK');
config(['domains.enom_identity.environment'=>'live']);$other=$html();config(['domains.enom_identity.environment'=>'test']);
expect(!in_array(panelRowValue($other,'API credentials'),[null,'',$unset],true)&&$rows($other)['login']!==$healthy['login'],'A saved login whose user is unknown says so and never reads as missing');
$budget=['server_id'=>(int)$server->id,'account_fingerprint'=>$enom->fresh()->account_fingerprint];
\Illuminate\Support\Facades\DB::table('domains_read_budgets')->updateOrInsert($budget,['window_at'=>0,'leases'=>'[]','login_refused'=>\Paymenter\Extensions\Servers\Domains\Registrars\Contract\LoginRefused::KEY]);
$refused=$html();\Illuminate\Support\Facades\DB::table('domains_read_budgets')->where($budget)->update(['login_refused'=>null]);
expect(panelRowValue($refused,'Registrar requests')===panelRowValue($on,'Registrar requests')&&strlen($rows($refused)['switch'])>strlen($healthy['switch']),'A refused login adds its pause to the switch row, which keeps the saved On');
$switch(false);$off=$html();$switch($requests);config(['domains.enom_identity.environment'=>$mode]);
expect(panelRowValue($off,'API connection')!==$ok&&str_contains((string)$rows($off)['connection'],StaffTime::at(RegistrarFacts::lastWorked($enom->fresh()))),'With requests off the connection row gives the last time it worked, not a current OK');
// When the saved settings themselves cannot load, the balance cause already explains that failure.
$login=$server->settings()->where('key','domains_credentials')->sole();$login->value='not a saved login';$login->save();
expect(!$bindings->configurationAvailable((int)$server->id),'Unreadable saved credentials make the configuration unavailable');
$cause=RegistrarFacts::balance($enom)['cause'];$shown=$note();
expect($matched['cause']!==$cause,'A saved failure and a current settings problem have different recovery steps');
expect($cause!==null&&str_contains($shown,$cause),'A balance configuration failure keeps its recovery step without repeating the status reason');
// With no login saved the credentials row alone asks for one. What waits for it was not read, and nothing on the page failed.
$login->delete();$waiting=\Paymenter\Extensions\Servers\Domains\Presentation\State::NotReadYet->label();
$page=Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$server->id])->assertSuccessful()->assertActionHidden('checkBalance');$bare=$page->html();
same('Not connected',RegistrarFacts::status($server->fresh(),$enom->fresh())['label'],'An account with no saved login is not connected');
app()->instance($bindings::class,new ($bindings::class)(new \Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry));$off=RegistrarFacts::status($server->fresh(),$enom->fresh());app()->instance($bindings::class,$bindings);
expect($off['label']!=='Not connected'&&$off['reason']!==null,'A registrar this site does not load comes before its missing login: staff cannot save one yet');
same([\Paymenter\Extensions\Servers\Domains\Presentation\State::NotSet->label(),$waiting,$waiting],array_map(fn(string $row)=>panelRowValue($bare,$row),['API credentials','API connection','Available']),'Only the credentials row asks for something');
expect(!str_contains(panelRowText($bare,'API connection'),'Test')&&!in_array('Site setup',array_column($page->instance()->checks()['failing'],'label'),true),'Nothing that waits for the login can be pressed or reads as failed');
// The Note column shows only while some account has a note, and stays in the Columns menu's saved choices.
$column=static function()use($staff):array {
    $page=Livewire::actingAs($staff)->test(RegistrarSetup::class)->assertSuccessful()->instance();
    return [$page->getTable()->getColumn('note')->isVisible(),in_array('note',array_column($page->tableColumns,'name'),true)];
};
same([true,true],$column(),'An account with a note shows the column');
Illuminate\Support\Facades\DB::table('extensions')->where('extension','Domains')->where('id','!=',$empty->id)->update(['extension'=>'Other']);
same([false,true],$column(),'No account has a note: no column, and the choice stays');
$nativeSuccessful=true;
