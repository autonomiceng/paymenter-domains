<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// Add registrar account names the account in a dialog and opens its page to connect, never the stock Create Server form.
require __DIR__.'/native-app.php';
require __DIR__.'/Support/staff-panel.php';
use Livewire\Livewire;
use Filament\Notifications\NotificationMailbox;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\{RegistrarAccount,RegistrarSetup};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
(new Paymenter\Extensions\Servers\Domains\Domains([]))->installed();
staffPanel();
$panel=\Filament\Facades\Filament::getPanel('admin');
\Illuminate\Support\Facades\Route::name('filament.admin.')->prefix($panel->getPath())->middleware($panel->getMiddleware())
    ->group(function()use($panel){RegistrarSetup::registerRoutes($panel);RegistrarAccount::registerRoutes($panel);});
app('router')->getRoutes()->refreshNameLookups(); app('router')->getRoutes()->refreshActionLookups();
Illuminate\Support\Facades\View::addNamespace('domains',dirname(__DIR__).'/Domains/resources/views');
app()->instance(Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,new \Paymenter\Extensions\Servers\Domains\Support\SystemClock);
$creator=staffUser([Staff::VIEW,'admin.servers.create']);
$page=Livewire::actingAs($creator)->test(RegistrarSetup::class)->assertActionVisible('add_account');
same(null,$page->instance()->getAction('add_account')->getUrl(),'The button opens a dialog, not the stock Create Server page');
$before=App\Models\Server::count();
$notices=static function():array {
    $mailbox=app(NotificationMailbox::class);$mailbox->flush();
    return array_column($mailbox->pull(),'status');
};
$page=Livewire::actingAs($creator)->test(RegistrarSetup::class)->callAction('add_account',['name'=>'  Enom live account '])->assertHasNoActionErrors();
same(['success'],$notices(),'The new account is confirmed');
$new=App\Models\Server::where('name','Enom live account')->sole();
same(['Domains','server',true],[$new->extension,$new->type,(bool)$new->enabled],'registrar.add: The new account is a Domains server');
$page->assertRedirect(RegistrarAccount::getUrl(['account'=>$new->id]));
// Re-check permission when a dialog mounted with permission is submitted after revocation.
$mounted=Livewire::actingAs($creator)->test(RegistrarSetup::class)->mountAction('add_account');
$creator->role->update(['permissions'=>[Staff::VIEW]]);$before=App\Models\Server::count();
$mounted->setActionData(['name'=>'Revoked account'])->callMountedAction();
same($before,App\Models\Server::count(),'A revoked mounted action creates no server');
Livewire::actingAs(staffUser([Staff::VIEW]))->test(RegistrarSetup::class)->assertActionDoesNotExist('add_account');
$nativeSuccessful=true;echo "Staff add account passed\n";
