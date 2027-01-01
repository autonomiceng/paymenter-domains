<?php
// Enom transfer watch: overdue reads and the daily allowance; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/bootstrap.php';
$transferEnvironment = Paymenter\Extensions\Servers\Domains\Data\Environment::Test;
$fixtureRetainedTransfer = true;
require __DIR__.'/Support/transfer-completion-enom-fixture.php';
require_once __DIR__.'/Support/fixture-cases.php';
require_once __DIR__.'/Support/storefront.php';
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLiveCallSchema;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Contracts\ReadLimiter;
use Paymenter\Extensions\Servers\Domains\Data\Environment;
use Paymenter\Extensions\Servers\Domains\Data\RequestOrigin;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Jobs\RunOperation;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationReconciliation;
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeDispatch;
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeSchema;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\HistoryAcceptances;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\HistoryAcceptance;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\TestReservationPolicy as Limit;
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferPolling;
$cases = [];
$cases['overdue'] = static function () use (&$clock, &$registry, &$verifier, &$binding, &$credentials, &$wire, &$driver, &$readBindings, &$reconcile, &$claims, &$pending, &$label, &$prepare, &$observe, &$op, &$p, &$legacy, &$now, &$job, &$view, &$expected, &$last, &$result, &$next, &$reason, &$notice, &$budget, &$i, &$token, &$r, &$restart, &$sent, &$state, &$broken, &$query, &$stop, &$refunds, &$payment, &$before, &$reservedAt, &$row, &$attempt, &$writer, &$wireDeadline, &$context): void {
    RuntimeSchema::install();

    app()->instance(Paymenter\Extensions\Servers\Domains\Contracts\Clock::class, $clock);
    $registry = new RegistrarRegistry;
    $registry->register('enom', ['token'], $verifier, static function ($binding, $credentials) use ($wire) {
        $driver = new Enom\Driver(new Enom\ReadAdapter($binding, 'account-enom', $credentials['token'], $wire), ['com']);
        return new Enom\CataloguePreview($driver, allowsReconciliation: true);
    });
    $readBindings = new AccountBindings($registry);
    $reconcile = new OperationReconciliation($claims, $readBindings, $clock);
    $pending = function (string $label) use ($prepare, $reconcile, $observe, $clock, &$binding) {
        enomTestSite();
        $op = $prepare(placeholderComFixtureName($label.'-placeholder.com'));
        $observe->charge = $op->acquisitionAttempt()->authorizedCost()['amount'];
        $observe->billDate = $op->acquisitionAttempt()->sentAt()->setTimezone(new DateTimeZone('America/Denver'))
            ->modify('+1 second')->format('m/d/Y g:i:s A');
        HistoryAcceptances::save(new HistoryAcceptance($binding, 'America/Los_Angeles', 0, 16*86400, 'enom_transfer_v1'));
        $observe->fault = 'pending';
        $observe->unowned = true;
        $observe->orders = 0;
        $clock->instant = new DateTimeImmutable('@'.TransferPolling::deadline($op));
        $op = $reconcile->run($op->id);
        same('done', $op->policy['reconciliation']['final_check'], 'The existing final check ran');
        $observe->calls = [];
        $clock->instant = $clock->now()->modify('+1 day');
        return $op;
    };

    $op = $pending('overdue-proved');
    $p = $op->policy;
    $legacy = $p;
    unset($legacy['reconciliation']['last_transfer_read']);
    $op->update(['policy' => $legacy]);
    $now = $clock->now()->getTimestamp();
    same(false, TransferPolling::due($op, $now), 'An inline status check cannot replace the transfer observation');
    $op->update(['policy' => $p]);
    Queue::fake();
    (new RuntimeDispatch($clock))->enqueue($op->id);
    expect(Queue::pushed(RunOperation::class)->contains(fn($job) => $job->operationId === $op->id), 'Scheduler admits a proven old pending attempt inside the window');
    $view = static fn($op, int $now) => TransferPolling::schedule($op, $now);
    $expected = static fn($last, $result, $next, $reason) => [
        'last_read_at' => $last, 'last_result' => $result, 'next_read_at' => $next, 'stop_reason' => $reason,
    ];
    same($expected($now-86400, 'pending', $now, null), $view($op, $now), 'The recorded observation paces the transfer');
    $notice = Paymenter\Extensions\Servers\Domains\Presentation\TransferNotice::class;
    same(false, $notice::for($op, $now)['contact'] ?? true, 'A pending transfer with a scheduled check needs no support request');
    same(true, $notice::for($op, TransferPolling::cutoff($op))['contact'] ?? true, 'When automatic checks expire, support is available');
    // The auth code page of a transfer under way says more than that it is pending.
    storefrontViews();
    $open = $op->fresh();
    $open->policy = [...$p, 'reconciliation' => [...array_diff_key($p['reconciliation'], ['final_check' => 1, 'staff_alert' => 1]), 'reason' => 'transfer_pending']];
    $open->state = 'pending';
    $transfer = ['open' => false, 'received' => false, 'unchecked' => false, 'phase' => 'pending', 'notice' => $notice::for($open, TransferPolling::deadline($op) - 1)];
    // The page's own text. What the notice says for each answer comes from the product, so the words may change.
    $page = static fn (array $transfer): string => html_entity_decode(strip_tags(view('domains::management.transfer-code', ['domain' => (object) ['transfer' => $transfer, 'setup' => ['contacts' => false]]])->render()), ENT_QUOTES);
    $asks = static fn (bool $approval): string => $notice::sent([...$transfer, 'notice' => [...$transfer['notice'], 'approval' => $approval]]);
    $shows = static fn (array $transfer): array => [str_contains($page($transfer), $asks(true)), str_contains($page($transfer), $asks(false))];
    expect($asks(true) !== $asks(false), 'The notice says whether the owner must approve');
    same(['info', true, [true, false]], [$transfer['notice']['tone'] ?? null, $transfer['notice']['approval'] ?? null, $shows($transfer)], 'The auth code page asks for the approval of a transfer under way');
    // The owner's approval is asked for only once the registrar has the transfer under way.
    $waiting = clone $open;
    $waiting->policy = [...$open->policy, 'reconciliation' => [...array_diff_key($open->policy['reconciliation'], ['transfer_status' => 1]), 'reason' => 'transfer_read_deferred']];
    $unread = $notice::for($waiting, TransferPolling::deadline($op) - 1);
    same([false, [false, true]], [$unread['approval'] ?? null, $shows([...$transfer, 'notice' => $unread])], 'A transfer that is not confirmed asks for no approval');
    $sending = [...$transfer, 'notice' => null];
    same([true, [false, false]], [str_contains($page($sending), $notice::sent($sending)), $shows($sending)], 'A transfer that is being sent says so and asks for no approval');
    $budget = new AccountReadBudget($clock);
    for ($i=0; $i<AccountReadBudget::SEARCH_AND_BACKGROUND_LIMIT; $i++) {
        $token = $budget->acquire($binding, RequestOrigin::Background);
        $budget->release($binding, RequestOrigin::Background, $token);
    }
    $r = $reconcile->run($op->id);
    same([], $observe->calls, 'Capacity refusal made no exchange');
    same($op->policy['reconciliation']['checks'], $r->policy['reconciliation']['checks'], 'No-wire refusal spends no check');
    same($expected($now-86400, 'pending', $now+60, null), $view($r, $now), 'Capacity retry preserves the prior observed result');
    $clock->instant = $clock->now()->modify('+60 seconds');
    $restart = new OperationReconciliation($claims, $readBindings, $clock);
    $observe->during = function () use ($restart, $op) {
        $restart->resume($op->id, 'provider_facts_updated');
        $restart->run($op->id);
    };
    $r = $restart->run($op->id);
    same(['TP_GetOrder'], $observe->calls, 'Overlapping staff and worker checks share the reserved read');
    $now = $clock->now()->getTimestamp();
    same($expected($now, 'pending', $now+86400, null), $view($r, $now), 'The worker records the winning read and its daily due time');
    same(false, \Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestOffers::readLimit($r),
        'A scheduled daily read cannot be restarted through audited recovery');
    $clock->instant = $clock->now()->modify('+86399 seconds');
    $restart->run($op->id);
    same(['TP_GetOrder'], $observe->calls, 'Worker restart preserves daily pacing');
    $clock->instant = $clock->now()->modify('+1 second');
    $observe->fault = ''; $observe->unowned = false; $observe->orders = 1;
    $sent = $state->calls;
    // One status wire fits, but the remaining evidence cannot fit this account minute.
    for ($i=0; $i<AccountReadBudget::SEARCH_AND_BACKGROUND_LIMIT-1; $i++) {
        $token = $budget->acquire($binding, RequestOrigin::Background);
        $budget->release($binding, RequestOrigin::Background, $token);
    }
    $r = $restart->run($op->id);
    $now = $clock->now()->getTimestamp();
    same($expected($now, 'incomplete', $now+86400, null), $view($r, $now), 'A partial pass spends the day and retries automatically');
    $clock->instant = $clock->now()->modify('+1 day');
    App\Models\InvoiceTransaction::create(['invoice_id'=>$op->invoice_id,'amount'=>'-1.00','fee'=>'0.00','status'=>'succeeded']);
    $r = $restart->run($op->id);
    same('succeeded', $r->state, 'Late completion after loss requires matching ownership, term and charge');
    same($sent, $state->calls, 'Follow-up never resends a transfer');

    // Our own database stopped a sent second-week check, before or after its answer was saved: it keeps the daily pace and asks no staff.
    $broken = null;
    DB::listen(static function ($query) use (&$broken): void {
        if ($broken === null || !in_array($broken, array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true)) { return; }
        $broken = null;
        throw new Illuminate\Database\QueryException('sqlite', $query->sql, [], new PDOException('Synthetic lock timeout'));
    });
    foreach (['mergePurchaseEvidence', 'finishObserved'] as $stop) {
        $op = $pending('overdue-'.strtolower($stop));
        $broken = $stop; $now = $clock->now()->getTimestamp();
        try { $restart->run($op->id); } catch (Illuminate\Database\QueryException) {}
        same([null, ['TP_GetOrder'], $expected($now-86400, 'pending', $now+86400, null)], [$broken, $observe->calls, $view($op->fresh(), $now)], $stop.': the next check is due a day later');
        $clock->instant = $clock->now()->modify('+1 day');
        $r = $restart->run($op->id); $now = $clock->now()->getTimestamp();
        same([['TP_GetOrder', 'TP_GetOrder'], $expected($now, 'pending', $now+86400, null)], [$observe->calls, $view($r, $now)], $stop.': that check reads the transfer again');
    }

    $op = $pending('overdue-outage');
    $observe->fault = 'down';
    $r = $restart->run($op->id);
    same(['TP_GetOrder'], $observe->calls, 'An overdue outage does not scan ownership or charges');
    same($expected($clock->now()->getTimestamp(), 'unavailable', null, 'transfer_status_unavailable'), $view($r, $clock->now()->getTimestamp()), 'Outage is visible and escalates');
    same(null, $refunds->creditRejected($r->id), 'An outage cannot authorize credit');

    $op = $pending('overdue-funding');
    $payment = App\Models\InvoiceTransaction::where('invoice_id', $op->invoice_id)->sole();
    DB::table('invoice_transactions')->where('id',$payment->id)->update(['status'=>'failed']);
    App\Models\InvoiceTransaction::create(['invoice_id'=>$op->invoice_id,'amount'=>$payment->amount,'fee'=>'0.00','status'=>'succeeded']);
    $r = $restart->run($op->id);
    same([], $observe->calls, 'A fully funded invoice with a replaced original payment cannot authorize an overdue read');
    same('transfer_authority_changed', $view($r, $clock->now()->getTimestamp())['stop_reason'], 'Changed funding stops the timer');

    $op = $pending('overdue-rejection');
    $before = nativeFinancialSnapshot($op); $sent = $state->calls;
    $observe->fault = 'reject';
    $r = $restart->run($op->id);
    same('transfer_rejection_unreconciled', $view($r, $clock->now()->getTimestamp())['stop_reason'], 'Rejection with empty history needs review');
    same(null, $refunds->creditRejected($r->id), 'A rejection hint does not authorize a credit');
    same([$sent, $before], [$state->calls, nativeFinancialSnapshot($r)], 'A rejection hint leaves payments, credits and sends unchanged');

    $op = $pending('overdue-disabled');
    config(['domains.enom_identity.environment' => null]);
    $r = $restart->run($op->id);
    same([], $observe->calls, 'Disabled TEST transfer reads stop at the installed reader guard');
    same(null, $view($r, $clock->now()->getTimestamp())['next_read_at'], 'The installed reader refusal needs review');

    $op = $pending('overdue-price');
    $observe->fault = ''; $observe->unowned = false; $observe->orders = 1; $observe->charge = '10.95';
    $r = $restart->run($op->id);
    same('uncertain', $r->state, 'A late status and a different charge cannot settle automatically');
    unset($observe->charge);

    $op = $pending('overdue-short-term');
    $observe->fault = 'short'; $observe->unowned = false; $observe->orders = 1;
    $r = $restart->run($op->id);
    same('uncertain', $r->state, 'Completed status with a contradictory term cannot settle');
    same(null, TransferPolling::schedule($r, $clock->now()->getTimestamp())['next_read_at'], 'Unproved completion goes to review');

    $op = $pending('overdue-generation');
    DB::table('domains_domains')->where('id', $op->domain_id)->increment('authority_generation');
    same('transfer_authority_changed', $view($op->fresh(), $clock->now()->getTimestamp())['stop_reason'], 'Changed holding generation stops the published schedule');
    $restart->run($op->id);
    same([], $observe->calls, 'A stale generation cannot read');

    $op = $pending('overdue-cutoff');
    $clock->instant = new DateTimeImmutable('@'.(TransferPolling::deadline($op)+7*86400));
    $r = $restart->run($op->id);
    same([], $observe->calls, 'Restart at cutoff never reads or backfills missed days');
    same('transfer_followup_expired', TransferPolling::schedule($r, $clock->now()->getTimestamp())['stop_reason'], 'Cutoff exposes the review reason');
    same(null, $refunds->creditRejected($r->id), 'Elapsed time cannot authorize a refund');
    $restart->resume($op->id, 'provider_facts_updated');
    $r = $restart->run($op->id);
    expect(in_array('GetDomainInfo', $observe->calls, true), 'An explicit check after cutoff keeps full reconciliation');
    same(1, count($r->policy['reconciliation_resumptions']), 'Explicit post-cutoff read is audited once');
    same(null, $view($r, $clock->now()->getTimestamp())['next_read_at'], 'A staff check cannot extend the timer');

    // Leave the locked reservation in storage, as if the worker died after a delayed wire.
    $op = $pending('overdue-crash');
    $reservedAt = $clock->now()->getTimestamp();
    $claims->locked($op->id, function ($row) use ($clock, $reservedAt): void {
        $attempt = \Paymenter\Extensions\Servers\Domains\Operations\Authority\AcquisitionAttempt::of((int) $row->id, 'transfer', true);
        $writer = new \Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationWriter($clock);
        $writer->openRead($attempt->facts->token, $clock->now()->modify('+'.OperationReconciliation::READ_SECONDS.' seconds'));
        TransferPolling::reserve($row, $reservedAt);
    });
    $wireDeadline = TransferPolling::readUntil($op->fresh());
    $clock->instant = new DateTimeImmutable('@'.($wireDeadline - 1));
    $attempt = \Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\ReconciliationEvidence::attempt($op, $op->domain, $binding);
    $context = requestContext($binding, CallConsumer::Staff, $clock, new DateTimeImmutable('@'.$wireDeadline));
    $readBindings->reader($op->server_id)->reconcile($attempt, $context, mode: \Paymenter\Extensions\Servers\Domains\Registrars\Contract\StatusRead::Overdue);
    $clock->instant = new DateTimeImmutable('@'.($reservedAt + 86400));
    $restart = new OperationReconciliation($claims, $readBindings, $clock);
    $restart->run($op->id);
    same(['TP_GetOrder'], $observe->calls, 'A day from reservation is too early after a delayed physical read');
    $next = TransferPolling::schedule($op->fresh(), $clock->now()->getTimestamp())['next_read_at'];
    expect($next >= $wireDeadline - 1 + 86400 && $next <= $wireDeadline + 86400, 'Restart waits a full day from the last possible admission');
    $clock->instant = new DateTimeImmutable('@'.$next);
    $restart->run($op->id);
    same(['TP_GetOrder','TP_GetOrder'], $observe->calls, 'The abandoned check can run again at its safe due time');
    echo "Bounded overdue transfer checks passed.\n";
};
// Real parser, send guard are needed to test checkout headroom.
$cases['daily'] = static function () use (&$clock, &$cohort, &$i, &$op, &$prepare, &$observe, &$before, &$r, &$reconcile, &$budget, &$token, &$binding): void {
    app()->instance(Clock::class,$clock);$cohort=[];
    for($i=0;$i<5;$i++){
        $op=$prepare(placeholderComFixtureName('daily-watch-'.$i.'-placeholder.com'));$observe->fault='pending';$observe->unowned=true;$observe->orders=20;$observe->countSends=true;
        $before=Limit::usage('account-enom')['day'];$r=$reconcile->run($op->id);
        same(1,Limit::usage('account-enom')['day']-$before,'Normally pending transfers spend one status read, not a history scan');
        same(['TP_GetOrder'],$observe->calls,'Pending polling reads neither charge history nor ownership');
        same(false,$r->policy['reconciliation']['staff_alert'],'A normal wait stays automatic');$cohort[]=$r;
    }
    // First-poll contention must retain the one-read path; a full twenty-order scan cannot fit six reads.
    $op=$prepare(placeholderComFixtureName('first-deferred-watch-placeholder.com'));$observe->fault='pending';$observe->unowned=true;$observe->orders=20;$observe->countSends=true;
    $budget=new AccountReadBudget($clock);$before=Limit::usage('account-enom')['day'];
    for($i=0;$i<AccountReadBudget::SEARCH_AND_BACKGROUND_LIMIT;$i++){$token=$budget->acquire($binding,RequestOrigin::Background);$budget->release($binding,RequestOrigin::Background,$token);}
    $r=$reconcile->run($op->id);same([],$observe->calls,'First capacity refusal makes no provider read');
    same(0,$r->policy['reconciliation']['polls'],'First refusal has no completed pending check');
    $clock->instant=$clock->now()->modify('+61 seconds');
    app()->instance(Runtime::class,new Runtime);app()->instance(ReadLimiter::class,new AccountReadBudget($clock,6));
    $r=$reconcile->run($op->id);
    same(['TP_GetOrder'],$observe->calls,'A refused first pending check retries with one status read under the six-read guard');
    same(1,Limit::usage('account-enom')['day']-$before,'First refusal and recovery spend only one send');
    same(1,$r->policy['reconciliation']['polls'],'The first pending check completes without staff recovery');
    same(false,$r->policy['reconciliation']['staff_alert'],'Recovered ordinary pending needs no staff action');
    app()->instance(ReadLimiter::class,new AccountReadBudget($clock,48));
    $op=$cohort[0];$observe->name=$op->domain->domain;$clock->instant=new DateTimeImmutable('@'.$op->policy['reconciliation']['next_at']);
    // Background reads have used their part of the day. This transfer was sent, so its check is paid work and still goes.
    DB::table(EnomLiveCallSchema::TABLE)->where('account',hash('sha256',"enom\0test\0account-enom"))->update(['used'=>600]);$observe->calls=[];
    same(false,CallConsumer::Holding->open($binding),'Scheduled refreshes leave the rest to paid work');
    $reconcile->run($op->id);same([['TP_GetOrder'],601],[$observe->calls,Limit::usage('account-enom')['day']],'A sent transfer is still checked');
    echo "Light pending polling and paid transfer checks passed.\n";
};
nativeFixtureCases($cases, compact('clock', 'observe', 'state', 'reconcile'));
$nativeSuccessful = true;
