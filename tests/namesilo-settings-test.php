<?php
// Native actions and rendered rows need the real panel and authenticated local enrollment.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// Collect completed Filament trees at the explicit boundaries below, while keeping action mounts fresh.
$automaticSettingsGc=gc_enabled();gc_disable();
require __DIR__.'/Support/namesilo-settings-fixture.php';
gc_collect_cycles();gc_mem_caches();
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestRenewal;
$writes->run($review('processing'),['enabled'=>false,'confirmed'=>true]);
$page=Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$server->id])->assertSuccessful();
$page->assertActionDoesNotExist('accept_namesilo_account');
same(1,$GLOBALS['enrollmentCalls'],'Viewing local settings never probes the provider');
$page->assertActionVisible($switch=setupAction('processing',(int)$server->id));
$page->callAction($switch)->assertNotified();
expect($account->fresh()->processing_enabled,'The switch turns the authenticated TEST account on');
same(1,$GLOBALS['enrollmentCalls'],'Turning a TEST account on is local and makes no provider request');
// Every action still gets a fresh native mount; release completed cyclic Filament trees.
unset($page);gc_collect_cycles();gc_mem_caches();
// Renewals follow Registrar requests: nothing is saved for them, and the site's early renewal rule approves or stops none.
$binding=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding($account->fresh());
$rows=array_column(\Paymenter\Extensions\Servers\Domains\Staff\Settings\AccountChecklist::setup($account->fresh(),['label'=>'Active','reason'=>null]),null,'label');
expect(!isset($rows['Late renewal']),'Late renewal is no row while the site keeps it off');
expect(!isset($rows['Renewals']),'Renewals is no row of its own: Registrar requests covers them');
$domain=(new \Paymenter\Extensions\Servers\Domains\Models\Domain)->forceFill(['server_id'=>$server->id,'registrar_key'=>'namesilo','billing_managed'=>true]);
$scheduled=static fn():bool=>\Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainStateInputs::load([$domain],[])->invoicesScheduled($domain);
foreach([false,true] as $manual){
    fixtureRules($server, ['early_renewal'=>$manual]);
    same([true,true],[EnomTestRenewal::accepted($binding),$scheduled()],'Requests on is all a TEST renewal and its scheduled invoice ask');
}
same(0,$server->settings()->where('key','like','domains_namesilo_%')->orWhere('key','domains_billing_enabled')->count(),'Nothing is saved for renewals');
$writes->run($review('processing'),['enabled'=>false,'confirmed'=>true]);
same(false,$scheduled(),'Requests off: no scheduled invoice');
try{app(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::class)->requireProcessing($binding);throw new LogicException('Requests off must refuse a send');}
catch(\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeIneligible $e){same(\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeReason::ProcessingOff,$e->reason,'Requests off: no renewal is sent');}
if($automaticSettingsGc){gc_enable();}
$nativeSuccessful=true;
