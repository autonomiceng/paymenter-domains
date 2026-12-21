<?php
// Refund credit decisions under database contention: one fresh retry, then the next scan. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/operation-fixture.php';

use App\Models\{Credit, Gateway, Invoice, InvoiceTransaction, Role};
use Illuminate\Database\{DeadlockException, QueryException};
use Illuminate\Support\Facades\{Cache, DB};
use Paymenter\Extensions\Servers\Domains\Models\{Account, Operation};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Money\{InvoiceMoney, MoneyDecisions};
use Paymenter\Extensions\Servers\Domains\Money\Native\{MoneyOutcome, MoneyRequest, MoneyScope, MoneyScopeChanged};
use Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\{HoldingLocks, NativeIntentSchema};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReviewRefused;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{AcquisitionRetirement, UnpaidAcquisitionProof};

require __DIR__.'/Support/money-receipt.php';
class ContentionCreditGateway extends MoneyReceiptGateway
{
    public static ?int $held = null;
    public function receiptLedgerProjection(Invoice $invoice):array {return $this->receiptLedger($invoice);}
    public function receiptLedger(Invoice $invoice): array
    {
        $row = InvoiceTransaction::where('invoice_id',$invoice->id)->whereHas('gateway',fn($q)=>$q->where('extension','AeStripe'))->where('amount','>',0)->first();
        if(!$row){return [];}
        return [['invoice_id'=>$invoice->id, 'user_id'=>$invoice->user_id, 'currency'=>'USD', 'payment_intent_id'=>$row->transaction_id,
            'allocation_key'=>'stripe:dispute:synthetic_hold', 'state'=>self::$held===$invoice->id?'open':'won', 'amount_minor'=>PricingRule::minor($row->amount)]];
    }
}
class_alias(ContentionCreditGateway::class, 'Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe');
$gateway = Gateway::create(['extension'=>'AeStripe', 'name'=>'Offline credit', 'type'=>'gateway', 'enabled'=>true]);
$staff = commerceUser();
$staff->update(['role_id'=>Role::create(['name'=>'Refund retry', 'permissions'=>['admin.domains.view','admin.domains.manage','admin.invoices.update',
    StaffOperationReview::permission('credit')]])->id]);
$refunds = new Refunds($clock); app()->instance(Refunds::class, $refunds);
NativeIntentSchema::install();
$retirement = new AcquisitionRetirement($clock); app()->instance(AcquisitionRetirement::class, $retirement);
$account = Account::where('server_id', $tlds[0]->server_id)->sole();
$balance = static fn(): int => PricingRule::minor((string)(Credit::where('user_id',$user->id)->value('amount') ?? '0.00'));
$repaired = static fn(Operation $op): bool => DB::table('domains_obligation_alerts')->where('operation_id',$op->id)->where('code','refund_repair')->whereNull('resolved_at')->exists();
$busy = static function(string $state, int $driver, bool $wrapped = false): Throwable {
    $cause = new PDOException('Synthetic database error', $state === '40001' ? 40001 : 0); $cause->errorInfo = [$state, $driver, 'Synthetic'];
    $error = new QueryException('sqlite', 'synthetic credit write', [], $cause);
    return $wrapped ? new DeadlockException($error->getMessage(), 0, $error) : $error;
};
// Fail the first $fails credit writes with $error; each attempt must own the only open transaction.
$attempts = 0; $inject = null;
Credit::saved(static function() use (&$inject): void { $inject?->__invoke(); });
$failing = static function(int $fails, Throwable $error) use (&$attempts, &$inject): void {
    $attempts = 0;
    $inject = static function() use (&$attempts, $fails, $error): void {
        $attempts++; same(1, DB::transactionLevel(), 'The credit write runs in the one outer transaction');
        if ($attempts <= $fails) { throw $error; }
    };
};
$rejected = static function(string $name) use ($new, $gateway, $refunds, $staff): Operation {
    $op = $new($name); $op->update(['state'=>'held','safe_code'=>'staff_review']);
    DB::table('invoice_transactions')->where('invoice_id',$op->invoice_id)->update(['gateway_id'=>$gateway->id, 'transaction_id'=>'synthetic_'.$op->id]);
    // An open dispute keeps the credit waiting after the staff decision commits.
    ContentionCreditGateway::$held = (int)$op->invoice_id; $refunds->refundHeld($staff, $op->id, 'customer_cancelled'); ContentionCreditGateway::$held = null;
    return $op->fresh();
};
$closed = static function(string $name) use ($new, $gateway, $retirement): Operation {
    $op = $new($name, false);
    DB::transaction(fn()=>\App\Models\Invoice::findOrFail($op->invoice_id)->update(['status'=>'cancelled']));
    DB::table('services')->where('id',$op->service_id)->update(['status'=>'cancelled']);
    $retirement->retire($op->domain_id);
    InvoiceTransaction::create(['invoice_id'=>$op->invoice_id, 'amount'=>'3.00', 'fee'=>'0.00', 'status'=>'succeeded', 'gateway_id'=>$gateway->id, 'transaction_id'=>'synthetic_closed_'.$op->id]);
    return $op->fresh();
};

// A completed request never closes: the staff refund is refused, and no state, funding or money changes.
$done = $new('owner-refused-close-placeholder.com'); DB::table('domains_operations')->where('id', $done->id)->update(['state' => 'succeeded']);
$money = $nativeMoney(); $credit = $balance(); $funding = MoneyFacts::evidence($done->fresh());
commerceReject(fn () => $refunds->refundHeld($staff, $done->id, 'customer_cancelled'));
same(['succeeded', $funding, $money, $credit], [$done->fresh()->state, MoneyFacts::evidence($done->fresh()), $nativeMoney(), $balance()], 'A refused close changes nothing');

// One deadlock: the whole transaction rolls back and the fresh retry credits exactly once, with no repair.
$op = $rejected('contention-once-placeholder.com'); $before = $balance();
$failing(1, $busy('HY000', 1213));
$refunds->retryPending($op->id - 1, 1); $inject = null;
same(2, $attempts, 'A deadlock is retried once');
same($before + PricingRule::minor($op->amount), $balance(), 'The retry credits exactly once');
same(false, $repaired($op), 'Contention is not a repair');

// Two lock wait timeouts: nothing commits and the debt remains. The next sweep finishes it.
$op = $rejected('contention-twice-placeholder.com'); $before = $balance(); $money = $nativeMoney(); $funding = MoneyFacts::evidence($op->fresh());
$failing(2, $busy('HY000', 1205));
same(0, $refunds->retryPending($op->id - 1, 1), 'A deferred refund reports nothing credited'); $inject = null;
same([$money, $funding], [$nativeMoney(), MoneyFacts::evidence($op->fresh())], 'A deferred refund commits no money or funding');
same(false, $repaired($op), 'Exhausted contention is not a repair');
// Deferred again during the real refund scan: no money or repair changes.
$failing(2, $busy('40001', 0, true));
$refunds->retryPending($op->id - 1, 1); $inject = null;
same([$money,$funding,false],[$nativeMoney(),MoneyFacts::evidence($op->fresh()),$repaired($op)],'A repeated scan deferral changes nothing');
// Operations-only mode uses the same scan without requiring observation enrollment.
expect(in_array($op->id,fixtureCandidates('refund')[$account->server_id]??[],true),'Shared refund scan selects deferred debt');
(new \Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork($clock,new \Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts))->tickOperations();
same($before+PricingRule::minor($op->amount),$balance(),'Operations-only scan credits the deferred debt');
same([0,$before+PricingRule::minor($op->amount)],[$refunds->retryPending($op->id-1,1),$balance()],'The next refund scan cannot credit recovered debt twice');

// A staff retry that meets contention says to try again without a repair.
$op = $rejected('contention-staff-placeholder.com'); $before = $balance();
$review = new StaffOperationReview((int)$staff->id, $op->domain_id, $op->id, 'credit',
    StaffOperationReview::ticket((int)$staff->id, $op->domain_id, $op->id, 'credit', StaffOperationReview::stamp($op->fresh(), $op->domain->fresh()), $clock), 'Reviewed current evidence', $clock);
$failing(2, $busy('HY000', 1213));
try { $refunds->creditRejected($op->id, $review); throw new LogicException('Expected a try-again refusal'); }
catch (StaffReviewRefused $e) { same(MoneyDecisions::BUSY, $e->getMessage(), 'Staff are told to try again'); }
$inject = null;
same([$before, false], [$balance(), $repaired($op)], 'A busy staff retry changes nothing');

// A real failure records the repair, today's staff path.
$failing(1, $busy('23000', 1062));
$refunds->retryPending($op->id - 1, 1); $inject = null;
same([1, true], [$attempts, $repaired($op)], 'A permanent error is not retried and records a repair');

// The closed receipt remains in its own bounded scan after contention.
$op = $closed('contention-closed-placeholder.com'); $before = $balance(); fixtureScan('closed_credit',(int)$account->server_id,$op->id-1);
$failing(2, $busy('HY000', 1213)); $refunds->creditRetired($account); $inject = null;
same([$before,false],[$balance(),$repaired($op)],'Deferred closed receipt makes no credit or repair');
$refunds->creditRetired($account); $refunds->creditRetired($account);
same($before + 300,$balance(),'Closed-receipt scan credits the deferred payment once');

// The runner opens the only transaction.
$ran = false; $nested = static function() use (&$ran) { $ran = true; };
try { DB::transaction(fn() => MoneyDecisions::run(new MoneyRequest($op->domain, released: true), $nested)); throw new RuntimeException('Expected nesting refusal'); }
catch (LogicException) {}
same(false, $ran, 'A runner inside a transaction is refused before its decision runs');
$inner = MoneyDecisions::run(new MoneyRequest($op->domain, released: true), fn() => MoneyDecisions::run(new MoneyRequest($op->domain, released: true), $nested));
same([MoneyOutcome::Failed, LogicException::class, false], [$inner->outcome, $inner->error ? $inner->error::class : null, $ran], 'A runner inside a runner is refused before its decision runs');
same(0, DB::transactionLevel(), 'No transaction is left open');

// After commit the decision has ended, so dispatch can start a separate money decision.
$after = null;
$outer = MoneyDecisions::run(new MoneyRequest($op->domain, released: true), static function() use ($op, &$after): bool {
    DB::afterCommit(static function() use ($op, &$after): void {
        same(0, DB::transactionLevel(), 'After-commit dispatch is outside the active decision');
        $after = MoneyDecisions::run(new MoneyRequest($op->domain, released: true), static fn() => true);
    });
    return true;
});
same([MoneyOutcome::Applied, MoneyOutcome::Applied, true], [$outer->outcome, $after?->outcome, $after?->value], 'After-commit dispatch can run another money decision');
$thrown = MoneyDecisions::run(new MoneyRequest($op->domain, released: true), static fn() => throw new RuntimeException('Synthetic decision failure'));
same([MoneyOutcome::Failed, 0], [$thrown->outcome, DB::transactionLevel()], 'A failed decision clears its active state after rollback');

// Invoice scope: native receipt invoice-first order, with only the request's invoice, its items and payments. Reuses the closed order above.
$other = Operation::where('invoice_id', '!=', $op->invoice_id)->whereNotNull('invoice_id')->orderBy('id')->firstOrFail();
$scoped = static fn(int $invoice) => new MoneyRequest($op->domain, released: true, scope: MoneyScope::Invoice, invoiceId: $invoice, retryRecord: 'refund_closed');
$tables = []; $tracing = false; $attempts = [];
DB::listen(static function($q) use (&$tables, &$tracing, &$attempts): void {
    if ($tracing && preg_match('/^select .*? from "([a-z_]+)"/', $q->sql, $m)) { $tables[] = $m[1]; if ($attempts !== []) { $attempts[array_key_last($attempts)][] = $m[1]; } }
});
// Each outer transaction the money runner opens is one attempt.
Illuminate\Support\Facades\Event::listen(Illuminate\Database\Events\TransactionBeginning::class, static function() use (&$tracing, &$attempts): void {
    if ($tracing && DB::transactionLevel() === 1) { $attempts[] = []; }
});
$view = static function(array $l) use ($op, &$tracing): array {
    $tracing = false;
    return [$l['invoices']->pluck('id')->all(), $l['items']->pluck('invoice_id')->unique()->values()->all(), $l['transactions']->pluck('invoice_id')->unique()->values()->all(),
        InvoiceMoney::load($l, (int)$op->invoice_id), $l['stamp'], $l];
};
$tracing = true; $narrow = MoneyDecisions::run($scoped((int)$op->invoice_id), $view)->value;
$wide = MoneyDecisions::run(new MoneyRequest($op->domain, released: true), $view)->value;
same([[(int)$op->invoice_id], [(int)$op->invoice_id], [(int)$op->invoice_id]], array_slice($narrow, 0, 3), 'Invoice scope locks only its invoice, items and payments');
same(true, in_array((int)$other->invoice_id, $wide[0], true), 'Full scope still locks every owner invoice');
same($wide[3], $narrow[3], 'Both scopes give the same invoice money');
same(false, $wide[4] === $narrow[4], 'A scoped stamp never matches a full one');
$at = static fn(string $t) => array_search($t, $tables, true);
same([1, true, true], [count(array_keys($tables, 'invoices', true)), $at('users') < $at('credits') && $at('credits') < $at('invoices'), $at('invoices') < $at('services')], 'Scoped locks take the owner and credit, then the invoice, then services');
same(false, in_array('invoices', array_slice($tables, (int)$at('services')), true), 'No invoice is locked after services');
// The context ends with its transaction.
foreach ([$narrow, $wide] as $ended) {
    try { DB::transaction(fn() => InvoiceMoney::load($ended[5], (int)$op->invoice_id)); throw new RuntimeException('A later transaction accepted ended money locks.'); } catch (MoneyScopeChanged) {}
}
// Reading another invoice or owner-wide billing reruns the decision once on the full scope, never as missing debt.
foreach ([fn(array $l) => InvoiceMoney::load($l, (int)$other->invoice_id)['settled'], fn(array $l) => UnpaidAcquisitionProof::paid($l)] as $read) {
    $scopes = []; $tables = []; $attempts = []; $tracing = true;
    $result = MoneyDecisions::run($scoped((int)$op->invoice_id), function(array $l) use (&$scopes, $read) { $scopes[] = $l['money']->invoiceId(); return [$read($l)]; });
    $tracing = false;
    $ownerFirst = static fn(array $t): bool => ($owner = array_search('users', $t, true)) !== false && in_array('invoices', $t, true)
        && array_filter(array_keys($t, 'invoices', true), static fn(int $i) => $i < $owner) === [];
    expect(count($attempts) === 2 && array_filter($attempts, fn(array $t) => !$ownerFirst($t)) === [],
        'Within each transaction, scoped and widened, the owner is locked before every invoice: '.json_encode($attempts));
    same([MoneyOutcome::Applied, [(int)$op->invoice_id, null]], [$result->outcome, $scopes], 'A scope miss reruns on the full scope');
}
// An invoice that is not the owner's ends the scoped attempt before any later lock; the full attempt decides.
$scopes = [];
$result = MoneyDecisions::run($scoped(DB::table('invoices')->insertGetId([...array_diff_key((array)DB::table('invoices')->find($op->invoice_id), ['id'=>0]), 'user_id'=>$staff->id, 'number'=>null])), function(array $l) use (&$scopes) { $scopes[] = $l['money']->invoiceId(); return true; });
same([MoneyOutcome::Applied, [null]], [$result->outcome, $scopes], 'A changed invoice owner runs only the full attempt');
// A closed order whose discovery named another of the owner's invoices reruns on the full scope and is credited once.
$miss = $closed('contention-scope-miss-placeholder.com'); $before = $balance();
$stale = Operation::findOrFail($miss->id); $stale->invoice_id = (int) Invoice::where('user_id', $miss->domain->user_id)->where('id', '!=', $miss->invoice_id)->orderBy('id')->value('id');
(new ReflectionMethod(Refunds::class, 'creditClosed'))->invoke($refunds, $stale);
same([$before + 300, false], [$balance(), $repaired($miss)], 'A closed order outside its scope is credited on the full scope, not skipped');
$declared = new MoneyRequest($op->domain, scope: MoneyScope::Invoice, invoiceId: (int)$op->invoice_id, retryRecord: 'dispute_recovery');
same('dispute_recovery',$declared->retryRecord,'An invoice decision names its existing retry scan');
foreach ([fn() => new MoneyRequest($op->domain, retryRecord: '', scope: MoneyScope::Invoice, invoiceId: (int)$op->invoice_id),
    fn() => new MoneyRequest($op->domain, staffId: (int)$staff->id, retryRecord: 'dispute_recovery', scope: MoneyScope::Invoice, invoiceId: (int)$op->invoice_id),
    fn() => new MoneyRequest($op->domain, scope: MoneyScope::Invoice), fn() => new MoneyRequest($op->domain, staffId: (int)$staff->id, scope: MoneyScope::Invoice, invoiceId: (int)$op->invoice_id),
    fn() => new MoneyRequest($op->domain, scope: MoneyScope::Invoice, invoiceId: (int)$op->invoice_id)] as $refused) {
    try { $refused(); throw new RuntimeException('Expected a refused scope'); } catch (LogicException $e) { same(false, $e instanceof MoneyScopeChanged, 'A malformed scope request is refused'); }
}
same(0, DB::transactionLevel(), 'No transaction is left open');
echo "Refund contention retries once, then leaves the debt for the next sweep.\n";
$nativeSuccessful = true;
