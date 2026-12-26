<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Panel rows: a blocked action runs nothing however it is called, and only staff who may change a setting get its control.
declare(strict_types=1);
require __DIR__.'/Support/panel-kit.php';
require __DIR__.'/Support/storefront.php';
use Filament\Actions\Action;
use Filament\Schemas\Schema;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\PanelKit;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\{Row, SettingsRow, Trace, Value};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Presentation\{Fact, Plain, Reader, State};

panelKitFixture();

// The kit, as staff who can change policy read it.
$writer = staffUser([Staff::VIEW, Staff::POLICY]);
$html = Livewire::actingAs($writer)->test(PanelKit::class)->assertSuccessful()->html();
$dom = storefrontDom($html);
$row = static function (string $section, string $label) use ($dom): DOMElement {
    $rows = $dom->query('//div[@data-domains-row][contains(@id,"-'.$section.'-")][normalize-space(div[@class="domains-panel-row-k"])="'.$label.'"]');
    expect($rows->length === 1, 'One row '.$label.' in '.$section.': '.$rows->length);
    return $rows->item(0);
};
$q = static fn (DOMElement $in, string $path): DOMNodeList => $dom->query($path, $in);
// A request that names a blocked action runs nothing, while an open action in the same section still runs.
$calls = [];
Illuminate\Support\Facades\Event::listen(Filament\Actions\Events\ActionCalling::class, static function (Action $action) use (&$calls): void { $calls[] = $action->getName(); });
$page = Livewire::actingAs($writer)->test(PanelKit::class);
foreach ([['kit_blocked_ns', 'kit-blocked.kit-blocked-registrar.row-blocked-ns'], ['kit_blocked_lock', 'kit-blocked.kit-blocked-registrar.row-blocked-lock'],
    ['kit_records', 'kit-blocked.kit-blocked-dns.row-host-records'], ['kit_transfers', 'kit-toggle.kit-toggle-orders.row-transfers'], ['kit_sync', 'kit-blocked.kit-blocked-registrar.row-last-sync']] as [$name, $path]) {
    $context = ['schemaComponent' => 'content.'.$path.'.'.substr($path, strrpos($path, '.') + 1).'-actions'];
    $runs = $name === 'kit_sync' ? [$name] : [];
    $calls = [];$page->call('mountAction', $name, [], $context)->set('mountedActions', []);
    same($runs, $calls, 'Clicked by name, only the open action runs: '.$name);
    // A client can also put the action in mountedActions and call it directly.
    $calls = [];$page->set('mountedActions', [['name' => $name, 'arguments' => [], 'context' => $context]])->call('callMountedAction')->set('mountedActions', []);
    same($runs, $calls, 'Called directly, only the open action runs: '.$name);
}
// Staff who set reminders get the control.
same(1, $q($row('kit-rows-account', 'Reminder schedule'), './/button[@aria-label="Edit Reminder schedule"]')->length, 'Staff who set reminders get the control');
$savedDays = panelKitSavedDays();
expect($savedDays['before'] !== [] && $savedDays['after'] !== [], 'The kit has saved reminder days on both sides');
same($savedDays, panelKitShownDays((string) $q($row('kit-rows-account', 'Reminder schedule'), './/*[@data-domains-fact]')->item(0)?->nodeValue), 'Staff see each saved reminder day on its own side of the expiry');

// Staff without policy permission read the same row with no control.
$reader = staffUser([Staff::VIEW]);
$dom = storefrontDom(Livewire::actingAs($reader)->test(PanelKit::class)->assertSuccessful()->html());
$r = $dom->query('//div[@data-domains-row][normalize-space(div[@class="domains-panel-row-k"])="Reminder schedule"]')->item(0);
same(0, $dom->query('.//button[@aria-label="Edit Reminder schedule"]', $r)->length, 'A read-only reader sees no control');
// The kit is for staff on demo systems only.
Illuminate\Support\Facades\Auth::forgetUser();expect(!PanelKit::canAccess(), 'Signed-out readers can\'t open the kit');
Illuminate\Support\Facades\Auth::setUser(staffUser([]));expect(!PanelKit::canAccess(), 'Staff without the Domains view can\'t open the kit');
// A typed notice line and a reason reach the page as text, escaped once.
$noticeRow = Paymenter\Extensions\Servers\Domains\Admin\Support\RequestRows::notice(new Illuminate\Support\HtmlString('Funds are <b>low</b> &amp; due.'), ['Next try', 1794503520], null);
Schema::make($page->instance())->components([$noticeRow])->getComponents();
$notice = $noticeRow->toEmbeddedHtml();
expect(!str_contains($notice, '&lt;b&gt;') && !str_contains($notice, '&amp;amp;') && str_contains($notice, 'Funds are low &amp; due.'), 'A typed notice line is text, escaped once');
$escaped = storefrontDom(Value::state(State::Failed, Reader::Staff, '<b>x</b> broke.')->toHtml());
same([0.0, '<b>x</b> broke.'], [$escaped->evaluate('count(//b)'), $escaped->evaluate('normalize-space(//*[@class="domains-panel-sub"])')], 'A reason is text, never markup');
// A row's own action saves twice from one open page, and a dialog left open while someone else saves is refused.
$schedule = static fn (): object => fixtureReminders();
$kit = Livewire::actingAs($writer)->test(PanelKit::class)->assertSuccessful();
expect(preg_match('/wire:click="mountAction\(\'reminders\', \{\}, JSON\.parse\(\'\{\\\\u0022schemaComponent\\\\u0022:\\\\u0022([a-z0-9.-]+)\\\\u0022\}\'\)\)"/', $kit->html(), $m) === 1, 'Edit reminders mounts the native action from its row');
$edit = Filament\Actions\Testing\TestAction::make('reminders')->schemaComponent(substr($m[1], strlen('content.')), 'content');
$kit->callAction($edit, ['before' => '30,7', 'after' => '3', 'reason' => 'Fewer reminders before expiry'])->assertHasNoActionErrors()->assertNotified();
$kit->callAction($edit, ['before' => '30,7,1', 'after' => '3,10', 'reason' => 'One more reminder each side'])->assertHasNoActionErrors()->assertNotified();
same(['[1,7,30]', '[3,10]'], [$schedule()->before_days, $schedule()->after_days], 'The second save from the same page is stored');
$stale = Livewire::actingAs($writer)->test(PanelKit::class)->assertSuccessful()->mountAction($edit)->assertActionMounted($edit);
fixtureSaveRule(staffUser([Staff::VIEW, Staff::POLICY]), 'reminders', ['on' => (bool) $schedule()->enabled, 'before' => '14', 'after' => '3'], 'Changed from another page');
$saved = (array) $schedule();
$stale->fillForm(['before' => '60', 'after' => '5', 'reason' => 'Stale page save attempt'])->callMountedAction()->assertNotified();
same($saved, (array) $schedule(), 'A stale save changes nothing');
$nativeSuccessful = true; echo "Panel rows run no blocked action and give controls only to staff who may use them.\n";
