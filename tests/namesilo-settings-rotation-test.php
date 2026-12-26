<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
$automaticSettingsGc=gc_enabled();gc_disable();
require __DIR__.'/Support/namesilo-settings-fixture.php';
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestRenewal;
fixtureRules($server, ['early_renewal'=>true]);
// A real staff action, encrypted key rotation and fresh installed composition exercise the public send gates.
$rotationFailures=[];
foreach([false,true] as $on){
    if((bool)$account->fresh()->processing_enabled!==$on){$writes->run($review('processing'),['enabled'=>$on,'confirmed'=>true]);}
    $bindings=app(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::class);
    $binding=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding($account->fresh());
    $revision=$bindings->credentialRevision($binding);$orders=(bool)$account->fresh()->processing_enabled;
    $writes->run($review('configure'),['registrar'=>'namesilo','environment'=>'test',
        'credentials'=>['api_key'=>$on?'synthetic-rotation-on-key':'synthetic-rotation-off-key']]);
    same($binding->fingerprint,$account->fresh()->account_fingerprint,'Rotation retains the account identity');
    expect($revision!==$bindings->credentialRevision($binding),'Rotation actually changes the credential revision');
    same([$on,$on],[$orders,(bool)$account->fresh()->processing_enabled],'Rotation leaves Registrar requests as staff left them');
    foreach([
        'keeps taking renewals on a Test site'=>EnomTestRenewal::accepted($binding),
        'keeps scheduled invoices with Registrar requests'=>\Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Accounts::billsRenewals($account->fresh())===$on,
    ] as $check=>$passed){if(!$passed){$rotationFailures[]='Requests '.($on?'On':'Off').' '.$check;}}
    $page=Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$server->id]);
    if(!$orders){$page->assertActionVisible($switch=setupAction('processing',(int)$server->id))->callAction($switch)->assertNotified();}
    expect($account->fresh()->processing_enabled,'The switch resumes requests after key rotation');
    $gates=app(\Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts::class)->acquisitionGates($account->fresh());
    if($gates!==['register'=>true,'transfer'=>true]){$rotationFailures[]='Installed purchase writers follow Registrar requests after rotation';}
    unset($page);gc_collect_cycles();gc_mem_caches();
}
expect($rotationFailures===[],implode(PHP_EOL,$rotationFailures));
if($automaticSettingsGc){gc_enable();}
$nativeSuccessful=true;
