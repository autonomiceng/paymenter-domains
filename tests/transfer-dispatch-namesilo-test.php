<?php
// Enom 444f31c request-gates/provider-disposition/transfer-codes; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Money\Returns\RefundProof;
use Paymenter\Extensions\Servers\Domains\Operations\Work\BalanceRetries;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationClaims, ProfileAttempt};
use Paymenter\Extensions\Servers\Domains\Presentation\StaffTime;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;

$fixtureRetainedTransfer = true;
require __DIR__.'/Support/transfer-dispatch-fixture.php';
$assertTransferGuards(1);
$assertTransferDispatch(1);
$assertTransferRefused(1);
// A contact read with no reply retries by itself on the read schedule, then sends without staff.
$op = $newTransfer(placeholderComFixtureName('transfer-contact-read-retry-placeholder.com'), 1);
$makeTransfer(1); $state->calls = []; $state->mode = ''; $state->contactReadLost = true;
$held = $engine->execute($op->id); $state->contactReadLost = false;
same(['held', 'registrar_read_failed', ['step' => 'contact', 'cause' => 'no_reply']],
    [$held->state, $held->safe_code, $held->policy['read_failure'] ?? null], 'A lost contact read holds as a failed check');
expect(BalanceRetries::pending($held), 'The failed contact read waits on the automatic retry');
$clock->instant = $clock->now()->modify('+900 seconds');
expect($claims->readmitBalance($op->id), 'The due retry goes back to the queue with no staff action');
$makeTransfer(1); $sent = $engine->execute($op->id);
same('pending', $sent->state, 'The retried transfer is sent');
same(['contactAdd', 'contactList', 'contactList', 'transferDomain'], $state->calls, 'One contact, read again, then one transfer');
expect(!isset($sent->policy['staff_actions']), 'No staff action was needed');
// A saved contact from the original claim still binds an unsent refund after clearing the transfer code.
$op = $newTransfer(placeholderComFixtureName('transfer-saved-contact-return-placeholder.com'), 1);
$makeTransfer(1);
$state->funds = '1.00';
$held = $engine->execute($op->id);
same(['held', 'registrar_balance_insufficient'], [$held->state, $held->safe_code], 'The transfer remains unsent and refundable');
$profile = ProfileAttempt::load($held->id);
same(['verified', $held->acquisitionAttempt()->claimKey(), OperationClaims::payloadDigest($held)],
    [$profile->state(), $profile->parentClaim, $profile->payloadDigest], 'The durable contact binds the held transfer claim');
$role = App\Models\Role::create(['name' => 'Transfer returns', 'permissions' => ['admin.domains.manage', 'admin.invoices.update']]);
$staff = commerceUser();
$staff->update(['role_id' => $role->id]);
same(['amount' => $held->amount, 'currency' => 'USD'], $refunds->refundHeld($staff, $held->id, 'customer_cancelled'),
    'The saved contact still allows one exact refund');
$closed = $held->fresh();
expect(!array_key_exists('epp', $closed->payload), 'An unsent closure with a saved contact clears the code');
same($profile->payloadDigest, ProfileAttempt::load($closed->id)->payloadDigest, 'Closure preserves the original contact binding');
same(null, $refunds->creditRejected($closed->id), 'Replay cannot refund a second time');
$claim = DB::table('domains_operation_evidence')->where(['operation_id' => $closed->id, 'kind' => 'claim'])
    ->whereIn('attempt_id', DB::table('domains_operation_attempts')->where('ordinal', 1)->whereIn('step_id',
        DB::table('domains_operation_steps')->where(['operation_id' => $closed->id, 'step_type' => 'contact_profile'])->select('id'))->select('id'));
$binding = json_decode(Illuminate\Support\Facades\Crypt::decryptString($claim->value('evidence')), true);
$claim->update(['evidence' => Illuminate\Support\Facades\Crypt::encryptString(json_encode([...$binding, 'payload_digest' => str_repeat('0', 64)]))]);
commerceReject(fn () => RefundProof::requireUnsent($closed, $closed->domain));
// A transfer on its daily read retry: staff can still cancel it, and the auth code deadline still ends it. Neither later wake sends.
$at = static function (DateTimeImmutable $instant) use ($clock, $ports): void {
    $clock->instant = $instant; Carbon\Carbon::setTestNow($instant); Carbon\CarbonImmutable::setTestNow($instant); Illuminate\Support\Facades\Cache::flush();
    activeCommerceFacts($instant, $instant->modify('+3 days'), $ports); activeCommerceCostObservations($instant, $instant->modify('+3 days'), $ports);
};
$due = static fn ($op) => Paymenter\Extensions\Servers\Domains\Operations\Authority\AcquisitionResult::continuation($op->fresh())?->dueAt;
// One automatic retry, then the saved count skips to the last quick try; the next failure at $last schedules the daily retry.
$toDaily = static function (string $name, ?Closure $last = null) use ($newTransfer, $makeTransfer, $state, &$engine, $claims, $clock, $at, $due): Paymenter\Extensions\Servers\Domains\Models\Operation {
    $op = $newTransfer(placeholderComFixtureName($name), 1); $makeTransfer(1); $state->mode = ''; $state->contactReadLost = true;
    $engine->execute($op->id);
    foreach ([0, 1] as $try) {
        if ($try === 1) {
            $row = $op->fresh(); $policy = $row->policy; $policy['read_retries'] = BalanceRetries::READ_LIMIT - 1; $row->policy = $policy;
            DB::table('domains_operations')->where('id', $op->id)->update(['policy' => $row->getAttributes()['policy']]);
        }
        $at($try === 1 && $last ? $last($op) : $clock->now()->setTimestamp($due($op)));
        expect($claims->readmitBalance($op->id), $name.': retry '.($try + 1).' goes back by itself'); $makeTransfer(1); $engine->execute($op->id);
    }
    same(['held', 'registrar_read_failed', $clock->now()->getTimestamp() + BalanceRetries::DAILY_WAIT], [$op->fresh()->state, $op->fresh()->safe_code, $due($op)], $name.': the read retries daily');
    $state->contactReadLost = false; $state->calls = [];
    return $op;
};
$daily = $toDaily('transfer-daily-cancel-placeholder.com');
same(['amount' => $daily->amount, 'currency' => 'USD'], $refunds->refundHeld($staff, $daily->id, 'customer_cancelled'), 'Staff cancel a transfer on its daily read retry');
$credits = App\Models\Credit::where('user_id', $daily->domain->user_id)->sum('amount');
$at($clock->now()->modify('+'.BalanceRetries::DAILY_WAIT.' seconds'));
expect(!$claims->readmitBalance($daily->id), 'The cancelled transfer has no later wake');
same(['rejected', [], $credits], [$daily->fresh()->state, $state->calls, App\Models\Credit::where('user_id', $daily->domain->user_id)->sum('amount')], 'A cancelled transfer sends nothing and is refunded once');
// The last quick try fails half a day before the auth code deadline, so its daily wake lands after it.
$late = $toDaily('transfer-daily-cutoff-placeholder.com', static fn ($op) => TransferInputs::deadline($op->fresh(), $clock->now())->modify('-12 hours'));
$cutoff = TransferInputs::deadline($late->fresh(), $clock->now())->getTimestamp();
$viewer = commerceUser(); $viewer->update(['role_id' => App\Models\Role::create(['name' => 'Transfer reads', 'permissions' => [Paymenter\Extensions\Servers\Domains\Staff\Access\Staff::VIEW, 'admin.domains.manage']])->id]);
Illuminate\Support\Facades\Auth::setUser($viewer); $notice = RequestFacts::notice($late->fresh());
same(null, $notice['next_try'] ?? null, 'No next try is promised past the auth code deadline');
foreach ([$notice['title'] ?? '', (string) RequestFacts::reason($late->fresh())] as $words) {
    expect(!str_contains($words, StaffTime::at($cutoff)) && !str_contains($words, StaffTime::at($due($late))), 'The detail and the list predict nothing past the deadline');
}
$at($clock->now()->setTimestamp($due($late)));
expect(!$claims->readmitBalance($late->id), 'The wake after the deadline does not readmit the transfer');
same(['held', 'transfer_setup_review_required', false, []], [$late->fresh()->state, $late->fresh()->safe_code, BalanceRetries::pending($late->fresh()), $state->calls],
    'The deadline ends the daily retry with nothing sent');
$notice = RequestFacts::notice($late->fresh());
same(['Auth code deadline passed.', 'refund', 'Auth code deadline passed. Cancel and refund.'], [$notice['title'] ?? null, $notice['action'] ?? null, RequestFacts::reason($late->fresh())],
    'The detail and the list show the auth code deadline and its cancel step, not the setup review');
echo "NameSilo transfer one-use dispatch and uncertainty passed.\n"; $nativeSuccessful=true;
