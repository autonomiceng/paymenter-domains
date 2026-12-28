<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// Staff see why search paused and bring it back in one dialog, for a registrar whose limits they set and for one whose limits the site sets.
require __DIR__.'/native-app.php';
require __DIR__.'/Support/commerce.php';
require __DIR__.'/Support/native-commerce.php';
require __DIR__.'/Support/offer-commerce.php';
require_once __DIR__.'/Support/staff-tlds.php';
use App\Models\{Server, Setting};
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\{Auth, DB};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount;
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\TldFacts;
use Paymenter\Extensions\Servers\Domains\Data\Environment;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\CallReservations;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{CallConsumer, CallLimits, Offers};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\{ApiCallLimits, TestReservationPolicy};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\{RegistrarFacts, SettingsInventory, StaffSettingsReview as Review, StaffSettingsWrites};

extract(offerCommerceFixture());
tldPanel(); pinStaffClock($now);
app()->instance(StaffSettingsWrites::class, new StaffSettingsWrites($bindings));
$enom = $binding->serverId;
$nameSilo = Server::create(['name' => 'Synthetic NameSilo account', 'type' => 'server', 'extension' => 'Domains', 'enabled' => true])->id;
$owner = staffUser(array_keys(Staff::permissions())); config(['domains.namesilo_account.environment' => 'test']);
$secondBinding = $bindings->configure($nameSilo, 'namesilo', Environment::Test, ['token' => 'synthetic-namesilo'], new Review($owner->id, $nameSilo, null, 'configure',
    Review::ticket($owner->id, $nameSilo, null, 'configure', Review::stamp($nameSilo, null)), 'Synthetic account enrollment'));
$staff = staffUser([Staff::VIEW, Staff::POLICY, Review::permission('call_limits')]); Auth::setUser($staff);
$account = static fn (int $server): Account => Account::where('server_id', $server)->sole();
$page = static fn (int $server) => Livewire::actingAs($staff)->test(RegistrarAccount::class, ['account' => $server])->assertSuccessful();
$dialog = static fn (int $server) => $page($server)->mountAction(TestAction::make('call_limits_'.$server)->schemaComponent(true, 'content'));
$field = static fn ($livewire, string $name) => $livewire->instance()->getSchema($livewire->instance()->getMountedActionSchemaName())->getComponentByStatePath($name);
$saved = static fn (int $server): ?string => Setting::where(['settingable_id' => $server, 'key' => SettingsInventory::SEARCH_SHARE])->first()?->value;
$sent = static function (CallConsumer $consumer, int $most = 1000) use ($account, $enom): int {
    $uid = $account($enom)->stable_identity;
    for ($sent = 0; $sent < $most; $sent++) {
        try { TestReservationPolicy::admit(Environment::Test, $uid, 'Check', $consumer); } catch (ReadDeferred) { break; }
    }
    return $sent;
};

// Staff set the account's call limits in its form, and the registrar guard reads them.
$dialog($enom)->assertActionDataSet(['search' => 40])->setActionData(['day' => '100', 'search' => '40', 'minute' => '6000', 'reason' => 'Adjust synthetic call limits'])
    ->callMountedAction()->assertHasNoActionErrors();
same([['day' => 100, 'minute' => 6000], 40, null], [ApiCallLimits::forAccount($account($enom)), CallLimits::search($enom), $saved($enom)],
    'registrar.call-limit: Set how many calls we make to a registrar in a minute and a day.');

// Search stops at 40 of 100. The row says why and offers the dialog at search's field.
DB::table('domains_enom_live_calls')->delete();
same(40, $sent(CallConsumer::Storefront), 'Search gets 40 of 100 calls until staff save another share');
$row = RegistrarFacts::calls($account($enom));
same(['40 of 100 used', 'Domain search paused', true], [$row['value'], $row['state']?->label(), str_starts_with($row['sub'], 'Search pauses at 40 to save calls for orders. Resets ')], 'The row says why search paused');
$page($enom)->assertSee('Raise limit');
$raise = $dialog($enom);
expect($field($raise, 'search')->isAutofocused(), 'A paused search opens the dialog at its share');
$raise->assertMountedActionModalSee('Pauses at 40 of 100 calls. Still paused with 40 used.')->assertMountedActionModalSee('Up to 70%, so checkout, renewals and paid orders keep the rest.')->assertMountedActionModalDontSee('On a busy search day');
$raise->setActionData(['search' => '50'])->assertMountedActionModalSee('Pauses at 50 of 100 calls. Search works again when you save.')->assertMountedActionModalDontSee('On a busy search day');
$raise->setActionData(['search' => '55'])->assertMountedActionModalSee('On a busy search day, price updates wait for the reset.');
$raise->setActionData(['search' => '65'])->assertMountedActionModalSee('On a busy search day, price updates and domain refreshes wait for the reset.');
$raise->setActionData(['day' => '30'])->assertMountedActionModalSee('40 used, so every call stops, orders too.');

// The ceiling holds in the form and in the write.
$raise->setActionData(['day' => '100', 'search' => '71', 'reason' => 'Synthetic search share'])->callMountedAction()->assertHasActionErrors(['search']);
same([40, null], [CallLimits::search($enom), $saved($enom)], 'A share above the ceiling is refused');
$write = static fn (int $server, array $data) => app(StaffSettingsWrites::class)->run(new Review($staff->id, $server, null, 'call_limits',
    Review::ticket($staff->id, $server, null, 'call_limits', Review::stamp($server, null)), 'Synthetic search share'), $data);
foreach (['71', '0', '-1', '50.5', '', null, 'all'] as $share) {
    try { $write($enom, ['day' => 100, 'minute' => 6000, 'search' => $share]); $said = null; } catch (DomainException $error) { $said = $error->getMessage(); }
    same('Enter a whole number from 1 to 70 for domain search.', $said, 'The write refuses '.json_encode($share));
}

// The next search uses the saved share, and every later part of the day keeps what the higher one leaves.
$before = DB::table('domains_accounts')->where('server_id', $enom)->value('call_limits');
$dialog($enom)->setActionData(['search' => '60', 'reason' => 'Synthetic search share'])->callMountedAction()->assertHasNoActionErrors();
same(['60', 60, $before], [$saved($enom), CallLimits::search($enom), DB::table('domains_accounts')->where('server_id', $enom)->value('call_limits')],
    'The share is its own setting: the version before it refuses an unknown key in call_limits');
same([20, 0, 0, 20], array_map($sent, [CallConsumer::Storefront, CallConsumer::Catalogue, CallConsumer::Holding, CallConsumer::Cart]), 'Search goes on to 60; prices and refreshes wait; carts keep their part');
same(20, $sent(CallConsumer::Registration, 20), 'Paid orders keep the last part');
$history = TldFacts::accountHistory($enom);
same(1, count(array_filter($history, static fn (array $line): bool => str_contains(json_encode($line, JSON_UNESCAPED_UNICODE), 'Domain search: 40% → 60%'))), 'History has the change');
same([1, 1], array_map(static fn (string $label): int => count(array_filter($history, static fn (array $line): bool => str_contains(json_encode($line), $label))), ['Daily calls: ', 'Calls per minute: ']),
    'and names only the limits that changed');
try { $write($enom, ['day' => 100, 'minute' => 6000, 'search' => 60]); $said = null; } catch (DomainException $error) { $said = $error->getMessage(); }
same('Call limits unchanged.', $said, 'Saving the same values changes nothing');

// A form opened before the share existed has no field for it, and a saved value that is no share reads as the default.
$write($enom, ['day' => 200, 'minute' => 6000]); same([60, 200], [CallLimits::search($enom), ApiCallLimits::forAccount($account($enom))['day']], 'A save without the share keeps it');
foreach (['71', '0', 'all', ''] as $bad) {
    Setting::where(['settingable_id' => $enom, 'key' => SettingsInventory::SEARCH_SHARE])->update(['value' => $bad]);
    same(40, CallLimits::search($enom), 'An unusable saved share reads as the default: '.json_encode($bad));
}
$write($enom, ['day' => 200, 'minute' => 6000, 'search' => 50]); $write($enom, ['day' => 200, 'minute' => 6000, 'search' => 40]);
same(null, $saved($enom), 'The default is not saved');

// NameSilo's own limits come from the site, so its dialog holds only the share, and it works the same.
config(['domains.namesilo_test.daily_call_cap' => 100]);
$calls = new CallReservations(Offers::reservations($secondBinding), $secondBinding->environment);
$search = static function () use ($calls, $secondBinding): int {
    for ($sent = 0; $sent < 1000; $sent++) { try { $calls->reserve($secondBinding, CallConsumer::Storefront); } catch (ReadDeferred) { break; } }
    return $sent;
};
same(40, $search(), 'NameSilo search stops at the same share');
same('Domain search paused', RegistrarFacts::calls($account($nameSilo))['state']?->label(), 'and its row says so');
$form = $dialog($nameSilo);
same([null, null, true], [$field($form, 'day'), $field($form, 'minute'), $field($form, 'search')->isAutofocused()], 'Only the share is edited here');
$form->assertMountedActionModalSee('Pauses at 40 of 100 calls.')->setActionData(['search' => '70', 'reason' => 'Synthetic search share'])->callMountedAction()->assertHasNoActionErrors();
same([70, 30, 40], [CallLimits::search($nameSilo), $search(), CallLimits::search($enom)], 'The next search uses it, and the other account keeps its own');
$page($nameSilo)->assertSee('View')->assertSee('Raise limit');

// After a full minute made visitors wait, the button of the minute's row opens the same form at Calls per minute.
DB::table('domains_read_budgets')->updateOrInsert(['server_id' => $enom], ['account_fingerprint' => $account($enom)->account_fingerprint, 'window_at' => 0, 'used' => 0,
    'leases' => json_encode(['minute_reached' => ['route' => 'minute_reached', 'until' => (now()->getTimestamp() + 3600) * 1000000, 'limit' => 6000]])]);
expect(RegistrarFacts::minute($account($enom))['waited'] !== null, 'The account page knows that visitors waited');
$raised = $page($enom)->mountAction(TestAction::make('call_limits_'.$enom)->schemaComponent('sheet.api.row-calls-this-minute.row-calls-this-minute-actions', 'content'));
expect($field($raised, 'minute')->isAutofocused(), 'The minute row opens the form at its own field');
$nativeSuccessful = true; echo "Staff see why search paused and set its share; paid orders keep theirs.\n";
