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
use Filament\Forms\Components\Field;
use Filament\Infolists\Components\TextEntry;
use Illuminate\Support\Facades\{Auth, DB};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Actions\SettingsRefusals;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\{RegistrarAccount, RegistrarSetup};
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\TldFacts;
use Paymenter\Extensions\Servers\Domains\Data\Environment;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Presentation\State;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\CallReservations;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{CallConsumer, CallLimits, Offers};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\{ApiCallLimits, EnomSendRefused, TestReservationPolicy};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Storefront\Storefront;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\{RegistrarFacts, SettingsInventory, StaffSettingsReview as Review, StaffSettingsWrites};

extract(offerCommerceFixture());
tldPanel(); pinStaffClock($now);
app()->instance(StaffSettingsWrites::class, new StaffSettingsWrites($bindings));
// Customers' searches reach both accounts here. tld-start-stop-sales-test.php covers an account they can't reach.
app()->instance(Storefront::class, new class($native, $bindings, $eligibility, $clock) extends Storefront {
    public function asks(Account $account): bool { return true; }
});
$enom = $binding->serverId;
$nameSilo = Server::create(['name' => 'Synthetic NameSilo account', 'type' => 'server', 'extension' => 'Domains', 'enabled' => true])->id;
$owner = staffUser(array_keys(Staff::permissions())); config(['domains.namesilo_account.environment' => 'test']);
$secondBinding = $bindings->configure($nameSilo, 'namesilo', Environment::Test, ['token' => 'synthetic-namesilo'], new Review($owner->id, $nameSilo, null, 'configure',
    Review::ticket($owner->id, $nameSilo, null, 'configure', Review::stamp($nameSilo, null)), 'Synthetic account enrollment'));
$numbers = static function (string $text): array { preg_match_all('/\d[\d,]*/', $text, $found); return $found[0]; };
$staff = staffUser([Staff::VIEW, Staff::POLICY, Review::permission('call_limits')]); Auth::setUser($staff);
$account = static fn (int $server): Account => Account::where('server_id', $server)->sole();
$page = static fn (int $server) => Livewire::actingAs($staff)->test(RegistrarAccount::class, ['account' => $server])->assertSuccessful();
$dialog = static fn (int $server) => $page($server)->mountAction(TestAction::make('call_limits_'.$server)->schemaComponent(true, 'content'));
$field = static fn ($livewire, string $name) => $livewire->instance()->getSchema($livewire->instance()->getMountedActionSchemaName())->getComponentByStatePath($name);
$entry = static fn ($livewire): string => (string) collect($livewire->instance()->getSchema($livewire->instance()->getMountedActionSchemaName())->getFlatComponents())
    ->first(static fn ($component): bool => $component instanceof TextEntry && $component->getName() === 'site_day')?->getState();
$dom = static function (int $server) use ($page): DOMXPath { $document = new DOMDocument; @$document->loadHTML('<?xml encoding="utf-8">'.$page($server)->html()); return new DOMXPath($document); };
$rowId = static fn (int $server): ?string => $dom($server)->query('//*[contains(@id, "row-api-calls") and @data-domains-row]')->item(0)?->getAttribute('id');
$phoneLink = static fn (int $server): ?string => $dom($server)->query('//a[@data-domains-phone]')->item(0)?->getAttribute('href');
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
same([['40', '100'], State::SearchPaused, '40'], [$numbers($row['value']), $row['state'], $numbers($row['sub'])[0]], 'The row has the count, the limit and where search pauses');
$raise = $dialog($enom);
expect($field($raise, 'search')->isAutofocused(), 'A paused search opens the dialog at its share');
$below = static fn ($livewire, string $name): string => strip_tags(str_replace('<br>', ' ', $field($livewire, $name)->getChildSchema(Field::BELOW_CONTENT_SCHEMA_KEY)->toHtml()));
$under = static fn ($livewire, string $name): array => $numbers($below($livewire, $name));
same(['40', '100', '40', '70'], $under($raise, 'search'), 'The share that paused search still pauses it, and the ceiling stands below');
same(['50', '100', '10', '70'], $under($raise->setActionData(['search' => '50']), 'search'), 'A higher share says how many more calls the daily limit allows');
same(['55', '100', '15'], $under($raise->setActionData(['search' => '55']), 'search'), 'Its cost to other work replaces the ceiling');
same(['70'], $under($raise->setActionData(['search' => '80']), 'search'), 'Above the ceiling only the ceiling shows');
$enough = $below($raise, 'day');
expect($enough !== $below($raise->setActionData(['day' => '30']), 'day'), 'A daily limit under the count says something else than one above it');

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
same(['40', '60'], $numbers($history[0]['reason']), 'History has the share before and after, and no limit that stayed');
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
same(State::SearchPaused, RegistrarFacts::calls($account($nameSilo))['state'], 'and its row says so');
$form = $dialog($nameSilo);
same([null, null, true], [$field($form, 'day'), $field($form, 'minute'), $field($form, 'search')->isAutofocused()], 'Only the share is edited here');
same(['100'], $numbers($entry($form)), 'The limit the site sets is shown beside it');
$form->setActionData(['search' => '70', 'reason' => 'Synthetic search share'])->callMountedAction()->assertHasNoActionErrors();
same([70, 30, 40], [CallLimits::search($nameSilo), $search(), CallLimits::search($enom)], 'The next search uses it, and the other account keeps its own');

// The page's head never reads Active while the account's own calls keep customers from searching.
$state = static fn (int $server): string => trim((string) $dom($server)->query('//*[@data-domains-record="registrar-'.$server.'" and @data-domains-key="status"]')->item(0)?->textContent);
$usedToday = static fn (int $calls) => DB::table('domains_enom_live_calls')->update(['used' => $calls]);
DB::table('domains_accounts')->update(['processing_enabled' => true]);
foreach ([[$enom, 200, 80], [$nameSilo, 100, 70]] as [$server, $limit, $stops]) {
    $usedToday($stops - 1); same(State::Active->label(), $state($server), 'Nothing waits below the share');
    $usedToday($stops); same(State::SearchPaused->label(), $state($server), 'Search waits');
    same('#'.$rowId($server), $phoneLink($server), 'On a phone the head links to the row');
    $usedToday($limit); same(State::CallsPaused->label(), $state($server), 'Every call waits');
    DB::table('domains_accounts')->where('server_id', $server)->update(['processing_enabled' => false]);
    same(State::OrdersPaused->label(), $state($server), 'Requests off comes first');
}

// Renewals still use an account that takes no new sales, so its used-up day comes before that choice, on its page and in the list.
$list = static function (int $server) use ($staff): array {
    $table = Livewire::actingAs($staff)->test(RegistrarSetup::class)->assertSuccessful()->instance()->getTable(); $record = Server::findOrFail($server);
    return [$table->getColumn('status')->record($record)->getState(), (string) $table->getColumn('note')->record($record)->getState()];
};
foreach ([[$enom, 200, 80], [$nameSilo, 100, 70]] as [$server, $limit, $stops]) {
    $row = DB::table('domains_accounts')->where('server_id', $server); $resets = static fn (): string => (string) RegistrarFacts::calls($account($server))['sub'];
    $row->clone()->update(['processing_enabled' => true, 'sales_enabled' => false]);
    $usedToday($limit); [$listed, $note] = $list($server);
    same([State::CallsPaused->label(), State::CallsPaused->label()], [$state($server), $listed], 'Every call waits, new sales or not');
    expect($resets() !== '' && str_contains($note, $resets()), 'The list says when calls start again: '.$note);
    $usedToday($stops); same([State::NotSelling->label(), State::NotSelling->label()], [$state($server), $list($server)[0]], 'A paused search stops nothing an account without new sales does');
    $usedToday($limit); $row->clone()->update(['processing_enabled' => false]);
    same([State::OrdersPaused->label(), State::OrdersPaused->label()], [$state($server), $list($server)[0]], 'Requests off still comes first');
    $row->clone()->update(['processing_enabled' => true, 'sales_enabled' => true]);
}
// An account that sells nothing says why on its page, also while every call waits. One that takes no new sales has nothing to say.
$cause = static fn (): int => $dom($enom)->query('//*[@data-domains-record="registrar-'.$enom.'-sales"]')->length;
$usedToday(0); same([State::NotForSale->label(), true], [$list($enom)[0], $cause() > 0], 'Nothing is for sale');
$usedToday(200); same([State::CallsPaused->label(), State::CallsPaused->label(), true], [$state($enom), $list($enom)[0], $cause() > 0], 'The pause leads and the cause stays');
DB::table('domains_accounts')->where('server_id', $enom)->update(['sales_enabled' => false]); same(0, $cause(), 'Off by choice has no cause');
DB::table('domains_accounts')->where('server_id', $enom)->update(['sales_enabled' => true]);

// A refused test send names the place that can fix it: the account's page once the account exists, the server config before that.
config([TestReservationPolicy::PER_DAY => 'invalid']); DB::table('domains_accounts')->where('server_id', $enom)->update(['call_limits' => null]);
$refusal = static fn (int $server): string => SettingsRefusals::refusal(new EnomSendRefused('bad_setting'), 'configure', ['environment' => 'test', 'uid' => 'synthetic-first-login'], $server);
$first = Server::create(['name' => 'Synthetic first connection', 'type' => 'server', 'extension' => 'Domains', 'enabled' => true])->id;
same([true, false], array_map(static fn (string $text): bool => str_contains($text, TestReservationPolicy::PER_DAY), [$refusal($first), $refusal($enom)]), 'Only a first connection is sent to the server config');
expect(str_contains($refusal($enom), 'API calls'), 'A saved account is sent to its row');
config([TestReservationPolicy::PER_DAY => 100]);

// After a full minute made visitors wait, the button of the minute's row opens the same form at Calls per minute.
DB::table('domains_read_budgets')->updateOrInsert(['server_id' => $enom], ['account_fingerprint' => $account($enom)->account_fingerprint, 'window_at' => 0, 'used' => 0,
    'leases' => json_encode(['minute_reached' => ['route' => 'minute_reached', 'until' => (now()->getTimestamp() + 3600) * 1000000, 'limit' => 6000]])]);
expect(RegistrarFacts::minute($account($enom))['waited'] !== null, 'The account page knows that visitors waited');
$raised = $page($enom)->mountAction(TestAction::make('call_limits_'.$enom)->schemaComponent('sheet.api.row-calls-this-minute.row-calls-this-minute-actions', 'content'));
expect($field($raised, 'minute')->isAutofocused(), 'The minute row opens the form at its own field');
$nativeSuccessful = true; echo "Staff see why search paused and set its share; paid orders keep theirs.\n";
