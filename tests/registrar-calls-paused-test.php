<?php
// Native fixture: a reviewed NameSilo TEST account at its daily call limit. The account page's API calls row reads Paused,
// because calls resume at midnight UTC without staff action. A limit of 0 reads Failed. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/namesilo-test-activation.php';
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\{ActivationStatus,RegistrarAccount,RegistrarBalances as BalancesPage,RegistrarHistory,RegistrarSetup};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\LiveReservations;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\RegistrarFacts;
use Paymenter\Extensions\Servers\Domains\Presentation\State;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Offers;

config(['domains.namesilo_test.daily_call_cap'=>2]);
$ledger=new LiveReservations(Offers::reservations($binding),$binding->environment);
$ledger->reserveCall($binding,'getDomainInfo');$ledger->reserveCall($binding,'getDomainInfo');
same(State::Paused,RegistrarFacts::calls($account->fresh())['state']??null,'A reached NameSilo limit is Paused');
config(['cache.default'=>'array']);staffPanel();$panel=Filament\Facades\Filament::getCurrentPanel();$pages=[RegistrarSetup::class,RegistrarAccount::class,RegistrarHistory::class,BalancesPage::class,ActivationStatus::class];$panel->pages($pages);
Illuminate\Support\Facades\Route::name('filament.admin.')->prefix($panel->getPath())->group(function()use($panel,$pages){foreach($pages as $page){$page::registerRoutes($panel);}});app('router')->getRoutes()->refreshNameLookups();
$page=Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$server->id])
    ->assertSeeInOrder(['API calls, today (UTC)',State::Paused->label(),'2 of 2']);
// A limit below 1 never resets by itself, so it stays Failed until staff fix the setting.
config(['domains.namesilo_test.daily_call_cap'=>0]);
same([null,'danger'],[RegistrarFacts::calls($account->fresh())['state'],RegistrarFacts::calls($account->fresh())['tone']],'A NameSilo limit of 0 is Failed, not Paused');
$page->call('$refresh')->assertSeeInOrder(['API calls, today (UTC)',State::Failed->label(),'2 of 0']);
echo "A reached NameSilo call limit reads Paused and a limit of 0 reads Failed on the account page.\n";
$nativeSuccessful=true;
