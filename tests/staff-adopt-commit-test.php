<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/adoption-confirm.php';
use Livewire\Livewire;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\AdoptDomain;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Staff;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\Adoption\RefusalCode;
use Paymenter\Extensions\Servers\Domains\Models\{Domain};
use Paymenter\Extensions\Servers\Domains\Holding\Adoption\{AdoptionCommit, AdoptionEnrollment, AdoptionReader, AdoptionRefused};
extract(adoptionCommitFixture()); staffPanel();
app()->instance(AdoptionReader::class, $reader); app()->instance(AdoptionCommit::class, $commit); app()->instance(Clock::class, $clock);
$viewOnly = staffUser([Staff::VIEW]); Livewire::actingAs($viewOnly)->test(AdoptDomain::class)->assertForbidden();
config(['domains.adoption.enabled' => false]);
$page = Livewire::actingAs($staff)->test(AdoptDomain::class)->assertSuccessful();
foreach (['A0:', 'Scenario baseline', 'Provider contract', 'Before activation', 'enrollment is retained'] as $jargon) { expect(!str_contains($page->html(), $jargon), 'Staff checklist has no internal jargon '.$jargon); }
$page->assertSee('Registrar account')->assertDontSee('Proof account');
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
// A service that cannot be imported is a form error, not an error page, and the page keeps working.
$service->properties()->where('key', 'domain')->update(['key' => 'domain_off']);
$page->callAction('choose', data: $choose)->assertHasActionErrors(['service'])->assertSuccessful(); $page->unmountAction();
$service->properties()->where('key', 'domain_off')->update(['key' => 'domain']);
$elsewhere = App\Models\Server::create(['name' => 'Other registrar', 'extension' => 'Domains', 'type' => 'server']);
$ownServer = $service->product->server_id; DB::table('products')->where('id', $service->product_id)->update(['server_id' => $elsewhere->id]);
$page->callAction('choose', data: $choose)->assertHasActionErrors(['service'])->assertSuccessful(); $page->unmountAction();
DB::table('products')->where('id', $service->product_id)->update(['server_id' => $ownServer]);
same([], $page->get('target'), 'A refused service selects nothing');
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
// Invalid reasons stay in the form and preserve the previous successful preview.
$previewResolutions = 0;
app()->beforeResolving(AdoptionReader::class, static function () use (&$previewResolutions): void { $previewResolutions++; });
same($reader, app(AdoptionReader::class), 'Resolution probe uses the real preview reader');
same(1, $previewResolutions, 'Resolution probe observes a real reader lookup');
$previewResolutions = 0;
$previousPreview = [$page->get('review'), $page->get('ticket'), $page->get('reason')];
$previousEvidence = [Domain::count(), count($wire->calls)];
expect($previousPreview[1] !== null && $previousPreview[0]['code'] === 'ready', 'A successful preview exists before invalid input');
foreach (["Verified\u{2028}customer", "Verified\u{2029}customer", "Verified\tcustomer", "Verified\x7fcustomer"] as $badReason) {
    $page->callAction('readback', data: ['reason' => $badReason])->assertHasActionErrors(['reason' => 'regex']);
    same($previousPreview, [$page->get('review'), $page->get('ticket'), $page->get('reason')], 'Reason field error preserves the previous preview');
    same(0, $previewResolutions, 'Reason field error prevents even resolving the preview reader');
    same($previousEvidence, [Domain::count(), count($wire->calls)], 'Invalid reason reads no registrar and creates no preview');
    $page->unmountAction();
}
$html = $page->html(); $a = decrypt($page->get('ticket'));
expect(!str_contains($html, '<script>alert(1)</script>'), 'Entered reason is escaped in the staff review');
foreach ([\Paymenter\Extensions\Servers\Domains\Holding\Adoption\AdoptionReader::digest($a), 'synthetic-secret', 'account-enom', 'provider_domain_id', 'account_fingerprint'] as $secret) { expect(!str_contains($html, $secret), 'Browser excludes private authority '.$secret); }
$page->callAction('confirm', data: ['verified' => true]); same(0, Domain::count(), 'Default off UI cannot confirm');
foreach ([str_repeat('é',501), '   ', "invalid\xff"] as $badReason) {
    $denied=false; try { new \Paymenter\Extensions\Servers\Domains\Data\Adoption\StaffContext($staff->id,$badReason); } catch (InvalidArgumentException) { $denied=true; }
    expect($denied,'Import reason rejects overlong, blank and malformed input');
}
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
// Every typed code has staff text independent of the exception's diagnostic message.
$refused = new ReflectionMethod(AdoptDomain::class, 'refused');
$pageSource = array_slice(file($refused->getFileName()), $refused->getStartLine() - 1, $refused->getEndLine() - $refused->getStartLine() + 1);
expect(!str_contains(implode('', $pageSource), 'getMessage'), 'Page never reads exception messages to select refusal text');
$diagnostic = new ReflectionProperty(Exception::class, 'message');
foreach (RefusalCode::cases() as $code) {
    [$message, $sentence] = match ($code) {
        RefusalCode::VerificationChanged => ['Details changed or expired. Check the domain again.', 'the check expired or a detail changed'],
        RefusalCode::RequestChanged => ['Import request changed. Check the domain again.', 'the check expired or a detail changed'],
        RefusalCode::Permission => ["You don't have permission to import domains.", 'missing a permission'],
        RefusalCode::ResultReview => ['Import result needs a check.', 'do not match this check'],
        RefusalCode::IdentityReview => ['Domain records need a check.', 'do not match this check'],
        RefusalCode::HoldingReview => ['Domain records need a check.', 'do not match this check'],
        RefusalCode::Disabled => ['Import is off on this site.', 'import is off on this site'],
    };
    $error = new AdoptionRefused($code); same($message, $error->getMessage(), 'Original diagnostic preserved '.$code->value);
    $text = $refused->invoke(null, $error);
    expect(str_contains($text, $sentence) && str_contains($text, 'Nothing was changed or charged'), 'Every refusal code has staff text '.$code->value);
    $diagnostic->setValue($error, 'private-diagnostic-changed');
    same($text, $refused->invoke(null, $error), 'Diagnostic wording cannot change staff outcome '.$code->value);
    expect(str_contains($refused->invoke(null, new DomainException($message)), "can't tell if the import finished"), 'Untyped matching text never claims refusal '.$code->value);
}
foreach ([new RuntimeException('private-sink-detail'), new DomainException('private-sink-detail')] as $unknown) {
    $text = $refused->invoke(null, $unknown); expect(str_contains($text, "can't tell if the import finished") && !str_contains($text, 'private-sink-detail') && !str_contains($text, 'Nothing was changed'), 'Unmapped refusal is uncertain and hides exception text');
}
$when = new ReflectionMethod(AdoptDomain::class, 'when');
// Plain text names the staff zone; on the page an instant is a moment the browser shows in the viewer's zone.
$expiry = \Paymenter\Extensions\Servers\Domains\Presentation\StaffTime::at((new DateTimeImmutable('2027-10-20T06:14:00Z'))->getTimestamp()); // One instant, whatever offset it was stored with.
// A calendar date reads as its stored day whatever the viewer's zone: the shown text parses back to 2027-10-20.
$zoneBefore = config('domains.time_zone');
foreach (['Pacific/Kiritimati', 'Pacific/Pago_Pago', 'UTC'] as $zone) {
    config(['domains.time_zone' => $zone]); $shownDay = date_parse((string) $when->invoke(null, '2027-10-20', true));
    same([2027, 10, 20], [$shownDay['year'], $shownDay['month'], $shownDay['day']], 'A calendar date keeps its day for a viewer in '.$zone);
}
config(['domains.time_zone' => $zoneBefore]);
foreach (['2027-10-20T08:14:00+02:00' => $expiry, '2027-10-20T06:14:00Z' => $expiry, '' => 'Unconfirmed', 'not-a-date' => 'Unconfirmed'] as $raw => $shown) { same($shown, $when->invoke(null, $raw, true), 'Staff date '.$raw); }
expect(str_contains((string) $when->invoke(null, '2027-10-20T08:14:00+02:00'), 'datetime="2027-10-20T06:14:00+00:00"'), 'A page instant carries its moment');
same('Unconfirmed', $when->invoke(null, null), 'Missing staff date');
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
$page->mountAction('confirm'); expect(str_contains((string) $page->instance()->getMountedAction()->getModalDescription(), $expiry), 'Confirm modal reads the expiry instant in the named staff zone');
// The own-class container seam injects a postcommit enrollment failure without changing native services.
$enrollment = new class {
    public array $ids = [];
    public ?int $transactionLevel = null;
    public ?string $state = null;
    public function repair(int $id): void
    {
        $this->ids[] = $id;
        $this->transactionLevel = DB::transactionLevel();
        $this->state = Domain::findOrFail($id)->provenance;
        throw new RuntimeException('private-enrollment-failure');
    }
};
$clockSeen = null;
app()->bind(AdoptionEnrollment::class, static function ($app, array $parameters) use (&$clockSeen, $enrollment) {
    $clockSeen = $parameters['clock']; return $enrollment;
});
$handler = new class extends \Monolog\Handler\AbstractHandler {
    public array $warnings = [];
    public function handle(\Monolog\LogRecord $record): bool
    {
        if ($record->message !== 'Adoption enrollment deferred.') { return false; }
        $this->warnings[] = $record->context;
        throw new RuntimeException('private-logger-failure');
    }
};
$logger = logger()->getLogger(); $logger->pushHandler($handler);
try {
    $page->setActionData(['verified' => true])->callMountedAction()->assertHasNoActionErrors()->assertSee('Imported')->assertSee('Renewal off')->assertSee('Expires Oct 20, 2027')
        ->assertDontSee('Import not finished')->assertDontSee("can't tell if the import finished")->assertDontSee('private-enrollment-failure')->assertDontSee('private-logger-failure');
} finally { $logger->popHandler(); app()->offsetUnset(AdoptionEnrollment::class); }
same([Domain::sole()->id], $enrollment->ids, 'Failing enrollment was invoked for the committed holding');
same(0, $enrollment->transactionLevel, 'Enrollment runs after the adoption transaction');
same('adopted', $enrollment->state, 'Adoption is durable before enrollment fails');
same($clock, $clockSeen, 'Container enrollment retains the confirmer clock');
same([['domain_id' => Domain::sole()->id, 'exception_class' => RuntimeException::class]], $handler->warnings, 'Failed warning contains only safe identifiers');
same('adopted', Domain::sole()->provenance, 'Double failure retains committed adoption');
same(Domain::sole()->id, $page->get('adoptedId'), 'Page receives the committed domain despite double failure');
same(null, $page->get('refusal'), 'Double failure is the adopted outcome, never a refusal');
same(1, Domain::count(), 'Wizard uses real confirmer'); same($calls+4, count($wire->calls), 'Confirmation checks registrar again'); same($money, scenarioMoney(), 'Wizard no financial fabrication');
$page->assertActionHidden('confirm'); same(1, Domain::count(), 'Completed UI has no second confirm action');
DB::table('roles')->where('id', $staff->role_id)->update(['permissions' => json_encode([Staff::VIEW])]); $page->call('$refresh')->assertForbidden();
$nativeSuccessful = true; echo "Native adoption wizard, stale refusal, safe browser state and permission rechecks passed\n";
