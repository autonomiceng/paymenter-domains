<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/renewal-execution.php';
require __DIR__.'/Support/staff-panel.php';
require __DIR__.'/Support/enom-wire.php';
require __DIR__.'/Support/WireLimit.php';
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ViewOperation;
use Illuminate\Support\Facades\{Cache, DB};
use Paymenter\Extensions\Servers\Domains\Catalogue\{Context, Cost, FeedObserved, Query};
use Paymenter\Extensions\Servers\Domains\Data\{CostUnit, Money};


// Native debt, funding, seal and completion need the existing financial fixture; a pure rule test cannot
// prove invoice totals, the final no-send boundary or preservation of an incurred charge discrepancy.
app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class, $clock);
staffPanel();

$review = static function ($d) use ($ports, $clock, $state): void {
    $state->bracket = '7.00';
    $b = \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id', $d->server_id)->sole());
    $q = new Query($b, ['com'], 'renew');
    $ports->apply(new FeedObserved($b, 'com', [new Cost('renew', 2, true, '14.0000', CostUnit::TermTotal,
        'enom_bulk_bucket_2', $clock->now(), $clock->now()->modify('+30 days'))]), $ports->readOffers($q, Context::Staff)[0]->revision);
    $choices = $GLOBALS['billing']->renewalChoices($d);
    same([1, 2], $choices['terms'], 'Normal owner panel offers Enom TEST two-year renewal');
    same('18.20', $choices['lines'][2]['total'], 'Two years at the selected bracket plus markup');
};
[$op, $d, $b, $invoice] = $makeRenewal(placeholderComFixtureName('multiyear-test-placeholder.com'), true, 2, beforeBill: $review);
same(['14.0000', '18.20'], [$op->policy['renewal']['cost_cap']['amount'], $op->amount], 'Freeze the bracket cost and owner total');
same($op->amount, $invoice->items()->sole()->price, 'Native invoice matches frozen customer total');
enomTestSite();
$accepted = new \Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalAcceptance($b, true, true, 25);
$admission = new \Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAdmission($authority, $renewBindings, $accepted, $clock);
$request = new \Paymenter\Extensions\Servers\Domains\Renewal\RenewalRequest($d->id, $d->authority_generation,
    $d->confirmed_revision, '2027-10-18', '456', 2, $op->operation_key);
$decision = $admission->check($request);
same(true, $decision->allowed(), 'Paid Enom TEST two-year debt admitted');
same('14.0000', $decision->cost->amount, 'Pre-send quote uses the selected renewal bracket');
Cache::flush(); [$engine, $writer] = $compose($b);
$state->fail = \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\ReadCommand::ProductPrice;
$writes = $state->writes;
$retry = $engine->run($op->id, $writer);
same(['queued', 'renewal_reads_unavailable', $writes], [$retry->state, $retry->safe_code, $state->writes],
    'A temporary bracket read failure leaves the paid renewal queued without sending');
$state->fail = null;
Cache::flush();
same('pending', $engine->run($op->id, $writer)->state, 'Paid two-year renewal sends at the unchanged bracket');
same(2, $state->lastWrite[1]['NumYears'], 'Extend sends two years');
config(['domains.enom_identity.environment' => null]);
[$op, $d, $b] = $makeRenewal(placeholderComFixtureName('multiyear-increase-placeholder.com'), true, 2, beforeBill: $review);
config(['domains.enom_identity.environment' => 'test']);
// The final executor repeats that read and compares the full quote with the saved ceiling.
Cache::flush(); [$engine, $writer] = $compose($b); $state->bracket = '7.01'; $writes = $state->writes;
same('held', $engine->run($op->id, $writer)->state, 'Two-year quote above saved ceiling is held');
same('renewal_cost_overrun', $op->fresh()->safe_code, 'Over-limit reason retained');
same($writes, $state->writes, 'No send above the saved limit');

// A captured incurred charge stays held, whether it exceeds only the quote or also the staff cap.
$staff = commerceUser();
$role = App\Models\Role::create(['name' => 'Synthetic funding', 'permissions' => ['admin.domains.manage', 'admin.domains.fund',
    'admin.domains.view', 'admin.domains.operations.resume_reads', 'admin.domains.operations.recheck']]);
$staff->update(['role_id' => $role->id]);
$unavailable = []; $unreadable = [];
foreach (['changed' => ['20.00', 'actual_charge_changed'], 'overrun' => ['14.00', 'actual_cost_overrun']] as $case => [$limit, $reason]) {
    config(['domains.enom_identity.environment' => null]);
    [$seed, $compDomain, $compBinding] = $makeRenewal(placeholderComFixtureName('multiyear-'.$case.'-placeholder.com'), false);
    MoneyFacts::retireUnpaid($seed, $clock);
    $clock->instant = new DateTimeImmutable('2027-09-27T12:00:00Z'); $review($compDomain);
    $comp = $cycles->complimentary($compDomain->id, $staff, 2, new Money($limit, 'USD'), 'staff_reviewed');
    same('0.00', $comp->amount, 'Complimentary two-year customer amount remains zero');
    $state->years = 2; $state->after = '2029-10-18'; $clock->instant = new DateTimeImmutable('2027-10-18T11:59:00Z'); Cache::flush();
    config(['domains.enom_identity.environment' => 'test']);
    [$compEngine, $compWriter, $compCompletion] = $compose($compBinding);
    same('pending', $compEngine->run($comp->id, $compWriter)->state, 'Staff two-year cap admits the same quote');
    same('14.0000', \Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAttempt::of($comp)->authorizedCost()?->amount, 'Two-year authorized send freezes the full quote');
    same(2, $state->lastWrite[1]['NumYears'], 'Ordinary Extend sends exactly two years');
    $state->expiry = '2029-10-18'; $state->charge = '16.01';
    $held = $compCompletion->run($comp->id);
    same('uncertain', $held->state, 'Actual charge above quote waits for staff');
    same([$reason, true], [$held->policy['renewal_execution']['reason'], $held->policy['renewal_execution']['staff_alert']], 'Incurred discrepancy retains its cap-specific reason');
    same($reason, $held->safe_code, 'Safe code agrees with captured charge reason');
    same(0, \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteMoney::compare('16.01', $held->cost['actual']['amount']), 'Actual charge is retained for staff');
    same('2027-10-18', $compDomain->fresh()->provider_expires_at->format('Y-m-d'), 'Discrepancy does not advance the accepted anchor');
    same(true, $compDomain->fresh()->renewal_policy['automatic_spend_paused'], 'Discrepancy pauses future spending');
    $before = $held->getRawOriginal(); $calls = count($state->calls); $writes = $state->writes;
    $state->fail = \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\ReadCommand::Order;
    $compCompletion->run($held->id); $compCompletion->run($held->id);
    same($calls, count($state->calls), 'Captured charge hold does not repeat provider reads');
    same($before, $held->fresh()->getRawOriginal(), 'Captured hold preserves reason, proof, polls and all operation state');
    $fresh = $held->fresh();
    same(1, $fresh->policy['renewal_polls'], 'Captured financial hold is below the normal read limit');
    app()->instance(\Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalCompletion::class, $compCompletion);
    \Illuminate\Support\Facades\Auth::setUser($staff);
    // Reproduce damaged encrypted storage of the captured proof row without changing the issued operation.
    $heldRow = DB::table('domains_operation_evidence')->where(['operation_id' => $held->id, 'kind' => 'held'])->first();
    DB::table('domains_operation_evidence')->where('id', $heldRow->id)->update(['evidence' => 'synthetic-unreadable-renewal-proof']);
    try {
        same(false, \Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestOffers::relevant('resume_reads', $held->fresh()),
            'Unreadable encrypted proof has no eligible read-resume action');
    } catch (\Illuminate\Contracts\Encryption\DecryptException) { $unreadable[] = $reason; }
    finally { DB::table('domains_operation_evidence')->where('id', $heldRow->id)->update(['evidence' => $heldRow->evidence]); }
    $page = Livewire::actingAs($staff)->test(ViewOperation::class, ['record' => $held->id]);
    // Keep both native cases running on red so the visibility failure names each financial reason.
    if (!$page->instance()->getAction('resume_reads')->isVisible() || $page->instance()->getAction('recheck')->isVisible()) {
        $unavailable[] = $reason; $state->fail = null; continue;
    }
    $page->assertActionVisible('resume_reads')->assertActionHidden('recheck')->assertSee('Check status');
    same('Check status', $page->instance()->getAction('resume_reads')->getLabel(), 'Visible Check status uses the audited resume path');
    $page->callAction('resume_reads')->assertNotified('Status checks restarted')->assertSee('Status checks restarted');
    same($calls, count($state->calls), 'Staff click schedules the existing bounded read without inline provider I/O');
    same(1, count($held->fresh()->policy['staff_actions']), 'Explicit read resume is audited once');
    same(['resume_reads', $staff->id], [$held->fresh()->policy['staff_actions'][0]['action'], $held->fresh()->policy['staff_actions'][0]['actor_id']], 'Real staff dispatch records the actor and resume action');
    same(['uncertain', $reason, true], [$held->fresh()->state, $held->fresh()->safe_code, $compDomain->fresh()->renewal_policy['automatic_spend_paused']], 'Staff resume retains the financial hold and spending pause');
    $state->fail = null;
    $again = $compCompletion->run($held->id);
    expect(count($state->calls) > $calls, 'Explicit audited resume permits one bounded read');
    same(['uncertain', $reason], [$again->state, $again->policy['renewal_execution']['reason']], 'Resumed proof returns to the same financial hold');
    same($writes, $state->writes, 'Automatic checks and audited resume never resend a renewal');
    $calls = count($state->calls); $compCompletion->run($held->id);
    same($calls, count($state->calls), 'The renewed charge hold stops automatic reads again');
    Livewire::actingAs($staff)->test(ViewOperation::class, ['record' => $held->id])
        ->assertActionVisible('resume_reads')->assertActionHidden('recheck')->assertSee('Check status');
}

same([], $unreadable, 'Unreadable renewal attempt must not break staff action evaluation: '.implode(', ', $unreadable));
same([], $unavailable, 'Captured holds need audited Check status below the poll limit: '.implode(', ', $unavailable));
// Renewals through the real exchange: a refusal before the Extend is proven unsent, and an Extend that reached the registrar is never sent again.
config(['domains.enom_test_sends_per_day' => 1000, 'domains.enom_test_sends_per_minute' => 100000]);
$renewal = static function (string $name) use ($makeRenewal, $bindings, $clock, $renewBindings, $authority): Closure {
    config(['domains.enom_identity.environment' => null]);
    [$op, , $binding] = $makeRenewal(placeholderComFixtureName($name));
    config(['domains.enom_identity.environment' => 'test']);
    $accepted = new \Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalAcceptance($binding, true, true, 25);
    $features = new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteFeatures(renewal: true);
    $factory = \Paymenter\Extensions\Servers\Domains\Registrars\Enom\RuntimeFactory::make($binding, $bindings, $clock, $features,
        new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteAcceptance($binding, catalogue: $GLOBALS['caps'] ?? null), $accepted,
        new \Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck(new \Paymenter\Extensions\Servers\Domains\Storefront\Search\Rdap(static fn () => null)),
        static fn () => ['uid' => 'account-enom', 'token' => 'synthetic-offline-token']);
    $wire = (new ReflectionFunction($factory))->getStaticVariables()['wire'];
    $engine = new \Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalExecution($renewBindings, $authority,
        new \Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAdmission($authority, $renewBindings, $accepted, $clock), $accepted, $features, $clock);
    $writer = new \Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RenewalWriter($binding, $features, $accepted, fn () => $engine,
        (new ReflectionMethod($wire, 'exchange'))->invoke($wire, 'renewal'));
    return static function () use ($engine, $writer, $op) {
        app()->instance(\Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime::class, new \Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime);
        app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\ReadLimiter::class, new WireLimit(1000));
        try { Cache::flush(); return $engine->run($op->id, $writer)->fresh(); }
        finally { app()->offsetUnset(\Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime::class); }
    };
};
$extends = static fn (): array => array_values(array_filter(array_column($GLOBALS['enomWire']['forms'], 'Command'), static fn ($c) => $c === 'Extend'));
$ack = static fn (array $p): string => '<interface-response><Command>'.$p['Command'].'</Command><ErrCount>0</ErrCount><Done>true</Done><RRPCode>200</RRPCode><OrderID>9002</OrderID></interface-response>';
$run = $renewal('renew-limit-write-placeholder.com');
\Paymenter\Extensions\Servers\Domains\Registrars\Enom\resetWire(['reply' => $ack]);
config(['domains.enom_test_sends_per_day' => \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\TestReservationPolicy::usage('account-enom')['day']]);
$limitOp = $run();
same([[], 'held', 'renewal_definitely_unsent', 'definitely_unsent'], [$extends(), $limitOp->state, $limitOp->safe_code, renewalAttempt($limitOp)?->sendState()?->value],
    'An Extend the send limit refuses never reaches the registrar and is held as proven unsent');
expect($limitOp->policy['renewal_execution']['refundable_later'] ?? false, 'The paid unsent renewal can be refunded');
$run(); same([], $extends(), 'A held unsent renewal never sends on its own');
config(['domains.enom_test_sends_per_day' => 1000]);
$run = $renewal('renew-sent-then-threw-placeholder.com');
\Paymenter\Extensions\Servers\Domains\Registrars\Enom\resetWire(['reply' => $ack,
    'during' => static function (array $p): void { if ($p['Command'] === 'Extend') { throw new \Illuminate\Database\QueryException('sqlite', 'select 1', [], new PDOException('Synthetic lock timeout')); } }]);
$sentOp = $run();
same([['Extend'], 'uncertain', 'possibly_sent'], [$extends(), $sentOp->state, renewalAttempt($sentOp)?->sendState()?->value], 'An Extend that reached the registrar and then threw stays uncertain');
$run(); same(['Extend'], $extends(), 'request.never-twice: A renewal that may have been sent is never sent again.');
echo "Enom TEST multiyear native: ok\n";
$nativeSuccessful = true;
