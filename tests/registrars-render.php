<?php
// Registrars list and account pages for visual review. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
$registrarsPart='list';require __DIR__.'/Support/registrar-pages.php';
$nativeSuccessful=false;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\{RegistrarAccount,RegistrarSetup};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Data\Money;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\BalanceReads;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview;
$out=$argv[1]??'';expect(is_dir($out)&&is_writable($out),'Output directory required');
require __DIR__.'/Support/panel-render.php';panelTheme($fixture);Filament::getCurrentPanel()->brandName('Paymenter');
$save=static fn(string $name,$test)=>writePanelPage($out.'/'.$name.'.html',$test);
// A pending domain without expiry, alongside the active domain's open service alert.
$pending=\Paymenter\Extensions\Servers\Domains\Models\Domain::where('sld','registrars-due-placeholder')->sole()->replicate();
$pending->fill(['domain'=>'pending-alert.example.test','sld'=>'pending-alert','tld'=>'example.test','service_id'=>9001,
    'account_fingerprint'=>$enom->fresh()->account_fingerprint,'status'=>'registration_pending','provider_expires_at'=>null,'last_synced_at'=>null]);$pending->save();
\Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts::record($pending,'unknown_expiry',time());
// Show a read balance one cent below Due in 30 days, after the test's failed read.
$clock->instant=$clock->instant->modify('+2 minutes');BalanceReads::record(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding($enom),new Money('7.99','USD'),$clock->now(),'manual');
$save('list',Livewire::actingAs($staff)->test(RegistrarSetup::class));
// Accounts render for staff with every setup permission, so all buttons show.
Paymenter\Extensions\Servers\Domains\Audit\EventSchema::install();
app()->instance(\Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites::class,new \Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites(app(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::class),true));
$full=staffUser([Staff::VIEW,Staff::POLICY,Staff::COSTS,...array_map([StaffSettingsReview::class,'permission'],array_keys(StaffSettingsReview::ACTIONS))]);
\Paymenter\Extensions\Servers\Domains\Admin\Pages\WhatYouSell::registerRoutes(Filament::getCurrentPanel());app('router')->getRoutes()->refreshNameLookups();
// Healthy accounts: the site offers everything, prices were read an hour ago and Enom's login is saved.
config(['domains.enom_identity.environment'=>'test','domains.enom_catalogue.enabled'=>true,'domains.enom_writes.registration'=>true,'domains.enom_writes.renewal'=>true,'domains.enom_writes.management'=>true]);
$at=$clock->now()->getTimestamp();$generation=\Paymenter\Extensions\Servers\Domains\Catalogue\CatalogueActivation::generation();
Illuminate\Support\Facades\DB::table('domains_accounts')->whereIn('id',[$enom->id,$silo->id])->update(['offer_work'=>json_encode(['pending'=>[],'feed_due'=>$at+82800,'catalogue_generation'=>$generation]),
    'offer_feed_tried_at'=>$at-3600,'offer_feed_succeeded_at'=>$at-3600,'offer_feed_failure'=>null]);
foreach(['account-enom-test'=>$enom->server_id,'account-namesilo-test'=>$silo->server_id,'account-not-connected'=>$empty->id] as $name=>$id){$save($name,Livewire::actingAs($full)->test(RegistrarAccount::class,['account'=>$id]));}
// One connection problem: a refused login on each registrar, then the registrar off in the site's configuration.
foreach(['enom'=>$enom,'namesilo'=>$silo] as $key=>$a){
    $b=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding($a);
    (new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget($clock))->acquire($b,\Paymenter\Extensions\Servers\Domains\Data\RequestOrigin::Background);
    foreach(['address-refused'=>\Paymenter\Extensions\Servers\Domains\Registrars\Contract\LoginRefused::ADDRESS.' 192.0.2.10','login-refused'=>\Paymenter\Extensions\Servers\Domains\Registrars\Contract\LoginRefused::KEY] as $state=>$refusal){
        \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget::saveLoginRefused($b,$refusal);
        $save('account-'.$key.'-'.$state,Livewire::actingAs($full)->test(RegistrarAccount::class,['account'=>$a->server_id]));
        if($state==='address-refused'&&$key==='namesilo'){$save('list-address-refused',Livewire::actingAs($full)->test(RegistrarSetup::class));}
    }
}
$save('list-login-refused',Livewire::actingAs($full)->test(RegistrarSetup::class));
config(['domains.enom_identity.environment'=>null,'domains.enom_catalogue.enabled'=>false]);
app()->instance(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::class,new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings(new \Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry));
$save('account-enom-off-on-site',Livewire::actingAs($full)->test(RegistrarAccount::class,['account'=>$enom->server_id]));
$save('list-off-on-site',Livewire::actingAs($full)->test(RegistrarSetup::class));
echo "Registrars list and account pages rendered\n";$nativeSuccessful=true;
