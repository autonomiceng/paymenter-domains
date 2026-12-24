<?php
// Synthetic contact setup and operation claim integration; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/operation-row.php';
require_once __DIR__.'/Support/reserved-fixtures.php';
require __DIR__.'/Support/operation-fixture.php';
use Illuminate\Support\Facades\{Crypt, DB};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationEvent, Operations, OperationWriter};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\ContactSetup;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\ContactRecovery;

// Privileged fixture injection simulates retained/corrupt evidence, never a runtime editing API.
$inject = static function (Operation $op, array $changes): void {
    if (isset($changes['money_fault'])) { MoneyFacts::forge($op, $changes['money_fault']); return; }
    foreach (['payload', 'policy'] as $key) {
        if (array_key_exists($key, $changes)) { $changes[$key] = Crypt::encryptString(json_encode($changes[$key])); }
    }
    DB::table('domains_operations')->where('id', $op->id)->update($changes);
};
$holdLevels = [];
Operation::updating(static function ($op) use (&$holdLevels): void {
    if ($op->isDirty('safe_code') && $op->safe_code === 'contact_details_required') { $holdLevels[] = DB::transactionLevel(); }
});
foreach (['flags', 'registry', 'contacts', 'schema'] as $bad) {
    $op = $new(placeholderComFixtureName('unready-'.$bad.'-placeholder.com')); $payload = $op->payload;
    match ($bad) {
        'flags' => $payload['setup_required'] = true,
        'registry' => $payload['registry_supported'] = false,
        'contacts' => $payload['contacts']['registrant']['email_address'] = 'invalid',
        'schema' => $payload['registry_schema'] = [['name' => 'unsupported']],
    };
    $inject($op, ['payload' => $payload]); $before = $preflight->calls;
    $held = $assertNoSend($op);
    same($bad === 'schema' ? 'registry_details_unsupported' : 'contact_details_required', $held->safe_code, 'Contacts gate holds through recovery authority');
    same($before, $preflight->calls, 'Refused contacts never reach provider preflight');
    same([], $held->acquisitionAttempt()?->attempt() ?? [], 'Refused contacts acquire no claim or seal');
    same(null, $held->acquisitionAttemptFacts(), 'Refused contacts never claim an attempt');
    expect($held->acquisitionAttempt()?->claimFunding() === null && $held->acquisitionAttempt()?->sealFunding() === null, 'No finance grant evidence');
    same($payload, $held->payload, 'Refusal preserves frozen contact payload');
    if ($bad !== 'schema') {
        commerceReject(fn () => Operations::apply($held->fresh(), OperationEvent::Release, ['safe_code' => null]));
        $recovered = ContactRecovery::replace($user, $held->id, 'Owner revalidated contact details');
        same('queued', $recovered->state, 'Only audited recovery releases contact hold');
        $audit = ContactRecovery::readmissions($recovered); same(1, count($audit), 'One audited readmission');
        Operations::apply($recovered, OperationEvent::Note, ['policy' => $recovered->policy + ['finance_note' => 'preserved']]);
        same($audit, ContactRecovery::readmissions($recovered), 'Finance policy merge retains contact audit');
        // Both independent model callbacks must fire: contacts then immutable finance evidence.
        commerceReject(fn () => Operations::apply($recovered->fresh(), OperationEvent::Note, ['payload' => array_replace($recovered->payload, ['contacts' => []])]));
        $result = $engine->execute($recovered->id);
        same($audit, ContactRecovery::readmissions($result), 'Claim/seal/finish retain contact audit');
        same(false, DB::transaction(fn () => OperationWriter::at(new DateTimeImmutable)->recordContact($result->id, 'contact_readmission', ['reason' => 'rewritten'], 'contact_readmission:1')), 'A recorded readmission is never rewritten');
    }
}
expect($holdLevels !== [] && array_unique($holdLevels) === [1], 'Contact hold owns a fresh transaction after refused claim commits');
// Valid frozen contacts are revalidated at final seal even after a privileged out-of-band change.
$op = $new(placeholderComFixtureName('contacts-changed-before-seal-placeholder.com'));
$preflight->during = static function ($claimed) use ($inject): void {
    $payload = $claimed->payload; $payload['contacts']['tech']['phone'] = 'invalid';
    $inject($claimed, ['payload' => $payload]);
};
$result = $assertNoSend($op); $preflight->during = null;
same('seal_authority_invalid', $result->safe_code, 'Invalid postclaim contacts refuse final seal');
same('absent', ($result->acquisitionAttempt()?->attempt() ?? [])['seal'], 'Refused final seal never opens a grant');
// Real claimed and sealed rows cannot be readmitted even if somebody relabels them contact-held.
foreach ([false, true] as $seal) {
    $op = $new($seal ? 'contacts-sealed-recovery-placeholder.com' : 'contacts-claimed-recovery-placeholder.com');
    [$claimed, $domain, $binding] = $claims->claim($op->id);
    if ($seal) {
        $context = new Paymenter\Extensions\Servers\Domains\Data\RequestContext($binding,
            Paymenter\Extensions\Servers\Domains\Data\RequestOrigin::Background, $clock->now()->modify('+300 seconds'),
            new Paymenter\Extensions\Servers\Domains\Data\RequestBudget(10), $clock);
        $claims->seal($claimed, $preflight->inspect($claimed, $domain, $context), $clock->now());
    }
    $inject($op, ['state' => 'held', 'safe_code' => 'contact_details_required']);
    $bound = $op->fresh()->acquisitionAttemptFacts();
    commerceReject(fn () => ContactRecovery::hold($op->id));
    commerceReject(fn () => ContactRecovery::replace($user, $op->id, 'Cannot erase a finance claim'));
    expect($bound !== null && $op->fresh()->acquisitionAttemptFacts() == $bound, 'Refused contact recovery preserves the bound purchase attempt');
}
$base = $new(placeholderComFixtureName('contact-evidence-matrix-placeholder.com'));
$inject($base, ['state' => 'held', 'safe_code' => 'contact_details_required']);
$unsentRefusal = static function (callable $call): void {
    try { $call(); expect(false, 'Expected finance evidence refusal'); }
    catch (\DomainException $error) { same('This request is not proven unsent.', $error->getMessage(), 'Finance evidence is the actual refusal reason'); }
};
require_once __DIR__.'/Support/fixture-checkpoint.php';
$restore = nativeFixtureCheckpoint();
// Prove no independent peer/state/funding blocker before the injected evidence case.
same('queued', ContactRecovery::replace($user, $base->id, 'Evidence-free recovery control')->state, 'Evidence-free acquisition recovers');
$restore();
$inject($base, ['money_fault' => 'return-marker']);
$unsentRefusal(fn () => ContactRecovery::hold($base->id));
$unsentRefusal(fn () => ContactRecovery::replace($user, $base->id, 'Cannot readmit finance evidence'));
$restore();
same(0, DB::transactionLevel(), 'Integration leaves no transaction');
echo "Contact readiness, finance refusal matrix, independent guards and policy audit integration passed\n";
$nativeSuccessful = true;
