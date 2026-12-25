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
expect($cause!==null&&str_contains($shown,$cause),'Failed balance check names its recovery step');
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
// When the saved settings themselves cannot load, the balance cause already explains that failure.
$server->settings()->where('key','domains_credentials')->delete();
expect(!$bindings->configurationAvailable((int)$server->id),'Missing saved credentials make the configuration unavailable');
$cause=RegistrarFacts::balance($enom)['cause'];$shown=$note();
expect($matched['cause']!==$cause,'A saved failure and a current settings problem have different recovery steps');
expect($cause!==null&&str_contains($shown,$cause),'A balance configuration failure keeps its recovery step without repeating the status reason');
// The Note column shows only while some account has a note, and stays in the Columns menu's saved choices.
$column=static function()use($staff):array {
    $page=Livewire::actingAs($staff)->test(RegistrarSetup::class)->assertSuccessful()->instance();
    return [$page->getTable()->getColumn('note')->isVisible(),in_array('note',array_column($page->tableColumns,'name'),true)];
};
same([true,true],$column(),'An account with a note shows the column');
Illuminate\Support\Facades\DB::table('extensions')->where('extension','Domains')->where('id','!=',$empty->id)->update(['extension'=>'Other']);
same([false,true],$column(),'No account has a note: no column, and the choice stays');
$nativeSuccessful=true;
