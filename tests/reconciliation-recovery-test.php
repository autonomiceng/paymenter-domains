<?php
// Registration double-persistence residual; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/reserved-fixtures.php';
$fixtureReadyRegistration = true;
require __DIR__.'/Support/reconciliation-fixture.php';
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\HistoryAcceptances;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\HistoryAcceptance;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperations;
$acceptedWriter = new class($writer) implements \Paymenter\Extensions\Servers\Domains\Contracts\AdmittedRegistrarDriver {
    public function __construct(private $inner) {}
    public function register($admitted, $context): \Paymenter\Extensions\Servers\Domains\Data\DriverResult {
        $this->inner->register($admitted, $context);
        return new \Paymenter\Extensions\Servers\Domains\Data\DriverResult($admitted->binding,
            \Paymenter\Extensions\Servers\Domains\Data\Disposition::Accepted, \Paymenter\Extensions\Servers\Domains\Data\SendState::Sent,
            \Paymenter\Extensions\Servers\Domains\Data\ResultReason::Acknowledged,
            new \Paymenter\Extensions\Servers\Domains\Data\Evidence(registration: new \Paymenter\Extensions\Servers\Domains\Data\RegistrationEvidence($admitted->query, '9001', null, null, [])));
    }
    public function renew($op, $ctx): \Paymenter\Extensions\Servers\Domains\Data\DriverResult { throw new LogicException; }
    public function transferIn($op, $ctx): \Paymenter\Extensions\Servers\Domains\Data\DriverResult { throw new LogicException; }
};
$crashEngine = new \Paymenter\Extensions\Servers\Domains\Registration\Execution\DomainOperations($claims, $preflight, $acceptedWriter, $clock); $writer->engine = $crashEngine;
foreach (['unique', 'zero', 'multiple'] as $case) {
    $clock->instant = new DateTimeImmutable('2026-10-18T12:00:00Z');
    $op = $new(placeholderComFixtureName('lost-completion-'.$case.'-placeholder.com')); $failures = 0;
    Operation::updating(static function ($row) use ($op, &$failures): void {
        if ($row->id === $op->id && array_key_exists('execution', $row->acquisitionAttempt()?->attempt() ?? [])) {
            $failures++; throw new RuntimeException('Synthetic returned-result persistence failure');
        }
    });
    $before = $writer->calls;
    try { $crashEngine->execute($op->id); expect(false, 'Both completion writes fail'); } catch (RuntimeException) {}
    same(2, $failures, 'One same-result persistence retry, without another registrar send');
    same($before + 1, $writer->calls, 'Exactly one original send');
    $op = $op->fresh(); same('sealed', ($op->acquisitionAttempt()?->attempt() ?? [])['seal'], 'Original seal survives both rollbacks');
    expect(!array_key_exists('execution', $op->acquisitionAttempt()?->attempt()), 'No returned execution facts persisted');
    $binding = \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id', $op->server_id)->sole());
    HistoryAcceptances::save(new HistoryAcceptance($binding, 'America/Los_Angeles', 0, 86400, 'enom_registration_v1'));
    $observation->name = $op->domain->domain; $observation->fault = $case === 'unique' ? '' : $case;
    $observation->calls = []; $clock->instant = new DateTimeImmutable('2026-10-18T12:06:01Z');
    $result = $reconcile->run($op->id);
    same($case === 'unique' ? 'succeeded' : 'uncertain', $result->state, 'Provider-only original-attempt recovery requires one proven charge');
    same($before + 1, $writer->calls, 'Recovery never replays original send');
    same(false, array_key_exists('execution', $result->acquisitionAttempt()?->attempt()), 'Recovery preserves absence of returned result');
    if ($case !== 'unique') { same(null, $result->domain->provider_expires_at, 'Ambiguity never anchors ownership'); }
}
// A support answer after the bounded history window only unlocks exact reads or one payment return.
app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,$clock);
app()->instance(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::class,$bindings);
$staff=commerceUser();$permissions=['admin.domains.view','admin.domains.manage-policy','admin.domains.settings.enom_answer','admin.domains.operations.credit','admin.domains.manage','admin.invoices.update'];
$role=\App\Models\Role::create(['name'=>'Support answers','permissions'=>$permissions]);$staff->update(['role_id'=>$role->id]);
$settings=new \Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites($bindings);
$review=static fn($op)=>new \Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview($staff->id,$op->server_id,null,'enom_answer',
    \Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview::ticket($staff->id,$op->server_id,null,'enom_answer',\Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview::stamp($op->server_id,null)),'Record final synthetic Enom answer');
$input=static fn($op,$outcome)=>['operation_id'=>$op->id,'attempt_hash'=>\Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarAnswers::reviewIdentity($op),
    'outcome'=>$outcome,'order_reference'=>$outcome==='accepted'?'9001':'','case_reference'=>'synthetic-case-123','evidence'=>'Enom checked the exact account, domain and attempt time. Final answer as selected.','confirmed'=>true];
foreach(['accepted','not_processed'] as $outcome){
    [$op]=$prepare(placeholderComFixtureName('support-'.str_replace('_','-',$outcome).'-placeholder.com'),'absent');$attempt=$op->acquisitionAttempt()?->attempt();$before=$writer->calls;
    commerceReject(fn()=>$settings->run($review($op),$input($op,$outcome),$clock->now()));
    $clock->instant=$clock->now()->modify('+25 hours');
    // Enom reads the domain on a lost reply before staff record its answer.
    if ($outcome === 'not_processed') { $observation->fault = 'absent'; }
    $reconcile->run($op->id);$r=$review($op);
    $bad=$input($op,$outcome);$bad['attempt_hash']=str_repeat('0',64);commerceReject(fn()=>$settings->run($r,$bad,$clock->now()));
    $role->update(['permissions'=>array_diff($permissions,['admin.domains.settings.enom_answer'])]);commerceReject(fn()=>$settings->run($r,$input($op,$outcome),$clock->now()));$role->update(['permissions'=>$permissions]);
    $settings->run($r,$input($op,$outcome),$clock->now());$op->refresh();
    same($attempt,$op->acquisitionAttempt()?->attempt(),'Support answer preserves original sealed attempt');
    $final = $outcome === 'accepted' ? $op->acquisitionAttempt()?->answer()
        : \Paymenter\Extensions\Servers\Domains\Operations\Authority\PurchaseFinalAnswer::latest($op->acquisitionAttemptFacts())?->answer;
    same($staff->id,$final['actor_id'],'Answer retains accountable staff identity');
    expect(!array_key_exists('enom_answer',$op->policy??[]),'Purchase answers stay in the attempt ledger');
    commerceReject(fn()=>$settings->run($r,$input($op,$outcome),$clock->now()));
    commerceReject(fn()=>operationWrite($op->fresh(),['policy'=>[...$op->policy,'enom_answer'=>[...$final,'actor_id'=>0]]]));$op->refresh();
    if($outcome==='accepted'){
        same('succeeded',$reconcile->run($op->id)->state,'Exact supported order read settles old uncertainty');
        same('staff_answer',$op->fresh()->acquisitionAttempt()?->reconciliation()['source'],'Completion distinguishes staff evidence from a captured wire reply');
        expect(\Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAuthority::completed($op->fresh(),$op->domain->fresh(),\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$op->server_id)->sole())),'Supported completion independently reconstructs its evidence');
        expect(!in_array(\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\ReadCommand::Orders,$observation->calls,true),'Support order never searches outside the history window');
    }else{
        same(null, MoneyFacts::returnOf($op), 'Final no-order/no-charge answer leaves the payment for Staff Credit');
        $domain = $op->domain;
        $ticket = StaffOperationReview::ticket($staff->id, $domain->id, $op->id, 'credit', StaffOperationReview::stamp($op, $domain), $clock);
        (new StaffOperations($clock))->run($staff, $domain->id, $op->id, 'credit', $ticket, 'Return the confirmed failed Enom purchase');
        $op->refresh();
        same(PricingRule::minor($op->amount), MoneyFacts::returnOf($op)['minor'] ?? null, 'Staff Credit settles the original payment');
        same(null,app(\Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds::class)->creditRejected($op->id),'Payment returns once');
        expect(\Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationTerminalProof::safe($op,$op->domain),'Exact supported negative answer is terminal');
    }
    same($before,$writer->calls,'Neither answer resends a purchase');
}
$preflight->cost = '8.95';
// A retained unknown order accepts only a matching support answer, never a negative answer or charge override.
foreach (['', 'wrong-charge'] as $fault) {
    [$op] = $prepare(placeholderComFixtureName('support-captured-'.($fault ?: 'exact').'-placeholder.com'), 'captured');
    $attempt = $op->acquisitionAttempt()?->attempt(); $before = $writer->calls;
    commerceReject(fn() => $settings->run($review($op), $input($op, 'accepted'), $clock->now()));
    $clock->instant = $clock->now()->modify('+25 hours');
    // A saved order can be read, so staff record the registrar's answer only after a read of this exact attempt.
    $unread = static function (string $why) use ($op, $settings, $review, $input, $clock, $staff): void {
        \Illuminate\Support\Facades\Auth::setUser($staff->fresh()); expect(!\Paymenter\Extensions\Servers\Domains\Admin\Actions\EnomAnswerAction::make($op->fresh(), 'stamp')->isVisible(), $why.' hides the answer button');
        $kept = $op->fresh()->getRawOriginal(); $refusal = null;
        try { $settings->run($review($op), $input($op, 'accepted'), $clock->now()); } catch (DomainException $error) { $refusal = $error->getMessage(); }
        same('Use Check status to read this attempt first, then record the registrar’s answer.', $refusal, $why.' refuses the answer');
        same($kept, $op->fresh()->getRawOriginal(), $why.' leaves the request unchanged');
    };
    $unread('No read yet');
    $p = $op->fresh()->policy; $p['status_check'] = ['outcome' => 'unavailable', 'at' => $clock->now()->getTimestamp(), 'attempt_identity' => hash('sha256', 'another attempt'), 'read_attempted' => true];
    $op->fresh()->update(['policy' => $p]); $unread('A read of another attempt');
    $observation->fault = 'transport'; $reconcile->run($op->id);
    same([true, 'unavailable'], [$op->fresh()->policy['status_check']['read_attempted'], $op->fresh()->policy['status_check']['outcome']], 'A failed read of this attempt still counts as read');
    expect(isset($op->fresh()->policy['status_check']['next_at']), 'A failed read schedules the next check');
    expect(\Paymenter\Extensions\Servers\Domains\Admin\Actions\EnomAnswerAction::make($op->fresh(), 'stamp')->isVisible(), 'After a failed read of this attempt the answer button shows while checks continue');
    commerceReject(fn() => $settings->run($review($op), $input($op, 'not_processed'), $clock->now()));
    $wrong = $input($op, 'accepted'); $wrong['order_reference'] = '9002';
    commerceReject(fn() => $settings->run($review($op), $wrong, $clock->now()));
    $settings->run($review($op), $input($op, 'accepted'), $clock->now());
    same('scheduled', $op->fresh()->policy['status_check']['outcome'], 'Accepted support answer clears stale read status');
    $observation->fault = $fault;
    same($fault === '' ? 'succeeded' : 'uncertain', $reconcile->run($op->id)->state, 'Support never relaxes captured order proof');
    $original = $op->fresh()->acquisitionAttempt()?->attempt(); unset($original['reconciliation']);
    same($attempt, $original, 'Support retains the original unknown/sent result');
    same($before, $writer->calls, 'Captured order support never sends Purchase');
}
// A check names its attempt before any early return, and an older check never replaces a newer result.
[$op] = $prepare(placeholderComFixtureName('check-order-placeholder.com'), 'captured');
DB::table('domains_domains')->where('id', $op->domain_id)->update(['authority_generation' => 2]); $reconcile->run($op->id);
same(\Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarAnswers::identity($op->fresh()), $op->fresh()->policy['status_check']['attempt_identity'] ?? null, 'A check that stops before reading still names its attempt');
DB::table('domains_domains')->where('id', $op->domain_id)->update(['authority_generation' => $op->authority_generation]);
$observation->fault = 'wrong-charge';
$observation->during = static function () use ($op, $clock): void { \Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarCheck::resumed($op->fresh(), $clock->now()->getTimestamp()); };
$reconcile->run($op->id); same('scheduled', $op->fresh()->policy['status_check']['outcome'], 'A resume saved during a read keeps its status');
$started = $clock->now()->getTimestamp(); $seen = []; $observation->during = static function () use ($op, $clock, $observation, $reconcile, &$seen): void {
    $check = $op->fresh()->policy['status_check']; $seen[] = $check['next_at'];
    $clock->instant = $clock->now()->modify('+60 seconds'); $calls = $observation->calls;
    $reconcile->run($op->id); $seen[] = [$calls, $check] === [$observation->calls, $op->fresh()->policy['status_check']];
    $clock->instant = $clock->now()->modify('+191 seconds'); $seen[] = \Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarCheck::due($op->fresh(), $clock->now());
    $clock->instant = $clock->now()->modify('+49 seconds'); $observation->fault = 'send_guard';
    $reconcile->run($op->id); $observation->fault = 'wrong-charge';
};
$reconcile->run($op->id); $successor = $op->fresh()->policy['status_check'];
same([$started + 300, true, false, 'deferred', $started + 900], [...$seen, $successor['outcome'], $successor['next_at']], 'A live claim books before I/O, paces past expiry, and its finisher leaves the successor alone');
$clock->instant = new DateTimeImmutable('@'.($successor['next_at'] - 100)); $observation->during = static function () use ($clock): void { $clock->instant = $clock->now()->modify('+101 seconds'); };
$reconcile->run($op->id); $checked = $op->fresh()->policy['status_check']; same(['checked', $clock->now()->getTimestamp() + 1200], [$checked['outcome'], $checked['next_at']], 'The next check saves its result and doubles when finishing across the prior deadline');
$sameSecond = static function (bool $laterFirst) use ($op, $clock): string {
    $earlier = new \Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarCheck($clock); $later = new \Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarCheck($clock);
    $clock->instant = $clock->now()->modify('+1 second'); $prior = $op->fresh()->policy['status_check']; foreach ([$earlier, $later] as $check) { DB::transaction(fn () => $check->capture(Operation::whereKey($op->id)->lockForUpdate()->sole())); }
    same($prior, $op->fresh()->policy['status_check'], 'Capture alone does not book a read');
    $later->deferred = 'read_limit';
    foreach ($laterFirst ? [$later, $earlier] : [$earlier, $later] as $check) { $check->finish($op->fresh()); }
    return $op->fresh()->policy['status_check']['outcome'];
};
same('deferred', $sameSecond(false), 'A later check in the same second replaces an earlier check that finished first');
same('deferred', $sameSecond(true), 'An earlier check in the same second never replaces a later one');
// A deferral or restart is not a read, so Last check keeps the time of the read before them.
\Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarCheck::resumed($op->fresh(), $clock->now()->getTimestamp());
same(['scheduled', $checked['at']], [$op->fresh()->policy['status_check']['outcome'], $op->fresh()->policy['status_check']['read_at'] ?? null], 'A restart keeps the last read time');
// A late check that finds the request already complete leaves the saved result alone.
[$late] = $prepare(placeholderComFixtureName('late-check-placeholder.com'), 'captured'); $armed = true;
DB::listen(static function ($query) use (&$armed, $late): void {
    if (!$armed || !str_contains($query->sql, 'domains_operations')) { return; }
    // Another check completes the request after this one passed its first eligibility check.
    $armed = false; $row = Operation::find($late->id);
    $row->forceFill(['state' => 'succeeded', 'policy' => [...$row->policy, 'status_check' => ['outcome' => 'checked', 'at' => 1]]])->saveQuietly();
});
$reconcile->run($late->id);
same(['succeeded', 'checked'], [$late->fresh()->state, $late->fresh()->policy['status_check']['outcome']], 'A late check keeps the completed result');
// A lost reply whose order history becomes readable during the read counts that read once.
[$lag, $binding] = $prepare(placeholderComFixtureName('history-lag-placeholder.com'), 'absent');
HistoryAcceptances::save(new HistoryAcceptance($binding, 'America/Los_Angeles', 600, 86400, 'enom_registration_v1'));
$ready = \Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\ReconciliationEvidence::attempt($lag->fresh(), $lag->domain->fresh(), $binding)->windowEnd->modify('+600 seconds');
$clock->instant = $ready->modify('-5 seconds'); $observation->fault = 'history-zero'; $observation->during = static function () use ($clock, $ready): void { $clock->instant = $ready; };
$reconcile->run($lag->id); $observation->fault = '';
same(true, in_array(\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\ReadCommand::Orders, $observation->calls, true), 'The read reaches the order history');
same(1, $lag->fresh()->policy['reconciliation']['polls'] ?? 0, 'A read covered by history during the read counts once');
DB::transaction(fn () => HistoryAcceptances::revokeLocked($binding, \Paymenter\Extensions\Servers\Domains\Data\Action::Register));
// A registration stuck before 30-day TEST history: five used reads, the saved 24-hour contract, and 49 orders on its receipt day.
[$dense, $binding] = $prepare(placeholderComFixtureName('history-dense-placeholder.com'), 'null');
HistoryAcceptances::save(new HistoryAcceptance($binding, 'America/Los_Angeles', 60, 86400, 'enom_registration_v1'));
$dense->fresh()->update(['policy' => [...$dense->fresh()->policy, 'reconciliation' => [...($dense->fresh()->policy['reconciliation'] ?? []), 'polls' => 5]]]);
$day = new class($wire, $observation) implements \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\Transport {
    public array $forms = []; public bool $placed = false;
    public function __construct(private $domain, private $state) {}
    public function send($env, \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\ReadCommand $command, array $parameters, string $uid, string $token, int $timeoutMs): string {
        $history = [\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\ReadCommand::Orders, \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\ReadCommand::Order];
        if (!in_array($command, $history, true) || ($parameters['OrderID'] ?? null) === '7049') { if (in_array($command, $history, true)) { $this->forms[] = $command; } return $this->domain->send($env, $command, $parameters, $uid, $token, $timeoutMs); }
        $this->forms[] = $command; $at = fn (int $i) => (new DateTimeImmutable('2026-10-18 06:30:00', new DateTimeZone('America/Denver')))->modify('-'.(7 * $i).' minutes')->format('n/j/Y g:i:s A');
        if ($command === \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\ReadCommand::Orders) {
            $rows = array_map(fn ($i) => ['id' => (string)(7000 + $i), 'date' => $at($i)], range(0, 48));
            if ($this->placed) { array_splice($rows, 4, 0, [['id' => '7049', 'date' => $this->state->billDate]]); }
            return enomHistoryEnvelope(enomHistoryPage(array_slice($rows, $parameters['Start'] - 1, 25), $parameters['Start'], count($rows)));
        }
        $i = (int)$parameters['OrderID'] - 7000;
        return str_replace('<ProductType>Renew</ProductType>', '<ProductType>Register</ProductType>', enomHistoryDetail($parameters['OrderID'], 'other-'.$i.'.example.com', $at($i), '10/18/2027 6:00:00 AM', '8.95', 1, $at($i)));
    }
};
$denseRegistry = new \Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
$denseRegistry->register('enom', ['token'], $verify, fn ($b, $c) => new \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Driver(new \Paymenter\Extensions\Servers\Domains\Registrars\Enom\ReadAdapter($b, 'account-enom', $c['token'], $day), ['com']));
$denseReconcile = new \Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationReconciliation($claims, new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings($denseRegistry), $clock);
$observation->reference = '7049'; $before = $writer->calls;
$clock->instant = $clock->now()->modify('+3 days'); config(['domains.enom_identity.environment' => 'test']);
HistoryAcceptances::save(new HistoryAcceptance($binding, 'America/Los_Angeles', 60, 2592000, 'enom_registration_v1'));
$turns = [];
foreach ([1, 2, 3] as $n) { $day->forms = []; \Illuminate\Support\Facades\Cache::flush(); $state = $denseReconcile->run($dense->id)->state; $turns[] = [$state, count($day->forms), $dense->fresh()->policy['reconciliation']['polls']]; }
same([['uncertain', 19, 1], ['uncertain', 19, 2], ['uncertain', 17, 3]], $turns, 'The new contract resumes the exhausted reads once; every completed turn counts, the two progressing turns of 17 orders and the full no-match scan');
$scan = $dense->fresh()->policy['history_scan']['state'];
same([49, 49, true, 2, 0], [$scan['in_window'], $scan['resolved'], $scan['complete'], $scan['refusal_totals']['read_budget'], count(array_filter($scan['orders'], fn ($o) => str_starts_with($o, 'c:')))], 'The saved scan holds the counts and the sanitized refusal totals');
same(5, $dense->fresh()->policy['history_resumption']['prior_polls'], 'The resumption records the exhausted read count');
same([null, $before], [MoneyFacts::returnOf($dense->fresh()), $writer->calls], 'No order found is not a refund and nothing is sent again');
$day->placed = true; $day->forms = []; \Illuminate\Support\Facades\Cache::flush();
same('succeeded', $denseReconcile->run($dense->id)->state, 'The order listed later completes the registration');
same([3, 'accepted_history', $before], [count($day->forms), $dense->fresh()->acquisitionAttempt()?->reconciliation()['source'], $writer->calls], 'Both pages and only the new order are read; no Purchase is sent');
config(['domains.enom_identity.environment' => null]); $observation->reference = '9001';
DB::transaction(fn () => HistoryAcceptances::revokeLocked($binding, \Paymenter\Extensions\Servers\Domains\Data\Action::Register));
echo "Double completion-persistence failure recovers only unique original provider charge without replay\n"; $nativeSuccessful = true;
