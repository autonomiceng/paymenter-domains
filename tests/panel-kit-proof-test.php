<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. A native action placed by a settings row works as it does on its own page: saved twice from one open page, refused when stale, absent for read-only staff. With DOMAINS_PANEL_SETUP the host panel's skin is installed first.
declare(strict_types=1);
require __DIR__.'/Support/panel-kit.php';
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\{Auth, DB};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\PanelKit;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;

panelKitFixture();
$setup = (string) getenv('DOMAINS_PANEL_SETUP');
if ($setup !== '') { (static fn (string $file, $panel): mixed => require $file)($setup, Filament::getPanel('admin')); }
$schedule = static fn (): object => fixtureReminders();
// The row places the page's own action: its click mounts the reminders form from the row's actions.
$writer = staffUser([Staff::VIEW, Staff::POLICY]);
$page = Livewire::actingAs($writer)->test(PanelKit::class)->assertSuccessful();
expect(preg_match('/wire:click="mountAction\(\'reminders\', \{\}, JSON\.parse\(\'\{\\\\u0022schemaComponent\\\\u0022:\\\\u0022([a-z0-9.-]+)\\\\u0022\}\'\)\)"/', $page->html(), $m) === 1, 'Edit reminders mounts the native action from its row');
$edit = TestAction::make('reminders')->schemaComponent(substr($m[1], strlen('content.')), 'content');

$checkForm = static function () use ($page, $edit, $schedule): void {
    $page->mountAction($edit)->assertActionMounted($edit);
    $saved = $schedule();
    foreach (['before' => array_reverse(json_decode($saved->before_days)), 'after' => json_decode($saved->after_days)] as $side => $days) {
        same($days, array_map('intval', explode(',', $page->get('mountedActions.0.data.'.$side))), 'The form opens with the saved '.$side.' days');
    }
    $page->unmountAction();
};
$checkForm();

// The same open page saves twice: each save reads the revision the page now shows.
$page->callAction($edit, ['before' => '30,7', 'after' => '3', 'reason' => 'Fewer reminders before expiry'])->assertHasNoActionErrors()->assertNotified();
same(['[7,30]', '[3]'], [$schedule()->before_days, $schedule()->after_days], 'The first save is stored');
$checkForm();
$page->callAction($edit, ['before' => '30,7,1', 'after' => '3,10', 'reason' => 'One more reminder each side'])->assertHasNoActionErrors()->assertNotified();
same(['[1,7,30]', '[3,10]'], [$schedule()->before_days, $schedule()->after_days], 'The second save from the same page is stored');
$checkForm();

// A dialog left open while someone else saves is refused and changes nothing.
$stale = Livewire::actingAs($writer)->test(PanelKit::class)->assertSuccessful()->mountAction($edit)->assertActionMounted($edit);
$other = staffUser([Staff::VIEW, Staff::POLICY]);
fixtureSaveRule($other, 'reminders', ['on' => (bool) $schedule()->enabled, 'before' => '14', 'after' => '3'], 'Changed from another page');
$saved = (array) $schedule();
$stale->fillForm(['before' => '60', 'after' => '5', 'reason' => 'Stale page save attempt'])->callMountedAction()->assertNotified();
same($saved, (array) $schedule(), 'A stale save changes nothing');

// Staff with view permission alone cannot edit reminders.
$reader = staffUser([Staff::VIEW]);
$view = Livewire::actingAs($reader)->test(PanelKit::class)->assertSuccessful();
$view->assertActionDoesNotExist($edit);
// A forged click, as a browser would send it, saves nothing.
try { $view->call('mountAction', 'reminders', [], ['schemaComponent' => $m[1]])->fillForm(['before' => '1', 'after' => '1', 'reason' => 'Read-only save attempt'])->callMountedAction(); } catch (Throwable) {}
same($saved, (array) $schedule(), 'A read-only reader changes nothing');

$nativeSuccessful = true;
echo 'Reminder edit placed by a settings row: saved twice, stale refused, read-only kept'.($setup !== '' ? ', with the host skin' : '').".\n";
