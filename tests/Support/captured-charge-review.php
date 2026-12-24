<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/renewal-execution.php';
require __DIR__.'/staff-panel.php';require __DIR__.'/renewal-runtime.php';
require_once __DIR__.'/fixture-cases.php';
use App\Models\Invoice;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ViewOperation;
use Illuminate\Support\Facades\{Cache, Crypt, DB, Queue};
use Paymenter\Extensions\Servers\Domains\Catalogue\{Context, Cost, FeedObserved, OfferState, Query, TermSupport};
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Action, CostUnit, Environment, Money};
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\CapturedChargeReview;
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeDispatch;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, HistoryAcceptances};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\HistoryAcceptance;
use Paymenter\Extensions\Servers\Domains\Jobs\RunOperation;
use Paymenter\Extensions\Servers\Domains\Models\Tld;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\ReadCommand;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalCompletion;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperations;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingAnchor;

// Native debt, funding, seal and completion need the existing financial fixture; a pure rule test cannot
// prove invoice totals, the final no-send boundary or preservation of an incurred charge discrepancy.
app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class, $clock);
staffPanel();

$review = static function ($d) use ($ports, $clock): void {
    $t = Tld::where('server_id', $d->server_id)->where('tld', 'com')->sole();
    $b = \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id', $d->server_id)->sole());
    $q = new Query($b, ['com'], 'renew');
    $ports->apply(new FeedObserved($b, 'com', [new Cost('renew', 2, true, '16.0000', CostUnit::TermTotal,
        'enom_bulk_bucket_2', $clock->now(), $clock->now()->modify('+30 days'))]), $ports->readOffers($q, Context::Staff)[0]->revision);
    $choices = $GLOBALS['billing']->renewalChoices($d);
    same([1, 2], $choices['terms'], 'Normal owner panel offers reviewed Enom TEST two-year renewal');
    same(\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::total($choices['lines'][1]['total'], 2), $choices['lines'][2]['total'], 'Panel charges twice annual sell price');
};

config(['domains.enom_identity.environment'=>'test','domains.enom_catalogue.enabled'=>true,'domains.enom_writes.renewal'=>true]);
$rights=['admin.domains.view','admin.domains.costs','admin.domains.manage','admin.domains.fund','admin.invoices.update','admin.domains.operations.resume_reads','admin.domains.operations.recheck','admin.domains.operations.approve_charge'];
$staff = staffUser($rights);
$role = $staff->role;
$chargeCases = ['changed' => ['20.00', 'actual_charge_changed'], 'overrun' => ['16.00', 'actual_cost_overrun']];
$cases = [];
foreach ($capturedCase === 'captured' ? $chargeCases : [] as $case => [$limit, $reason]) {
    $cases[$case] = static function () use ($case, $limit, $reason, $bindings, $clock, $makeRenewal, $cycles, $review,
        $staff, $state, $compose, $renewBindings, $renewalRuntime, $role, $rights): void {
        app()->instance(AccountBindings::class, $bindings);
        config(['domains.enom_identity.environment' => null]);
        [$seed, $domain, $binding] = $makeRenewal(placeholderComFixtureName('captured-'.$case.'-placeholder.com'), false);
        $cycles->retireUnpaid($seed->id);
        $clock->instant = new DateTimeImmutable('2027-09-27T12:00:00Z');
        $review($domain);
        $op = $cycles->complimentary($domain->id, $staff, 2, new Money($limit, 'USD'), 'staff_reviewed');
        $invoiceCount = Invoice::count();
        $state->years = 2;
        $state->after = '2029-10-18';
        $state->charge = '16.01';
        $state->fail = null;
        $clock->instant = new DateTimeImmutable('2027-10-18T11:59:00Z');
        Cache::flush();
        config(['domains.enom_identity.environment' => 'test']);

        [$engine, $writer, $completion] = $compose($binding);
        $writes = $state->writes + 1;
        same('pending', $engine->run($op->id, $writer)->state, 'The native two-year send is pending confirmation');
        same([$writes, 'Extend', 2], [$state->writes, $state->lastWrite[0], $state->lastWrite[1]['NumYears']],
            'The renewal sends exactly one two-year Extend to the offline registrar');
        $state->expiry = '2029-10-18';
        $changedCharge = $case === 'changed';
        // The changed-charge proof records the registrar auto-renew correction.
        $state->auto = $changedCharge ? '1' : '0';
        $held = $completion->run($op->id);
        same(['uncertain', $reason, '2027-10-18', true],
            [$held->state, $held->safe_code, $domain->fresh()->provider_expires_at->format('Y-m-d'),
                $domain->fresh()->renewal_policy['automatic_spend_paused']],
            'The captured charge keeps the old expiry and pauses spending for its specific hold reason');
        $heldAttempt = renewalAttempt($held);
        $heldProof = $heldAttempt?->readProof();
        $charge = ['amount' => '16.01', 'currency' => 'USD'];
        same([true, 'captured_order', $charge, $charge, $changedCharge ? ['auto_renew'] : []],
            [$heldAttempt?->heldForReview(), $heldProof['source'] ?? null, $heldProof['charge'] ?? null,
                $held->cost['actual'] ?? null, $heldProof['observed_corrections'] ?? null],
            'The sealed attempt freezes the exact registrar charge and observed corrections');
        $record = renewalRecord($held);
        $rawCost = $held->getRawOriginal('cost');
        app()->instance(RenewalCompletion::class, $completion);
        app()->instance(AccountBindings::class, $renewBindings);
        $staffOperations = new StaffOperations($clock);
        $ticketFor = static fn (string $action) => StaffOperationReview::ticket($staff->id, $domain->id, $op->id,
            $action, StaffOperationReview::stamp($op->fresh(), $domain->fresh()), $clock);

        if ($changedCharge) {
            $work = $renewalRuntime($binding, $engine, $writer, $completion);
            $observe = static function () use ($work, $op): void {
                app(RuntimeDispatch::class)->enqueue($op->id, true);
                Queue::assertPushed(RunOperation::class, fn ($job) => $job->operationId === $op->id);
                (new RunOperation($op->id))->handle($work);
            };
            $calls = count($state->calls);
            $page = Livewire::actingAs($staff)->test(ViewOperation::class, ['record' => $op->id]);
            $page->assertActionVisible('resume_reads')->callAction('resume_reads')->assertNotified('Status checks restarted');
            same($calls, count($state->calls), 'Audited action makes no inline provider request');
            same('recheck', \Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts::notice($op->fresh())['action'] ?? null,
                'A queued audited read offers Check status');
            Livewire::actingAs($staff)->test(ViewOperation::class, ['record' => $op->id])
                ->assertActionVisible('recheck')->assertActionHidden('resume_reads');

            $state->charge = '16.02';
            // The read permission is already consumed when a competing worker starts.
            $state->during = static function () use ($completion, $op, $state): void {
                $calls = count($state->calls);
                $completion->run($op->id);
                same($calls, count($state->calls), 'A concurrent worker cannot consume the same resume');
            };
            $observe();
            $fresh = $op->fresh();
            $observations = $fresh->policy['captured_charge_observations'] ?? [];
            same([1, '16.02'], [count($observations), $observations[0]['proof']['charge']['amount'] ?? null],
                'The different charge is separately retained');
            same([$record, $rawCost, $held->cost, $held->amount],
                [renewalRecord($fresh), $fresh->getRawOriginal('cost'), $fresh->cost, $fresh->amount],
                'The different charge leaves the sealed proof and customer amount intact');
            same(['uncertain', $reason, '2027-10-18', true],
                [$fresh->state, $fresh->safe_code, $domain->fresh()->provider_expires_at->format('Y-m-d'),
                    $domain->fresh()->renewal_policy['automatic_spend_paused']],
                'The different charge keeps the financial hold, expiry and spending pause');
            $calls = count($state->calls);
            $completion->run($op->id);
            same($calls, count($state->calls), 'Automatic reads stop after the one resumed observation');

            $page = Livewire::actingAs($staff)->test(ViewOperation::class, ['record' => $op->id]);
            $page->assertActionHidden('approve_charge');
            // A failed read consumes its permission and leaves no proof.
            $page->callAction('resume_reads');
            $state->fail = ReadCommand::Order;
            $observe();
            $state->fail = null;
            same(null, $op->fresh()->policy['captured_charge_observations'][1]['proof'] ?? null, 'Unavailable read retains no invented proof');
            $calls = count($state->calls);
            $completion->run($op->id);
            same($calls, count($state->calls), 'Failed one-read permission stays consumed');

            // Check status takes the matching read before the delayed job runs.
            $state->charge = '16.01';
            $state->auto = '0';
            $resumed = Livewire::actingAs($staff)->test(ViewOperation::class, ['record' => $op->id])->callAction('resume_reads');
            $calls = count($state->calls);
            $resumed->assertActionVisible('recheck')->callAction('recheck');
            expect(count($state->calls) > $calls, 'Check status reads the original order');
            $calls = count($state->calls);
            $observe();
            same($calls, count($state->calls), 'The delayed queued read finds the audited read already used');

            $fresh = $op->fresh();
            same(3, count($fresh->policy['captured_charge_observations']), 'Each audited read has one retained outcome');
            $row = $fresh->policy['captured_charge_observations'][2];
            same([$staff->id, $fresh->operation_key, $fresh->account_fingerprint], [$row['actor_id'], $row['operation_key'], $row['fingerprint']],
                'Observation binds the audited actor and current original attempt');
            $domain->refresh()->update(['renewal_policy' => [...$domain->renewal_policy, 'owner_auto_renew' => false]]);
            same([], $row['proof']['observed_corrections'], 'The matching read saw auto-renew Off');

            // Current permission loss is checked at submit.
            $page = Livewire::actingAs($staff)->test(ViewOperation::class, ['record' => $op->id])->assertActionVisible('approve_charge');
            $page->mountAction('approve_charge')->setActionData(['reason' => 'Review the same incurred registrar charge']);
            $before = [$fresh->getRawOriginal(), $domain->fresh()->getRawOriginal()];
            $role->update(['permissions' => array_values(array_diff($rights, ['admin.domains.costs']))]);
            $page->callMountedAction();
            same($before, [$op->fresh()->getRawOriginal(), $domain->fresh()->getRawOriginal()], 'Revoked cost access cannot approve');
            Livewire::actingAs($staff)->test(ViewOperation::class, ['record' => $op->id])
                ->assertActionHidden('approve_charge')->assertDontSee('16.01')->assertDontSee('16.02');
            $role->update(['permissions' => $rights]);

            // Approval requires its own permission, even with a current ticket and matching proof.
            $role->update(['permissions' => array_values(array_diff($rights, ['admin.domains.operations.approve_charge']))]);
            Livewire::actingAs($staff)->test(ViewOperation::class, ['record' => $op->id])->assertActionHidden('approve_charge');
            $before = [$op->fresh()->getRawOriginal(), $domain->fresh()->getRawOriginal()];
            try {
                $staffOperations->run($staff, $domain->id, $op->id, 'approve_charge', $ticketFor('approve_charge'), 'Approve without the approval permission');
                expect(false, 'Missing approval permission must refuse');
            } catch (DomainException $refused) {
                same("You don't have permission to do this.", $refused->getMessage(), 'Refused for the missing approval permission');
            }
            same($before, [$op->fresh()->getRawOriginal(), $domain->fresh()->getRawOriginal()], 'Missing approval permission changes nothing');
            $role->update(['permissions' => $rights]);
            expect(CapturedChargeReview::approvable($op->fresh()), 'The same proof stays approvable for permitted staff');

            // A database error during proof checking reaches the staff command.
            $broken = 1;
            DB::listen(static function ($query) use (&$broken): void {
                if ($broken < 1 || !collect(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS))->contains(fn ($frame) => ($frame['function'] ?? '') === 'approvable')) {
                    return;
                }
                $broken--;
                $cause = new PDOException('Synthetic connection loss');
                $cause->errorInfo = ['HY000', 2006, 'Synthetic'];
                throw new \Illuminate\Database\QueryException('sqlite', $query->sql, [], $cause);
            });
            $before = [$op->fresh()->getRawOriginal(), $domain->fresh()->getRawOriginal()];
            try {
                $staffOperations->run($staff, $domain->id, $op->id, 'approve_charge', $ticketFor('approve_charge'), 'Approve during a database error');
                $thrown = null;
            } catch (Throwable $error) {
                $thrown = $error::class;
            }
            same([\Illuminate\Database\QueryException::class, $before], [$thrown, [$op->fresh()->getRawOriginal(), $domain->fresh()->getRawOriginal()]],
                'A database error during approval is an error and changes nothing');

            // A matching observation gives no authority to approve foreign captured proof.
            $heldRow = DB::table('domains_operation_evidence')->where(['operation_id' => $op->id, 'kind' => 'held'])->first();
            $foreign = json_decode(Crypt::decryptString($heldRow->evidence), true);
            $foreign['settlement']['fingerprint'] = str_repeat('f', 64);
            DB::table('domains_operation_evidence')->where('id', $heldRow->id)->update(['evidence' => Crypt::encryptString(json_encode($foreign))]);
            $before = $op->fresh()->getRawOriginal();
            try {
                $staffOperations->run($staff, $domain->id, $op->id, 'approve_charge', $ticketFor('approve_charge'), 'Review foreign captured evidence');
                expect(false, 'Foreign proof must refuse');
            } catch (DomainException) {}
            same($before, $op->fresh()->getRawOriginal(), 'Foreign proof approval changes nothing');
            DB::table('domains_operation_evidence')->where('id', $heldRow->id)->update(['evidence' => $heldRow->evidence]);

            // A new audited observation makes the earlier confirmation stale.
            $stale = Livewire::actingAs($staff)->test(ViewOperation::class, ['record' => $op->id])
                ->mountAction('approve_charge')->setActionData(['reason' => 'Approve stale charge review']);
            Livewire::actingAs($staff)->test(ViewOperation::class, ['record' => $op->id])->callAction('resume_reads');
            $observe();
            $before = $op->fresh()->getRawOriginal();
            $stale->callMountedAction();
            same($before, $op->fresh()->getRawOriginal(), 'Stale approval changes nothing');
        } else {
            $staffOperations->run($staff, $domain->id, $op->id, 'resume_reads', $ticketFor('resume_reads'), 'Read the incurred charge again');
            $observed = $completion->run($op->id)->policy['captured_charge_observations'] ?? [];
            same([1, $heldProof], [count($observed), $observed[0]['proof'] ?? null], 'One audited read matches the frozen overrun proof');
            $domain->refresh()->update(['renewal_policy' => [...$domain->renewal_policy, 'owner_auto_renew' => false]]);
        }

        $currentAttempt = renewalAttempt($op->fresh());
        same([true, $heldProof], [$currentAttempt?->heldForReview(), $currentAttempt?->readProof()], 'The original proof is still held before approval');
        $ticket = $ticketFor('approve_charge');
        $calls = count($state->calls);
        if ($changedCharge) {
            Livewire::actingAs($staff)->test(ViewOperation::class, ['record' => $op->id])
                ->callAction('approve_charge', ['reason' => 'Approve the same incurred charge after review'])
                ->assertHasNoActionErrors()->assertNotified('Captured charge approved')->assertActionHidden('approve_charge');
        } else {
            $staffOperations->run($staff, $domain->id, $op->id, 'approve_charge', $ticket, 'Approve the matching incurred overrun');
        }

        same($calls, count($state->calls), 'Approving retained proof makes no provider request');
        $done = $op->fresh();
        $holding = $domain->fresh();
        same(['succeeded', '2029-10-18', '2029-10-18'],
            [$done->state, $done->confirmed_expires_at?->format('Y-m-d'), $holding->provider_expires_at?->format('Y-m-d')],
            'Approval completes only the proved expiry');
        $settled = renewalAttempt($done);
        same(['succeeded', $heldProof, false], [$settled?->settlement()['outcome'], $settled?->settlement()['evidence'], $settled?->heldForReview()],
            'Approval settles the exact held proof on the attempt');
        same((int) $op->id, DB::transaction(fn () => HoldingAnchor::resolve(HoldingLocks::take($holding)))->operation?->id,
            'The settled approval anchors the next billing cycle');
        same([$record, $rawCost, $held->cost], [renewalRecord($done), $done->getRawOriginal('cost'), $done->cost],
            'Approval preserves the frozen attempt and recorded registrar charge');
        same([true, false], [$holding->renewal_policy['automatic_spend_paused'], $holding->renewal_policy['owner_auto_renew']],
            'Approval preserves the spending pause and owner preference');
        same(['0.00', null, $invoiceCount], [$done->amount, $done->invoice_id, Invoice::count()],
            'Manual complimentary approval creates no customer debt or receipt');

        if ($changedCharge) {
            $before = [$done->getRawOriginal(), $holding->getRawOriginal()];
            try {
                $staffOperations->run($staff, $domain->id, $op->id, 'approve_charge', $ticket, 'Replay old captured approval');
                expect(false, 'Old approval must refuse');
            } catch (DomainException) {}
            same($before, [$op->fresh()->getRawOriginal(), $domain->fresh()->getRawOriginal()], 'Replay preserves the completed request and anchor');
            $changed = $done->policy;
            $changed['captured_charge_observations'][0]['proof']['charge']['amount'] = '1.00';
            try {
                \Paymenter\Extensions\Servers\Domains\Operations\Authority\Operations::apply($op->fresh(), \Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationEvent::Note, ['policy' => $changed]);
                expect(false, 'Retained observation must be protected');
            } catch (DomainException) {}
        }
        same($writes, $state->writes, 'No staff review resends Extend');
    };
}
$accept=static fn($binding)=>HistoryAcceptances::save(new HistoryAcceptance($binding,'America/Los_Angeles',0,9*86400,'enom_renewal_v1'));
if ($capturedCase === 'history') {
$cases['current-history'] = static function () use ($bindings, $clock, $makeRenewal, $cycles, $review, $staff, $state,
    $compose, $renewBindings, $renewalRuntime, $accept): void {
// Accepted renewal history can prove a captured charge after a lost reply. Eligibility and approval accept it alike, with no other send.
app()->instance(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::class,$bindings);config(['domains.enom_identity.environment'=>null]);
[$seed,$d,$b]=$makeRenewal(placeholderComFixtureName('captured-history-placeholder.com'),false);$cycles->retireUnpaid($seed->id);
$clock->instant=new DateTimeImmutable('2027-09-27T12:00:00Z');$review($d);$op=$cycles->complimentary($d->id,$staff,2,new Money('20.00','USD'),'staff_reviewed');
$state->years=2;$state->after='2029-10-18';$state->expiry='10/18/2027 5:00:00 AM';$state->charge='16.01';$state->fail=null;$clock->instant=new DateTimeImmutable('2027-10-18T11:59:00Z');Cache::flush();config(['domains.enom_identity.environment'=>'test']);
[$engine,$writer,$completion]=$compose($b);$state->lost=true;same('uncertain',$engine->run($op->id,$writer)->state,'Lost two-year reply');$state->lost=false;$writes=$state->writes;
$accept($b);
$clock->instant=$clock->now()->modify('+10 minutes');$state->expiry='2029-10-18';
app()->instance(\Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalCompletion::class,$completion);app()->instance(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::class,$renewBindings);
$held=$completion->run($op->id);same(['actual_charge_changed','accepted_history'],[$held->safe_code,renewalAttempt($held)->readProof()['source']??null],'Accepted history proves the captured charge');
$rawProof=[renewalRecord($held),$held->getRawOriginal('cost')];$work=$renewalRuntime($b,$engine,$writer,$completion);
Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$op->id])->callAction('resume_reads');(new \Paymenter\Extensions\Servers\Domains\Jobs\RunOperation($op->id))->handle($work);
same('accepted_history',collect($op->fresh()->policy['captured_charge_observations'])->last()['proof']['source']??null,'The audited read finds the same order in history');
DB::transaction(fn()=>HistoryAcceptances::revokeLocked($b,Action::Renew));
// A TEST deployment still accepts 30 days of history through its built-in contract; with no accepted history at all, approval is hidden.
config(['domains.enom_identity.environment'=>null]);
Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$op->id])->assertActionHidden('approve_charge');
config(['domains.enom_identity.environment'=>'test']);$accept($b);
Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$op->id])->assertActionVisible('approve_charge')
    ->callAction('approve_charge',['reason'=>'Approve the same charge found in order history'])->assertHasNoActionErrors()->assertNotified('Captured charge approved');
$done=$op->fresh();same(['succeeded','2029-10-18'],[$done->state,$d->fresh()->provider_expires_at->format('Y-m-d')],'History approval completes only the proved expiry');
same($rawProof,[renewalRecord($done),$done->getRawOriginal('cost')],'History approval preserves original encrypted bytes');same($writes,$state->writes,'History approval sends nothing');
expect($d->fresh()->renewal_policy['automatic_spend_paused'],'History approval keeps future spending paused');DB::transaction(fn()=>HistoryAcceptances::revokeLocked($b,Action::Renew));
};
$cases['expired-history'] = static function () use ($bindings, $clock, $makeRenewal, $cycles, $review, $staff, $state,
    $compose, $renewBindings, $renewalRuntime, $accept): void {
// History that stops covering the attempt cannot approve, even from an open dialog, and an audited read after that is used up as unavailable.
$clockBefore=$clock->instant;app()->instance(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::class,$bindings);config(['domains.enom_identity.environment'=>null]);
[$seed,$d,$b]=$makeRenewal(placeholderComFixtureName('captured-history-expired-placeholder.com'),false);$cycles->retireUnpaid($seed->id);
$clock->instant=new DateTimeImmutable('2027-09-27T12:00:00Z');$review($d);$op=$cycles->complimentary($d->id,$staff,2,new Money('20.00','USD'),'staff_reviewed');
$state->years=2;$state->after='2029-10-18';$state->expiry='10/18/2027 5:00:00 AM';$state->charge='16.01';$state->fail=null;$clock->instant=new DateTimeImmutable('2027-10-18T11:59:00Z');Cache::flush();config(['domains.enom_identity.environment'=>'test']);
[$engine,$writer,$completion]=$compose($b);$state->lost=true;same('uncertain',$engine->run($op->id,$writer)->state,'Lost two-year reply before history expires');$state->lost=false;$writes=$state->writes;$accept($b);
$clock->instant=$clock->now()->modify('+10 minutes');$state->expiry='2029-10-18';
app()->instance(\Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalCompletion::class,$completion);app()->instance(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::class,$renewBindings);
$held=$completion->run($op->id);same('accepted_history',renewalAttempt($held)->readProof()['source']??null,'Current history proves the captured charge');
$rawProof=[renewalRecord($held),$held->getRawOriginal('cost')];$work=$renewalRuntime($b,$engine,$writer,$completion);
Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$op->id])->callAction('resume_reads');(new \Paymenter\Extensions\Servers\Domains\Jobs\RunOperation($op->id))->handle($work);
$dialog=Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$op->id])->assertActionVisible('approve_charge')->mountAction('approve_charge')->setActionData(['reason'=>'Approve before history expires']);
$clock->instant=$clock->now()->modify('+9 days');$before=[$op->fresh()->getRawOriginal(),$d->fresh()->getRawOriginal()];
expect(!\Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\CapturedChargeReview::approvable($op->fresh()),'Expired history is not approvable');
Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$op->id])->assertActionHidden('approve_charge');
$dialog->callMountedAction();same($before,[$op->fresh()->getRawOriginal(),$d->fresh()->getRawOriginal()],'History that expires while the dialog is open cannot approve');
$observed=count($op->fresh()->policy['captured_charge_observations']);$reads=count($op->fresh()->policy['captured_charge_reads']);
Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$op->id])->callAction('resume_reads');$calls=count($state->calls);(new \Paymenter\Extensions\Servers\Domains\Jobs\RunOperation($op->id))->handle($work);
$fresh=$op->fresh();same([$reads+1,$observed+1,null],[count($fresh->policy['captured_charge_reads']),count($fresh->policy['captured_charge_observations']),collect($fresh->policy['captured_charge_observations'])->last()['proof']],'The audited read after expiry is retained as unavailable');
same($calls,count($state->calls),'Expired history makes no registrar read');$calls=count($state->calls);$completion->run($op->id);same([$calls,$observed+1],[count($state->calls),count($op->fresh()->policy['captured_charge_observations'])],'The used read is not taken again');
$notice=\Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts::notice($op->fresh());
same(null,$notice['action']??null,'Expired history offers no read that cannot settle the charge');
Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$op->id])->assertSeeText($notice['title']);
same([$rawProof,'uncertain',true],[[renewalRecord($fresh),$fresh->getRawOriginal('cost')],$fresh->state,$d->fresh()->renewal_policy['automatic_spend_paused']],'Expired history keeps the frozen proof, cost, hold and spending pause');
same($writes,$state->writes,'Expired history sends nothing');DB::transaction(fn()=>HistoryAcceptances::revokeLocked($b,Action::Renew));$clock->instant=$clockBefore;
};
}
if ($cases) {
    nativeFixtureCases($cases, compact('bindings', 'clock', 'state', 'cycles', 'staff', 'role'));
}

if($capturedCase==='controls'){
// Ordinary exact-charge paid completion still uses its frozen two-year total and no staff approval.
app()->instance(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::class,$bindings);config(['domains.enom_identity.environment'=>null]);
[$paid,$d,$b,$invoice]=$makeRenewal(placeholderComFixtureName('captured-paid-control-placeholder.com'),true,2,beforeBill:$review);
config(['domains.enom_identity.environment'=>'test']);[$engine,$writer,$completion]=$compose($b);$state->years=2;$state->after='2029-10-18';$state->charge='16.00';same('pending',$engine->run($paid->id,$writer)->state,'Paid exact two-year send');$state->expiry='2029-10-18';
$done=$completion->run($paid->id);same(['succeeded',2,'2029-10-18'],[$done->state,$state->lastWrite[1]['NumYears'],$d->fresh()->provider_expires_at->format('Y-m-d')],'Exact paid charge completes the real native invoice');same($paid->amount,$invoice->items()->sole()->price,'Original retail total stays frozen');
// The ordinary exact-charge complimentary path remains independent of excess-charge approval.
config(['domains.enom_identity.environment'=>null]);[$seed,$d,$b]=$makeRenewal(placeholderComFixtureName('captured-comp-control-placeholder.com'),false);$cycles->retireUnpaid($seed->id);$clock->instant=new DateTimeImmutable('2027-09-27T12:00:00Z');$review($d);
$comp=$cycles->complimentary($d->id,$staff,2,new Money('16.00','USD'),'staff_reviewed');$clock->instant=new DateTimeImmutable('2027-10-18T11:59:00Z');config(['domains.enom_identity.environment'=>'test']);Cache::flush();
config(['domains.enom_identity.environment'=>'test']);[$engine,$writer,$completion]=$compose($b);$state->years=2;$state->after='2029-10-18';$state->charge='16.00';same('pending',$engine->run($comp->id,$writer)->state,'Complimentary exact two-year send');$state->expiry='2029-10-18';
same(['succeeded','2029-10-18','0.00'],[$completion->run($comp->id)->state,$d->fresh()->provider_expires_at->format('Y-m-d'),$comp->amount],'Exact complimentary charge completes without the approval action');
// A lost renewal reply whose order history becomes readable during the read counts that read once.
app()->instance(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::class,$bindings);config(['domains.enom_identity.environment'=>null]);
[$lagged,$d,$b]=$makeRenewal(placeholderComFixtureName('history-lag-renewal-placeholder.com'));
config(['domains.enom_identity.environment'=>'test']);[$engine,$writer,$completion]=$compose($b);$clock->instant=new DateTimeImmutable('2027-10-18T11:59:00Z');
$state->lost=true;same('uncertain',$engine->run($lagged->id,$writer)->state,'Lost one-year renewal reply');$state->lost=false;$state->after='2027-10-18';$state->calls=[];
HistoryAcceptances::save(new HistoryAcceptance($b,'America/Los_Angeles',600,9*86400,'enom_renewal_v1'));
app()->instance(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::class,$renewBindings);
$ready=\Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\ReconciliationEvidence::attempt($lagged->fresh(),$d->fresh(),$b)->windowEnd->modify('+600 seconds');
$clock->instant=$ready->modify('-5 seconds');$state->during=static function()use($clock,$ready):void{$clock->instant=$ready;};
$completion->run($lagged->id);$state->during=null;
expect(in_array(\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\ReadCommand::Orders,$state->calls,true),'The renewal read reaches the order history');
same(['uncertain',1],[$lagged->fresh()->state,$lagged->fresh()->policy['renewal_polls']??0],'A renewal read covered by history during the read counts once');
// A late renewal check that finds the request already complete leaves the saved result alone.
$armed=true;
DB::listen(static function($query)use(&$armed,$lagged):void{
    if(!$armed||!str_contains($query->sql,'domains_operations')){return;}
    // Another check completes the renewal after this one passed its first eligibility check.
    $armed=false;$row=\Paymenter\Extensions\Servers\Domains\Models\Operation::find($lagged->id);
    $row->forceFill(['state'=>'succeeded','policy'=>[...$row->policy,'status_check'=>['outcome'=>'checked','at'=>1]]])->saveQuietly();
});
$completion->run($lagged->id);
same(['succeeded','checked'],[$lagged->fresh()->state,$lagged->fresh()->policy['status_check']['outcome']],'A late renewal check keeps the completed result');
DB::transaction(fn()=>HistoryAcceptances::revokeLocked($b,Action::Renew));
}
echo "Native captured-charge observation and audited approval passed\n";$nativeSuccessful=true;
