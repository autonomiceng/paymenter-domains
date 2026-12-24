<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// Switches that reach customers ask first, both ways: opening the question changes nothing, and answering it saves.
require __DIR__.'/native-app.php';require __DIR__.'/Support/staff-tlds.php';
use Paymenter\Extensions\Servers\Domains\Admin\Actions\SettingsActions;
use Illuminate\Support\Facades\Auth;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\DomainSettings;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\{SiteRules, StaffSettingsWrites};
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;
extract(commerceFixture(true));tldPanel();Carbon\Carbon::setTestNow($now);$server=(int)$tlds[0]->server_id;
$staff=staffUser([Staff::VIEW,Staff::POLICY,Review::permission('renewal_billing'),Review::permission('late_renewal')]);Auth::setUser($staff);
app()->instance(StaffSettingsWrites::class,new StaffSettingsWrites($bindings));
if (isset($argv[1]) && is_dir($argv[1])) {
    require_once __DIR__.'/Support/panel-render.php';
    require_once __DIR__.'/Support/render-artifacts.php';
    \Paymenter\Extensions\Servers\Domains\Admin\Support\DialogFooter::boot();
    panelTheme($fixture);
    $viewer=staffUser([Staff::VIEW,Staff::POLICY,Staff::COSTS,...array_map([Review::class,'permission'],array_keys(Review::ACTIONS))]);
    $settings=Livewire::actingAs($viewer)->test(DomainSettings::class);
    writePanelPage($argv[1].'/settings.html',$settings);
    $settings->mountAction(siteAction('late_renewal_switch'))->call('$refresh');
    $dialog=$settings->effects['partials']['action-modals.0']??'';
    // Show the mounted dialog in the static capture without waiting for scripts.
    $dialog=preg_replace('/x-cloak\s+(?=x-show="isOpen")/','',$dialog);
    writePanelPage($argv[1].'/turn-on.html',$settings,str_replace('fi-modal fi-absolute-positioning-context','fi-modal fi-absolute-positioning-context fi-modal-open',$dialog));
}
$profiles=\Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry::lateRenewals();
same(['enom'=>null,'namesilo'=>['com']],array_map(fn($p)=>$p->lateEndings,$profiles),'Connected accounts supply the eligibility line');
$late=siteAction('late_renewal_switch');
$cancel=Livewire::actingAs($staff)->test(DomainSettings::class)->mountAction($late)->assertActionMounted($late);
expect(filled($cancel->instance()->getMountedAction()->getModalDescription()),'The turn-on dialog has a warning');
$cancel->call('unmountAction');
same(false,SiteRules::on('late_renewal'),'Cancel keeps the rule off');
foreach(['reminders','early_renewal','late_renewal'] as $rule){
    foreach([1,2] as $turn){
        $was=SiteRules::on($rule);$switch=siteAction($rule.'_switch');
        $page=Livewire::actingAs($staff)->test(DomainSettings::class)->mountAction($switch)->assertActionMounted($switch);
        same($was,SiteRules::on($rule),'Opening the question changes nothing: '.$rule);
        $page->callMountedAction()->assertNotified();same(!$was,SiteRules::on($rule),'Answering it saves: '.$rule);
    }
}
// A dialog does what it said when it opened. Answered after someone else did the same, it writes nothing and says nothing.
$settingsPage=static fn()=>Livewire::actingAs($staff)->test(DomainSettings::class);$reminders=siteAction('reminders_switch');$was=SiteRules::on('reminders');
$open=$settingsPage()->mountAction($reminders)->assertActionMounted($reminders);$settingsPage()->callAction($reminders);
session()->forget('filament.notifications');$open->callMountedAction();
same([!$was,[]],[SiteRules::on('reminders'),session('filament.notifications',[])],'A dialog answered after the rule already stands there leaves it alone');
$settingsPage()->callAction($reminders);same($was,SiteRules::on('reminders'),'The next dialog turns it back');
$popups=(new ReflectionClassConstant(SettingsActions::class,'POPUPS'))->getValue();
same(['DNS, nameservers and contacts','DNS, nameservers and contacts'],[$popups['test_management']??null,$popups['live_management']??null],'The DNS, nameservers and contacts switch asks first');
$warning=(new ReflectionMethod(SettingsActions::class,'switchWarning'))->invoke(null,'test_management',$server);
expect(str_contains($warning,'DNS records, nameservers'),'The DNS, nameservers and contacts question says what customers can change: '.$warning);
$nativeSuccessful=true;echo "Staff switch confirm passed\n";
