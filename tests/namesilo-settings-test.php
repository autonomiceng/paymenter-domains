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
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\{EnomTestRenewal, EnomTestTransfer};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\EnomTestManagement;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;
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
// An unsaved TEST renewal choice must agree with the account's scheduled invoices. Early renewal is a rule for the whole site and approves nothing.
$binding=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding($account->fresh());
$rows=array_column(\Paymenter\Extensions\Servers\Domains\Staff\Settings\AccountChecklist::setup($account->fresh(),['label'=>'Active','reason'=>null]),null,'label');
expect(!isset($rows['Late renewal']),'Late renewal is no row while the site keeps it off');
same('Off',$rows['Renewals']['value'],'A fresh TEST account with billing Off displays Renewals Off');
foreach([[false,false],[true,false],[false,true],[true,true]] as [$scheduled,$manual]){
    fixtureRules($server, ['scheduled_invoices'=>$scheduled, 'early_renewal'=>$manual]);
    same($scheduled,Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestRenewal::accepted($binding),
        'An unsaved TEST renewal permission follows scheduled invoices');
}
// Start the existing toggle/rotation cases from an explicitly reviewed On choice.
$writes->run($review('test_renewal'),['accept'=>true,'verified'=>true]);
$failures=[];
foreach(['transfer','renewal','management'] as $feature){
    try{
        $page=Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$server->id]);
        $action=setupAction('test_'.$feature,(int)$server->id);
        $page->assertActionVisible($action)->callAction($action)->assertNotified('Saved');
        $rows=array_column(\Paymenter\Extensions\Servers\Domains\Staff\Settings\AccountChecklist::setup($account->fresh(),['label'=>'Active','reason'=>null]),null,'label');
        $label=['transfer'=>'Transfers (Experimental)','renewal'=>'Renewals','management'=>'DNS, nameservers and contacts'][$feature];
        same('Off',$rows[$label]['value'],$label.' can be turned off');
        $class=['transfer'=>EnomTestTransfer::class,'renewal'=>EnomTestRenewal::class,'management'=>EnomTestManagement::class][$feature];
        expect(!$class::accepted(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding($account->fresh())),$label.' Off closes the sending gate');
        unset($page);gc_collect_cycles();gc_mem_caches();
        $page=Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$server->id]);
        $page->callAction($action)->assertNotified('Saved');
        expect($class::accepted(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding($account->fresh())),$label.' On opens its admitted TEST gate');
    }catch(Throwable $e){$failures[]=$feature.': '.$e->getMessage();}
    unset($page);gc_collect_cycles();gc_mem_caches();
}
expect($failures===[],implode(PHP_EOL,$failures));
if($automaticSettingsGc){gc_enable();}
$nativeSuccessful=true;
