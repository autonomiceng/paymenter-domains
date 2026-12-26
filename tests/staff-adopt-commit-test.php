<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/adoption-confirm.php';
require_once __DIR__.'/Support/observation-work.php';
use Livewire\Livewire;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\AdoptDomain;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\Adoption\RefusalCode;
use Paymenter\Extensions\Servers\Domains\Models\{Domain};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\DomainObservation;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget;
use Paymenter\Extensions\Servers\Domains\Holding\Adoption\{AdoptionCommit, AdoptionReader, AdoptionRefused};
extract(adoptionCommitFixture()); staffPanel();
app()->instance(AdoptionReader::class, $reader); app()->instance(AdoptionCommit::class, $commit); app()->instance(Clock::class, $clock);
// The account picker asks the same registry which registrars can import.
app()->instance(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::class, $bindings);
$viewOnly = staffUser([Staff::VIEW]); Livewire::actingAs($viewOnly)->test(AdoptDomain::class)->assertForbidden();
config(['domains.adoption.enabled' => false]);
$page = Livewire::actingAs($staff)->test(AdoptDomain::class)->assertSuccessful();
same(0, count($wire->calls), 'Wizard GET never reads registrar');
$choose = ['customer' => $owner->id, 'service' => $service->id, 'account' => $binding->serverId];
// Name and email search needs user access; every role can use the customer id, which shows no details.
same([], AdoptDomain::customerOptions($owner->email), 'No user access finds nothing by email');
same([], AdoptDomain::customerOptions($owner->first_name), 'No user access finds nothing by name');
same([$owner->id => 'Customer #'.$owner->id], AdoptDomain::customerOptions((string) $owner->id), 'No user access can still use the id');
Livewire::actingAs(staffUser([...$permissions, 'admin.users.view']));
expect(str_contains(AdoptDomain::customerOptions($owner->email)[$owner->id], $owner->email), 'User access finds the email');
Livewire::actingAs($staff);
// Accounts are found by name.
expect(str_contains(AdoptDomain::accountOptions()[$binding->serverId], (string) App\Models\Server::find($binding->serverId)->name), 'Account picker shows the server name');
// Picking a customer shows the email only to roles with user access, the same rule as the search box.
Livewire::actingAs(staffUser([Staff::VIEW, Staff::ADOPT_PREVIEW]))->test(AdoptDomain::class)->callAction('choose', data: $choose)->assertHasNoActionErrors()->assertSee('Customer #'.$owner->id)->assertDontSee($owner->email);
$withUsers = Livewire::actingAs(staffUser([...$permissions, 'admin.users.view']))->test(AdoptDomain::class)->callAction('choose', data: $choose)->assertHasNoActionErrors()->assertSee($owner->email);
same('Import example.com for '.$owner->email, $withUsers->instance()->confirmAction()->getModalHeading(), 'User access keeps the email in the confirmation');
Livewire::actingAs($staff);
$page->callAction('choose', data: $choose)->assertHasNoActionErrors()->assertSee('example.com')->assertSee('2. Check at the registrar')->assertDontSee($owner->email)->assertSee('Registrar account');
same('Import example.com for Customer #'.$owner->id,$page->instance()->confirmAction()->getModalHeading(),'Confirmation identifies the registration and customer first');
same(0, count($wire->calls), 'Choosing mapping performs no wire');
$page->callAction('readback', data: ['reason' => '<script>alert(1)</script> Verified native dedicated service', 'do_not_renew' => true])->assertHasNoActionErrors()
    ->assertSee('Checks passed')->assertSee('No renewal')->assertActionDisabled('confirm')
    ->assertSeeHtml('datetime="2027-10-20T06:14:00+00:00"')->assertSee('Valid until')->assertDontSee('Expiry (UTC)')->assertDontSeeText('2027-10-20T06:14')
    ->assertSee('import is off on this site');
$html = $page->html(); $a = decrypt($page->get('ticket'));
expect(!str_contains($html, '<script>alert(1)</script>'), 'Entered reason is escaped in the staff review');
foreach ([\Paymenter\Extensions\Servers\Domains\Holding\Adoption\AdoptionReader::digest($a), 'synthetic-secret', 'account-enom', 'provider_domain_id', 'account_fingerprint'] as $secret) { expect(!str_contains($html, $secret), 'Browser excludes private authority '.$secret); }
$page->callAction('confirm', data: ['verified' => true]); same(0, Domain::count(), 'Default off UI cannot confirm');
config(['domains.adoption.enabled' => true]);
$clock->time = $clock->time->modify('+120 seconds');
$page->call('$refresh')->assertActionDisabled('confirm'); $page->callAction('confirm', data: ['verified' => true]); same(0, Domain::count(), 'Stale POST rolls back');
$role = fn (array $p) => DB::table('roles')->where('id', $staff->role_id)->update(['permissions' => json_encode($p)]);
$role(array_values(array_diff($permissions, [Staff::ADOPT])));
$page->callAction('readback', data: ['reason' => 'Preview without adopt permission', 'do_not_renew' => true])->assertActionDisabled('confirm')
    ->assertSee('your role can check domains but not import them');
foreach (['admin.domains.manage', 'admin.services.update'] as $missing) {
    $role(array_values(array_diff($permissions, [$missing])));
    $page->callAction('readback', data: ['reason' => 'Preview without writer permission', 'do_not_renew' => true])->assertActionDisabled('confirm');
}
$page->callAction('confirm', data: ['verified' => true]); same(0, Domain::count(), 'Permission refusal rolls back');
$role($permissions);
$refused = new ReflectionMethod(AdoptDomain::class, 'refused');
foreach ([new RuntimeException('private-sink-detail'), new DomainException('private-sink-detail')] as $unknown) {
    $text = $refused->invoke(null, $unknown); expect(str_contains($text, "can't tell if the import finished") && !str_contains($text, 'private-sink-detail') && !str_contains($text, 'Nothing was changed'), 'Unmapped refusal is uncertain and hides exception text');
}
$page->callAction('readback', data: ['reason' => 'Rechecked after stale evidence', 'do_not_renew' => true])->assertHasNoActionErrors()->assertSee('Checks passed');

$failures = [];
\Illuminate\Support\Facades\Log::listen(static function ($event) use (&$failures): void {
    if ($event->message === 'Domains adoption action failed.') { $failures[] = $event->context; }
});
app()->instance(AdoptionCommit::class, new class {
    public function confirm(...$arguments): never { throw new RuntimeException('PRIVATE-confirmation-detail'); }
});
$page->callAction('confirm', data: ['verified' => true])->assertSee("can't tell if the import finished")->assertDontSee('PRIVATE-confirmation-detail');
same([['phase' => 'confirmation', 'exception_class' => RuntimeException::class, 'actor_id' => $staff->id,
    'service_id' => $service->id, 'server_id' => $binding->serverId]], $failures, 'Confirmation logs only class and safe IDs');
app()->instance(AdoptionCommit::class, $commit);
app()->instance(AdoptionReader::class, new class {
    public function preview(...$arguments): never { throw new RuntimeException('PRIVATE-preview-detail'); }
});
$page->callAction('readback', data: ['reason' => 'Check preview failure diagnostics'])->assertDontSee('PRIVATE-preview-detail');
same('preview_failed', $page->get('review')['code'], 'Preview keeps fixed browser refusal');
same(['phase' => 'preview', 'exception_class' => RuntimeException::class, 'actor_id' => $staff->id,
    'service_id' => $service->id, 'server_id' => $binding->serverId], $failures[1], 'Preview logs only class and safe IDs');
app()->instance(AdoptionReader::class, $reader);
$page->callAction('readback', data: ['reason' => 'Rechecked after diagnostic failures', 'do_not_renew' => true])->assertSee('Checks passed');
$calls = count($wire->calls); $money = scenarioMoney();
$page->mountAction('confirm');
$page->setActionData(['verified' => true])->callMountedAction()->assertHasNoActionErrors()->assertSee('Imported')->assertSee('Renewal off')->assertSee('Expires Oct 20, 2027')
    ->assertDontSee('Import not finished')->assertDontSee("can't tell if the import finished");
$d=Domain::sole();
same('adopted', $d->provenance, 'Wizard commits adoption');
same($d->id, $page->get('adoptedId'), 'Page receives the committed domain');
same(null, $page->get('refusal'), 'Adoption succeeds without refusal');
same(1, Domain::count(), 'Wizard uses real confirmer'); same($calls+4, count($wire->calls), 'Confirmation checks registrar again'); same($money, scenarioMoney(), 'Wizard no financial fabrication');
$observer=new DomainObservation($bindings,$clock,new AccountReadBudget($clock));
observationFixtureScheduler($observer,$clock,$fixturePorts)->tick(2);
same([$d->domain,true],[$d->fresh()->observation['facts']['name']??null,$d->fresh()->observation['facts']['owned']??null],'Ordinary discovery reads the holding imported by staff');
$page->assertActionHidden('confirm'); same(1, Domain::count(), 'Completed UI has no second confirm action');
DB::table('roles')->where('id', $staff->role_id)->update(['permissions' => json_encode([Staff::VIEW])]); $page->call('$refresh')->assertForbidden();
$nativeSuccessful = true; echo "Native adoption wizard, stale refusal, safe browser state and permission rechecks passed\n";
