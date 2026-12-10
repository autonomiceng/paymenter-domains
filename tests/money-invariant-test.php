<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/renewal-execution.php';
require __DIR__.'/Support/money-receipt.php';
require_once __DIR__.'/Support/fixture-checkpoint.php';

use App\Models\{Credit, Gateway, Invoice, InvoiceTransaction, Role};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Services\{FundsWaits, HoldingDeparture, HoldingLocks, InvoiceMoney, PricingRule, Refunds};

// The AE owner uses process-local observations. The native runner disables network I/O.
function fixtureMoneyRecord(array $rows,array $peers,array $ledger,bool $owner=false,int $total=0,array $external=[]):array {
    $facts=MoneyReceiptGateway::fixtureFacts($rows,$ledger);
    return InvoiceMoney::record($rows,$peers,$ledger,$owner,$total,false,$facts,false,array_merge(...array_column($peers,'decisions')),$external);
}
class InvariantReceiptGateway extends MoneyReceiptGateway
{
    public static array $observations = [];
    public static array $requests = []; public static array $ledger = []; public static bool $unreadable = false;
    public static int $ledgerLocks=0; public static int $conflicts = 0; public static array $lostRows = [];
    public function lostDisputes(int $afterAt,string $afterKey,int $limit):array
    {
        same(0,DB::transactionLevel(),'Discovery runs outside money transactions');
        return array_slice(array_values(array_filter(self::$lostRows,fn($e)=>$e['updated_at']>$afterAt||$e['updated_at']===$afterAt&&strcmp($e['payment_intent_id'].':'.$e['allocation_key'],$afterKey)>0)),0,$limit);
    }
    public function allocateReceiptReturn(Invoice $invoice, string $receipt, string $key, int $minor, ?array $prepared = null): array
    {
        self::$requests[$key] = ['receipt'=>$receipt, 'amount'=>$minor];
        return parent::allocateReceiptReturn($invoice, $receipt, $key, $minor, $prepared);
    }
    public function receiptLedger(Invoice $invoice): array
    { self::$ledgerLocks++;expect(DB::transactionLevel() > 0, 'Ledger reads require the caller transaction');return $this->receiptLedgerProjection($invoice); }
    public function receiptLedgerProjection(Invoice $invoice):array
    {
        if(self::$conflicts>0){self::$conflicts--; $e=new PDOException('Synthetic contention');$e->errorInfo=['40001',1213,'Synthetic'];throw $e;}
        if (self::$unreadable) { throw new RuntimeException('Synthetic unreadable ledger'); }
        $ledger = [...array_filter(self::$ledger,fn($e)=>$e['invoice_id']===(int)$invoice->id),...parent::receiptLedger($invoice)];
        foreach (self::$observations as $receipt=>$observations) {
            foreach ($observations as $o) {
                if ($o['invoice_id'] === (int)$invoice->id && InvoiceTransaction::where('invoice_id',$invoice->id)
                    ->where('transaction_id',$receipt)->first()?->gateway?->extension === 'AeStripe') {
                    $ledger[] = [...$o, 'allocation_key'=>'stripe:'.$o['kind'].':'.$o['id'], 'state'=>$o['status']];
                }
            }
        }
        return $ledger;
    }
    public function receiptReversalProjection(Invoice $invoice,string $receipt):array {return $this->receiptReversals($invoice,$receipt);}
    public function receiptReversals(Invoice $invoice, string $receipt): array
    {
        return array_values(array_filter(self::$observations[$receipt]??[],fn($o)=>$o['invoice_id']===(int)$invoice->id));
    }
}
class InvariantCreditGateway extends MoneyReceiptGateway
{
    public function receiptLedger(Invoice $invoice):array {throw new LogicException('Native credit gateway must not be read as AE');}
}
class_alias(InvariantReceiptGateway::class, 'Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe');
class_alias(InvariantCreditGateway::class, 'Paymenter\\Extensions\\Gateways\\InvariantCredit\\InvariantCredit');
$receiptGateway = Gateway::create(['extension'=>'AeStripe', 'name'=>'Offline receipt', 'type'=>'gateway', 'enabled'=>true]);
$creditGateway = Gateway::create(['extension'=>'InvariantCredit', 'name'=>'Offline credit', 'type'=>'gateway', 'enabled'=>true]);
$movement = static function(int $invoice,string $key,int $minor,?int $gateway=null,bool $credit=false):void {
    DB::table('invoice_transactions')->updateOrInsert(['invoice_id'=>$invoice,'transaction_id'=>$key],
        ['amount'=>PricingRule::decimal($minor),'status'=>'succeeded','gateway_id'=>$gateway,'fee'=>'0.00','is_credit_transaction'=>$credit,'updated_at'=>now(),'created_at'=>now()]);
};
$staff = commerceUser();
$role = Role::create(['name'=>'Invariant refunds', 'permissions'=>['admin.domains.manage', 'admin.invoices.update']]);
$staff->update(['role_id'=>$role->id]);
$refunds = new Refunds($clock);
$balance = static fn(): int => PricingRule::minor((string) (Credit::where('user_id', $user->id)->where('currency_code', 'USD')->value('amount') ?? '0.00'));
app()->instance(\Paymenter\Extensions\Servers\Domains\Services\Reminders::class,new \Paymenter\Extensions\Servers\Domains\Services\Reminders($clock,$bindings));
$projectionChecks = 0; $projectionFailures = [];
$assertProjection = static function($expected, $actual, string $message) use (&$projectionFailures): void {
    if ($expected !== $actual) {
        $projectionFailures[] = $message;
        echo 'PROJECTION_FAIL '.json_encode(compact('expected','actual','message'), JSON_THROW_ON_ERROR)."\n";
    }
};
$failures = []; $checks = 0; $steps = 0; $cases = 0; $coverage = [];

// Build each starting invoice once. Restore its committed rows before running a new action trace.
$empty = nativeFixtureCheckpoint();
$startingInvoices = [];
foreach (['ordinary', 'late', 'closed'] as $mode) {
    $empty();
    $clock->instant = $now;
    activeCommerceFacts($now, $now->modify('+30 days'), $ports);
    $name = 'money-invariant-'.$mode.'-placeholder.com';
    if ($mode === 'ordinary') {
        $op = $new($name, false);
        $op->update(['state'=>'held', 'safe_code'=>'staff_review']);
    } else {
        [$op] = $makeRenewal($name, false);
    }
    if ($mode === 'late') {
        $cycles->retireUnpaid($op->id);
    } else {
        DB::table('invoices')->where('id', $op->invoice_id)->update(['status'=>'paid']);
    }
    $startingInvoices[$mode] = [nativeFixtureCheckpoint(), $op->id, $clock->instant, Carbon\Carbon::now()->toImmutable()];
}

// The oracle reads actual native payouts and the credit balance for this isolated invoice.
$run = static function (int $seed, string $mode, array $actions) use (
    $startingInvoices, $clock, $refunds, $staff, $balance, $receiptGateway, $creditGateway, $movement,
    &$failures, &$checks, &$steps, &$cases, &$coverage, &$projectionChecks, $assertProjection
): void {
    $cases++;
    MoneyReceiptGateway::$returns = []; MoneyReceiptGateway::$lost = false;
    MoneyReceiptGateway::$outcome = 'refunded'; MoneyReceiptGateway::$onAllocated = null;
    InvariantReceiptGateway::$observations = []; InvariantReceiptGateway::$requests = []; MoneyReceiptGateway::$disputes=[];
    [$restore, $operationId, $clock->instant, $nativeNow] = $startingInvoices[$mode];
    $restore();
    Carbon\Carbon::setTestNow($nativeNow);
    Carbon\CarbonImmutable::setTestNow($nativeNow);
    $op = \Paymenter\Extensions\Servers\Domains\Models\Operation::findOrFail($operationId);
    $invoice = Invoice::findOrFail($op->invoice_id);
    $gross = PricingRule::minor($op->amount);
    $beforeCredit = $balance(); $receipts = []; $trace = []; $seen = []; $closing = false; $previousOut = 0;
    $record = static function (string $rule, array $facts) use (&$failures, &$seen, &$trace, $seed, $mode): void {
        if (isset($seen[$rule][$facts['out']])) { return; }
        $seen[$rule][$facts['out']] = true;
        $failure = ['seed'=>$seed, 'mode'=>$mode, 'rule'=>$rule, 'sequence'=>$trace, 'facts'=>$facts];
        $failures[] = $failure;
        echo 'INVARIANT_FAIL '.json_encode($failure, JSON_THROW_ON_ERROR)."\n";
    };
    foreach ($actions as $action) {
        $steps++; $coverage[$action[0]] = ($coverage[$action[0]] ?? 0) + 1;
        // Fractions are relative to the actual issued line, not a duplicated fixture price.
        $kind = $action[0]; $trace[] = $action; $error = null;
        try {
            if ($kind === 'payment' || $kind === 'late_payment') {
                [, $label, $minor, $destination] = $action;
                $minor = $minor === 'full' ? $gross : ($minor === 'half' ? intdiv($gross, 2) : ($minor === 'rest' ? $gross-intdiv($gross, 2) : $minor));
                $observed=in_array($label,array_column(array_filter($actions,fn($a)=>in_array($a[0],['open','lost','won','external_refund'],true)),1),true);
                $gateway = $destination === 'refund' || $observed ? $receiptGateway : $creditGateway;
                $receipt = 'synthetic_receipt_'.$cases.'_'.$label;
                InvoiceTransaction::create(['invoice_id'=>$invoice->id, 'amount'=>PricingRule::decimal($minor),
                    'fee'=>'0.00', 'status'=>'succeeded', 'gateway_id'=>$gateway->id, 'transaction_id'=>$receipt]);
                $receipts[$label] = ['receipt'=>$receipt, 'amount'=>$minor, 'dispute'=>null, 'lost'=>0];
                if($observed&&$destination==='credit'){InvariantReceiptGateway::$observations[$receipt]=[['kind'=>'refund','id'=>'synthetic_failed_'.$label,'status'=>'failed',
                    'invoice_id'=>(int)$invoice->id,'user_id'=>(int)$invoice->user_id,'payment_intent_id'=>$receipt,'currency'=>'usd','amount_minor'=>$minor,'credited_minor'=>0]];}
            } elseif (in_array($kind, ['open', 'lost', 'won', 'external_refund'], true)) {
                [, $label, $minor] = $action; $r = &$receipts[$label];
                $minor = $minor === 'full' ? $r['amount'] : $minor;
                $r['dispute'] = $kind === 'external_refund' ? null : $kind;$r['open_minor']=$kind==='open'?$minor:0; $r['lost'] = in_array($kind, ['lost','external_refund'], true) ? $minor : 0;
                $o = [
                    'kind'=>$kind === 'external_refund' ? 'refund' : 'dispute', 'id'=>'synthetic_dispute_'.$cases.'_'.$label, 'status'=>$kind === 'external_refund' ? 'refunded' : $kind, 'needs_review'=>$kind !== 'won',
                    'invoice_id'=>(int) $invoice->id, 'user_id'=>(int) $invoice->user_id,
                    'payment_intent_id'=>$r['receipt'], 'currency'=>'usd', 'amount_minor'=>$minor, 'credited_minor'=>0,
                ];
                // AE keeps every observation; a dispute updates its own row in place.
                InvariantReceiptGateway::$observations[$r['receipt']] = [...array_filter(InvariantReceiptGateway::$observations[$r['receipt']] ?? [], fn($x)=>[$x['kind'],$x['id']] !== [$o['kind'],$o['id']]), $o];
                MoneyReceiptGateway::disputeObservation([...$o,'allocation_key'=>'stripe:'.$o['kind'].':'.$o['id'],'state'=>$o['status']]);
                $receiptRow=$invoice->transactions()->where('transaction_id',$r['receipt'])->sole();
                if($kind==='external_refund'){DB::table('invoice_transactions')->where('id',$receiptRow->id)->update(['refunded_amount'=>PricingRule::decimal($minor)]);}
                if($kind==='lost'){$movement((int)$invoice->id,'ae-loss-'.hash('sha256',$r['receipt'].':stripe:dispute:'.$o['id']),-$minor,(int)$receiptGateway->id);}
                unset($r);
                if($kind==='lost'){
                    $e=end(InvariantReceiptGateway::$observations[$receipts[$label]['receipt']]);
                    (new \Paymenter\Extensions\Servers\Domains\Money\Returns\DisputeRecoveries($clock))->recover([...$e,'allocation_key'=>'stripe:dispute:'.$e['id'],'state'=>'lost']);
                }
            } elseif ($kind === 'close_renewal') {
                \Paymenter\Extensions\Servers\Domains\Renewal\PaymentClearance::run((int)$op->domain->user_id,static function() use ($op, $clock): void {
                    $l = HoldingLocks::take($op->domain);
                    FundsWaits::closeRenewal($l['operations']->firstWhere('id', $op->id), $l, $clock->now());
                });
                expect(FundsWaits::closedRenewal($op->fresh(), $op->domain), 'Closed renewal retains its no-send proof');
            } elseif ($kind === 'pending') {
                MoneyReceiptGateway::$outcome = 'pending';
            } elseif ($kind === 'plan_crash') {
                MoneyReceiptGateway::$onAllocated = static fn()=>throw new RuntimeException('Synthetic reply lost after acceptance');
            } elseif ($kind === 'lose_reply') {
                MoneyReceiptGateway::$lost = true;
            } elseif ($kind === 'settle') {
                foreach (MoneyReceiptGateway::$returns as $key=>$result) {
                    if ($result['state'] === 'pending') { MoneyReceiptGateway::complete($invoice, $key); }
                }
            } elseif ($kind === 'refund') {
                $closing = true; $refunds->refundHeld($staff, $op->id, 'customer_cancelled');
            } elseif ($kind === 'credit') {
                $closing = true; $refunds->creditRejected($op->id);
            } elseif ($kind === 'retry') {
                $refunds->retryPending($op->id-1, 1);
            } else {
                throw new LogicException('Unknown invariant action');
            }
        } catch (DomainException $e) {
            if (!in_array($kind, ['refund', 'credit', 'retry'], true)) { throw $e; }
            // A deficit/refusal is allowed; the independent money and progress assertions still run.
            $error = $e::class;
        } catch (RuntimeException $e) {
            if ($e->getMessage() !== 'Synthetic reply lost after acceptance') { throw $e; }
            $error = 'lost_reply';
        }
        $paid = array_sum(array_column($receipts, 'amount'));
        $lost = array_sum(array_column($receipts, 'lost'));
        $cash = 0;
        foreach (InvoiceTransaction::where('invoice_id', $invoice->id)->where('status', 'succeeded')->get() as $row) {
            $cash += PricingRule::minor($row->refunded_amount);
        }
        $cash -= array_sum(array_column(array_filter($receipts,fn($r)=>$r['dispute']===null),'lost'));
        $credit = $balance()-$beforeCredit; $out = $cash+$credit; $held = $paid-$lost-$out;
        $facts = compact('paid', 'lost', 'cash', 'credit', 'out', 'held', 'error');
        $checks += 5;
        if ($cash < 0 || $credit < 0 || $out < 0) { $record('negative_return', $facts); }
        if ($out > $paid-$lost) {
            // External loss after a completed return is an unavoidable deficit, distinct from a new payout.
            $record(in_array($kind, ['lost','external_refund'], true) ? 'external_deficit' : 'returned_exceeds_paid_less_lost', $facts);
        }
        if ($out > $previousOut && $held < 0) { $record('new_return_exceeds_available', $facts); }
        $open = (bool) array_filter($receipts, static fn($r)=>$r['dispute'] === 'open');
        $heldOwner=(bool)array_filter($receipts,static fn($r)=>$r['dispute']==='lost');
        $pending = (bool) array_filter(MoneyReceiptGateway::$returns, static fn($r)=>$r['state'] === 'pending');
        if ($open && $out > $previousOut) { $record('return_during_open_dispute', $facts); }
        // The projection consumes retained evidence; expected money still comes only from native payouts,
        // actual Credit changes and the fake gateway's independently captured accepted reservations.
        $native = InvoiceTransaction::where('invoice_id', $invoice->id)->orderBy('id')->get();
        $input = $native->map(fn($row)=>['id'=>(int)$row->id, 'amount'=>(string)$row->amount, 'status'=>$row->status->value,
            'gateway_id'=>(int)$row->gateway_id, 'transaction_id'=>$row->transaction_id, 'cardOk'=>$row->gateway_id === $receiptGateway->id,
            'refunded_amount'=>(string)$row->refunded_amount,'creditTransfer'=>(bool)$row->is_credit_transaction])->all();
        $ledger = []; $reserved = 0;
        foreach ($native as $row) {
            foreach (InvariantReceiptGateway::$observations[$row->transaction_id] ?? [] as $observation) {
                $ledger[] = [...$observation, 'gateway_id'=>(int)$row->gateway_id,
                    'allocation_key'=>'stripe:'.$observation['kind'].':'.$observation['id'], 'state'=>$observation['status']];
            }
        }
        foreach (InvariantReceiptGateway::$requests as $key=>$request) {
            $result = MoneyReceiptGateway::$returns[$key] ?? null;
            if (!$result) { continue; }
            if (!in_array($result['state'], ['refunded','credited'], true)) { $reserved += $request['amount']; }
            $ledger[] = [...$result, 'gateway_id'=>(int)$receiptGateway->id, 'payment_intent_id'=>$request['receipt'],
                'allocation_key'=>$key, 'return_key'=>$result['key']];
        }
        $reserved+=array_sum(array_column($receipts,'open_minor'));
        $debt=PricingRule::minor($invoice->fresh()->total);
        $peers = \Paymenter\Extensions\Servers\Domains\Models\Operation::where('invoice_id', $invoice->id)->orderBy('id')->get()
            ->map(MoneyFacts::peerOf(...))->all();
        $heldOwner=(bool)array_filter($receipts,static fn($r)=>$r['dispute']==='lost');
        // The oracle reads real payments on the distinct dispute bill, not a fictitious row on this invoice.
        $external=[];
        foreach(array_merge(...array_column($peers,'decisions')) as $decision){
            if(!isset($decision['credit_key'])||(int)$decision['bill_invoice_id']===(int)$invoice->id){continue;}
            $payment=InvoiceTransaction::where('invoice_id',$decision['bill_invoice_id'])->where('transaction_id',$decision['credit_key'])->sole();
            $external[$payment->transaction_id]=['minor'=>PricingRule::minor($payment->amount),'at'=>$payment->created_at?->timestamp];
        }
        $money = fixtureMoneyRecord($input, $peers, $ledger, $heldOwner,$debt,$external);
        $assertProjection($held-$reserved, $money['pool'], 'Projection pool mismatch '.json_encode(compact('seed','mode','trace','held','reserved','money','peers'), JSON_THROW_ON_ERROR));
        $assertProjection($open || $heldOwner || $pending ? 0 : max(0, $held-$reserved), InvoiceMoney::held($money), 'Projection held matches independent oracle');
        $assertProjection($held-$reserved < 0, $money['overdrawn'], 'Projection preserves the signed deficit');
        $assertProjection($debt===0 && $held-$reserved === 0 && !$reserved && !$pending && !$open, InvoiceMoney::settled($money), 'Settled uses pool and unresolved work');
        $parts = array_map(fn($id)=>array_sum(InvoiceMoney::heldFor($money, $id)), array_keys($money['receipts']));
        $assertProjection(max(0,InvoiceMoney::held($money)-$debt), array_sum($parts), 'Receipt shares cover exactly the held pool');
        $assertProjection($money, fixtureMoneyRecord($input, $peers, $ledger, $heldOwner,$debt,$external), 'Pure record replay is idempotent');
        $projectionChecks += 6;
        $previousOut = $out;
        // One retry must finish synchronous fake returns once funding and the dispute are resolved.
        // Ordinary refunds owe their line; retired invoices return every incremental receipt.
        if ($kind === 'retry' && $closing && !$open && !$pending && !$heldOwner) {
            $due = $mode !== 'ordinary' ? max(0, $paid-$lost) : min($gross, max(0, $paid-$lost));
            if ($out < $due) { $record('refund_stalled', [...$facts, 'due'=>$due]); }
        }
    }
    MoneyReceiptGateway::$disputes=[];
    echo 'INVARIANT_CASE '.json_encode(['seed'=>$seed, 'mode'=>$mode, 'steps'=>count($trace), 'rules'=>array_keys($seen)], JSON_THROW_ON_ERROR)."\n";
};

// Short witnesses also make the review findings reproducible without random retry noise.
$run(1, 'ordinary', [['payment','a','full','refund'], ['lost','a','full'], ['refund'], ['retry']]);
$run(2, 'ordinary', [['payment','a','half','refund'], ['payment','b','rest','refund'], ['refund'], ['retry']]);
$run(3, 'late', [['late_payment','a',200,'credit'], ['credit'], ['lost','a','full'],
    ['late_payment','b',200,'credit'], ['credit'], ['retry'], ['late_payment','c',100,'credit'], ['retry']]);
$run(4, 'ordinary', [['payment','a','full','credit'], ['open','a','full'], ['refund'], ['won','a','full'], ['retry']]);
$run(5, 'late', [['late_payment','a',100,'credit'], ['credit'], ['lost','a','full'],
    ['late_payment','b',300,'credit'], ['retry']]);
$run(6, 'late', [['late_payment','a',200,'credit'], ['lost','a','full'],
    ['late_payment','b',200,'credit'], ['credit'], ['retry']]);

$run(7, 'ordinary', [['payment','a','full','refund'], ['plan_crash'], ['refund'], ['retry']]);

// A capped renewal refund must not turn the lost share into a later credit.
foreach (['lost', 'external_refund'] as $loss) {
    $run($loss === 'lost' ? 8 : 9, 'closed', [['payment','a','full','credit'], [$loss,'a',100],
        ['close_renewal'], ['credit'], ['credit'], ['retry']]);
}

// A local PRNG keeps sequences identical across revisions and independent of framework randomness.
// Seeded choices vary receipt splits, destinations, dispute amounts/outcomes, reply loss and retry order.
foreach ([101, 211, 307, 401, 503, 601, 701, 809, 907, 1009, 1103, 1201, 1301, 1409, 1511, 1601] as $index=>$seed) {
    $rng = $seed;
    $pick = static function (int $max) use (&$rng): int { $rng = ($rng*48271)%2147483647; return $rng%$max; };
    $destination = $pick(2) ? 'refund' : 'credit';
    $actions = [['payment','a','half',$destination], ['payment','b','rest',$pick(2) ? 'refund' : 'credit']];
    $shape = $index%4;
    if ($shape === 0) { $actions[] = ['open','a','full']; }
    if ($shape === 1) { $actions[] = ['lost','a',1+$pick(100)]; }
    if ($shape === 2) { $actions[] = ['pending']; }
    if ($pick(2)) { $actions[] = ['lose_reply']; }
    $actions[] = ['refund'];
    for ($i=0, $n=1+$pick(3); $i<$n; $i++) { $actions[] = ['retry']; }
    if ($shape === 0) { $actions[] = [$pick(2) ? 'won' : 'lost','a','full']; }
    $actions[] = ['settle']; $actions[] = ['retry']; $actions[] = ['retry'];
    $run($seed, 'ordinary', $actions);

    $amount = 100+$pick(500); $other = 100+$pick(500);
    $late = [['late_payment','a',$amount,'credit']];
    if ($index%3 === 0) { $late[] = ['credit']; }
    $late[] = ['open','a','full'];
    if ($pick(2)) { $late[] = ['credit']; }
    $late[] = [$pick(2) ? 'won' : 'lost','a','full'];
    $late[] = ['late_payment','b',$other,'credit'];
    $late[] = ['credit'];
    for ($i=0, $n=1+$pick(3); $i<$n; $i++) { $late[] = ['retry']; }
    $run($seed, 'late', $late);
}
$empty();
// Focused records cover the new states without switching any production writer.
$nativeRow = static fn(int $id, int $minor, string $key, bool $card = true, string $status = 'succeeded', int $refunded=0, bool $credit=false): array =>
    ['id'=>$id,'amount'=>PricingRule::decimal($minor),'transaction_id'=>$key,'gateway_id'=>1,'cardOk'=>$card,'status'=>$status,'refunded_amount'=>PricingRule::decimal($refunded),'creditTransfer'=>$credit];
$localRow=static fn(int $id,int $minor,int $peer=1,string $increment='refund',?array $split=null)=>[...$nativeRow($id,$minor,MoneyFacts::creditKey($peer,$increment,1,$split??[10=>abs($minor)]),false,credit:true),'gateway_id'=>0];
$lossRow=static fn(int $minor)=>$nativeRow(40,-$minor,'ae-loss-'.hash('sha256','synthetic_a:stripe:dispute:synthetic_dispute'));
$returnKey = 'domains:operation:1:refund:receipt:'.hash('sha256', 'synthetic_a');
$allocation = ['transaction_id'=>10, 'gateway_id'=>1, 'receipt'=>'synthetic_a', 'key'=>$returnKey, 'amount_minor'=>100];
$plan = static fn(array $allocations, int $bridge = 0): array => MoneyFacts::card($allocations, [10=>100+$bridge], 1);
$observation = static fn(string $key, string $state, int $amount): array =>
    ['gateway_id'=>1, 'payment_intent_id'=>'synthetic_a', 'allocation_key'=>$key, 'state'=>$state, 'amount_minor'=>$amount];
$base = [$nativeRow(20, 200, 'synthetic_b', false), $nativeRow(10, 300, 'synthetic_a')];
$assertMoney = static function(array $rows, array $peers, array $ledger, bool $owner, int $pool, int $held, bool $settled) use (&$projectionChecks): array {
    $r = fixtureMoneyRecord($rows, $peers, $ledger, $owner);
    same($pool, $r['pool'], 'Exact signed invoice pool'); same($held, InvoiceMoney::held($r), 'Exact available invoice funds');
    same($settled, InvoiceMoney::settled($r), 'Settlement uses pre-owner-hold pool and outstanding work');
    $projectionChecks += 3; return $r;
};
foreach ([false, true] as $owner) {
    $assertMoney([], [], [], $owner, 0, 0, true);
    $assertMoney($base, [], [], $owner, 500, $owner ? 0 : 500, false);
    $credit = [MoneyFacts::peer(1, MoneyFacts::credit(1, [10=>300, 20=>200]))];
    $assertMoney([...$base,$localRow(31,-500,split:[10=>300,20=>200])], $credit, [], $owner, 0, 0, true);
    $over = [MoneyFacts::peer(1, MoneyFacts::credit(1, [10=>600]))];
    $r = $assertMoney([...$base,$localRow(31,-600)], $over, [], $owner, -100, 0, false);
    same(-300, $r['receipts'][10]['net'], 'Receipt deficits remain signed');
}
$deficitCredit = [MoneyFacts::peer(1, MoneyFacts::credit(1, [10=>400]))];
$r = $assertMoney([...$base,$localRow(31,-400)], $deficitCredit, [], false, 100, 100, false);
same(['card'=>0,'credit'=>0], InvoiceMoney::heldFor($r, 10), 'Over-returned receipt gets no further share');
same(['card'=>0,'credit'=>100], InvoiceMoney::heldFor($r, 20), 'Later receipt first covers the earlier deficit');
$r = $assertMoney($base, [], [], false, 500, 500, false);
same(['card'=>300, 'credit'=>0], InvoiceMoney::heldFor($r, 10), 'Card share follows receipt identity');
same(['card'=>0, 'credit'=>200], InvoiceMoney::heldFor($r, 20), 'Unsupported share goes to credit');
foreach (['reserved', 'pending', 'review', 'refunded', 'credited'] as $state) {
    $entry = [...$observation($returnKey, $state, 100), 'return_key'=>'native_return', 'credit_id'=>1,'refund_id'=>'synthetic_refund','cash_status'=>$state==='refunded'?'confirmed':($state==='credited'?'failed':null)];
    $peers = [MoneyFacts::peer(1, $plan([$allocation], 50))];
    $rows = [...$base,$localRow(31,-50)];
    if ($state==='refunded') { $rows[1]['refunded_amount']='1.00'; }
    if ($state==='credited') { $rows[]=$nativeRow(30,-100,'native_return',credit:true); }
    $r = $assertMoney($rows, $peers, [$entry], false, 350, in_array($state,['reserved','pending','review'],true) ? 0 : 350, false);
    same(50, $r['receipts'][10]['credit'], 'Bridge credit counted once');
    if ($state==='refunded') {
        same($r['pool'], fixtureMoneyRecord($rows, $peers, [$entry, $observation('stripe:refund:synthetic_refund', 'refunded', 100)])['pool'], 'Own refund observation is not external');
        foreach ([150, 50] as $observedMinor) {
            $refused = false;
            try { fixtureMoneyRecord($rows, $peers, [$entry, $observation('stripe:refund:synthetic_refund', 'refunded', $observedMinor)]); }
            catch (DomainException) { $refused = true; }
            expect($refused, 'Conflicting own-refund observation must fail closed');
        }
    }
}
// Fully covered kept debt is not free money and is not fully returned settlement.
$r=fixtureMoneyRecord($base,[],[],false,500);
same([0,0,false],[array_sum(InvoiceMoney::heldFor($r,10)),array_sum(InvoiceMoney::heldFor($r,20)),InvoiceMoney::settled($r)],'Held funds cover debt before returning and do not prove settlement');
// A gateway result is authoritative after acceptance even if Domains has no local result yet.
$peers = [MoneyFacts::peer(1, $plan([$allocation]))];
$done = [...$observation($returnKey, 'refunded', 100), 'return_key'=>'native_return', 'credit_id'=>1,'refund_id'=>'synthetic_refund','cash_status'=>'confirmed'];
$refundedRows=$base;$refundedRows[1]['refunded_amount']='1.00';
$r = $assertMoney($refundedRows, $peers, [$done, $done], false, 400, 400, false);
same(100, $r['receipts'][10]['completed'], 'Crash before local result still counts completion once');
$r = $assertMoney($refundedRows, [], [[...$done, 'allocation_key'=>'excess']], false, 400, 400, false);
foreach (['open', 'inquiry', 'won', 'cleared', 'lost'] as $state) {
    $lost = $state === 'lost' ? 100 : 0; $hold = in_array($state, ['open','inquiry'], true);
    $r = $assertMoney($lost?[...$base,$lossRow($lost)]:$base, [], [$observation('stripe:dispute:synthetic_dispute', $state, 100)], false, 500-$lost-($hold?100:0), $hold ? 0 : 500-$lost, false);
    same(false, $r['receipts'][10]['cardOk'], 'Every dispute observation disables original-card returns');
}
foreach (['open', 'refunded', 'failed'] as $state) {
    $loss = $state === 'refunded' ? 100 : 0;
    $rows=$base;$rows[1]['refunded_amount']=PricingRule::decimal($loss);
    $assertMoney($rows, [], [$observation('stripe:refund:external', $state, 100)], false, 500-$loss-($state==='open'?100:0), $state === 'open' ? 0 : 500-$loss, false);
}
$recovery = [MoneyFacts::peer(1, MoneyFacts::credit(1, [10=>300]), [MoneyFacts::loss('synthetic_dispute', 10, 300, 100, 100, 1, gmdate(DATE_ATOM, 1))])];
$r = $assertMoney([...$base,$lossRow(300),$localRow(31,-300),$localRow(32,100,1,MoneyFacts::recovery('synthetic_dispute'))], $recovery, [$observation('stripe:dispute:synthetic_dispute','lost',300)], false, 0, 0, true);
same(100, $r['receipts'][10]['recovered'], 'Removed credit restores only its exact receipt');
$sharedRecovery = static fn(int $id) => MoneyFacts::peer($id, MoneyFacts::credit(1, [10=>150]), [MoneyFacts::loss('synthetic_dispute', 10, 300, 50, 50, 1, gmdate(DATE_ATOM, 1))]);
$r = $assertMoney([...$base,$lossRow(300),$localRow(31,-150),$localRow(32,-150,2),$localRow(33,50,1,MoneyFacts::recovery('synthetic_dispute')),$localRow(34,50,2,MoneyFacts::recovery('synthetic_dispute'))], [$sharedRecovery(1), $sharedRecovery(2)], [$observation('stripe:dispute:synthetic_dispute','lost',300)], false, 0, 0, true);
same(100, $r['receipts'][10]['recovered'], 'Different operations can each recover their own credited share of one dispute');
$credited = [MoneyFacts::peer(1, MoneyFacts::credit(1, [10=>300, 20=>200]))];
try{fixtureMoneyRecord([...$base,$localRow(31,-100,split:[10=>300,20=>200])],$credited,[]);throw new RuntimeException('A credit row unlike its shares must be refused');}catch(DomainException){}
$r=$assertMoney([...$base,$nativeRow(30,-100,'unrelated',false)],[],[],false,400,400,false);same(100,$r['F'],'Unmatched native negative is an invoice deficit');
$assertMoney([$nativeRow(10, 0, 'pending', false, 'processing')], [], [], false, 0, 0, false);
$assertMoney([$nativeRow(10, 300, 'failed', false, 'failed')], [], [], false, 0, 0, true);
foreach ([
    static fn()=>fixtureMoneyRecord($base, $peers, [$done]),
    static fn()=>fixtureMoneyRecord([...$base, $nativeRow(30,-100,'wrong_key',false)], $peers, [$done]),
    static fn()=>fixtureMoneyRecord($base, [MoneyFacts::peer(1, MoneyFacts::credit(1, [10=>100]))], []),
] as $invalid) {
    $refused = false; try { $invalid(); } catch (DomainException) { $refused = true; }
    expect($refused, 'Unreadable completion and plan evidence fail closed');
}
// Load uses the caller's HoldingLocks, reads owner holds and treats an old gateway as credit-only.
$clock->instant = $now; activeCommerceFacts($now, $now->modify('+30 days'), $ports);
$probe = $new('money-record-load-placeholder.com', false);
InvoiceTransaction::create(['invoice_id'=>$probe->invoice_id,'amount'=>'1.00','fee'=>'0.00','status'=>'succeeded','gateway_id'=>$creditGateway->id,'transaction_id'=>'synthetic_native']);
InvoiceTransaction::create(['invoice_id'=>$probe->invoice_id,'amount'=>'1.50','fee'=>'0.00','status'=>'succeeded','gateway_id'=>$receiptGateway->id,'transaction_id'=>'synthetic_readable']);
DB::transaction(static function() use ($probe): void {
    $l = HoldingLocks::take($probe->domain); $money = InvoiceMoney::load($l, (int)$probe->invoice_id);
    same(250, $money['held'], 'Legacy gateway retains credit availability without ledger reads');
    same(false, reset($money['receipts'])['cardOk'], 'A foreign gateway with the full contract is still native credit');
    MoneyReceiptGateway::disputeObservation(['invoice_id'=>$probe->invoice_id,'allocation_key'=>'stripe:dispute:synthetic_hold','state'=>'open','amount_minor'=>100]);
    $held = InvoiceMoney::load($l, (int)$probe->invoice_id);
    same(0, $held['held'], 'Open owner hold zeroes load availability'); same(250, $held['pool'], 'Owner hold preserves invoice pool');
    same(false, $held['settled'], 'Retained principal on a held account is not returned');
    InvariantReceiptGateway::$unreadable = true;
    $refused = false; try { InvoiceMoney::load($l, (int)$probe->invoice_id); } catch (RuntimeException) { $refused = true; }
    InvariantReceiptGateway::$unreadable = false;
    expect($refused, 'Unreadable gateway source throws instead of authorizing money');
    InvariantReceiptGateway::$ledger = [['invoice_id'=>$probe->invoice_id,'user_id'=>$probe->domain->user_id,'currency'=>'EUR']];
    $refused = false; try { InvoiceMoney::load($l, (int)$probe->invoice_id); } catch (DomainException) { $refused = true; }
    InvariantReceiptGateway::$ledger = [];
    expect($refused, 'Gateway currency mismatch throws before projecting money');
});
MoneyReceiptGateway::$disputes=[];
// AE's invoice ledger can contain a captured receipt with no native posting, even after disabling the gateway.
[$unpostedOp, , , $unpostedInvoice] = $makeRenewal('money-unposted-placeholder.com', false);
$cycles->retireUnpaid($unpostedOp->id);
$discoveryGateway=$receiptGateway;$discoveryGateway->update(['enabled'=>false]);
same(true,InvoiceMoney::project($unpostedInvoice)['settled'],'A readable empty ledger leaves unpaid closure settled');
InvariantReceiptGateway::$ledger = [['invoice_id'=>(int)$unpostedInvoice->id,'user_id'=>(int)$unpostedInvoice->user_id,
    'currency'=>'USD','payment_intent_id'=>'synthetic_unposted','allocation_key'=>'excess','state'=>'pending','amount_minor'=>1000]];
$before=$balance();$sends=MoneyReceiptGateway::$sends;
$projected=InvoiceMoney::projectBatch([$unpostedInvoice],[],[$unpostedOp->fresh()]);
same(null,$projected[$unpostedInvoice->id],'An all-unposted receipt is unknown, not settled');
$discoveryGateway->delete();
same(null,InvoiceMoney::projectBatch([$unpostedInvoice],[],[$unpostedOp->fresh()])[$unpostedInvoice->id],'A deleted gateway still exposes its unposted receipt');
$discoveryGateway->restore();
$departure=HoldingDeparture::preview($unpostedOp->domain,$clock->now()->getTimestamp());
same([HoldingDeparture::UNREADABLE,(int)$unpostedInvoice->id],[$departure['block']['line'],$departure['block']['invoice']], 'Departure cannot skip the unposted receipt as settled history');
$refused=false;
try{$refunds->creditRejected($unpostedOp->id);}catch(DomainException){$refused=true;}
expect($refused,'The writer refuses the unmatched all-unposted receipt');
same([$before,$sends,[]],[$balance(),MoneyReceiptGateway::$sends,MoneyFacts::lateReturns($unpostedOp->fresh())],'Unknown money permits no returns or credit');
expect(DB::table('domains_obligation_alerts')->where('operation_id',$unpostedOp->id)->where('code','refund_repair')->whereNull('resolved_at')->exists(),
    'The unposted receipt retains repair evidence');
InvariantReceiptGateway::$ledger=[];
InvariantReceiptGateway::$unreadable=true;
same(null,InvoiceMoney::projectBatch([$unpostedInvoice],[],[$unpostedOp->fresh()])[$unpostedInvoice->id],'An unreadable gateway is not settled');
InvariantReceiptGateway::$unreadable=false;
// A closed-invoice gateway row can commit before the native receipt. Refuse the whole
// payout until both identities are present; skipping it could conceal a return or loss.
[$orphanOp, , , $orphanInvoice] = $makeRenewal('money-orphan-ledger-placeholder.com', false);
$cycles->retireUnpaid($orphanOp->id);
$orphanBefore = $balance(); $orphanSends = MoneyReceiptGateway::$sends;
InvoiceTransaction::create(['invoice_id'=>$orphanInvoice->id, 'amount'=>'1.00', 'fee'=>'0.00', 'status'=>'succeeded',
    'gateway_id'=>$receiptGateway->id, 'transaction_id'=>'synthetic_known']);
InvariantReceiptGateway::$ledger = [];
foreach (['synthetic_known'=>100, 'synthetic_before_native'=>200] as $receipt=>$minor) {
    InvariantReceiptGateway::$ledger[] = ['invoice_id'=>(int)$orphanInvoice->id, 'user_id'=>(int)$orphanInvoice->user_id,
        'currency'=>'usd', 'payment_intent_id'=>$receipt, 'allocation_key'=>'excess', 'state'=>'pending', 'amount_minor'=>$minor];
}
$refused = false;
try { $refunds->creditRejected($orphanOp->id); } catch (DomainException) { $refused = true; }
expect($refused, 'An unposted closed receipt refuses the complete late payout');
same($orphanBefore, $balance(), 'Unposted gateway receipt creates no account credit');
same([], MoneyFacts::lateReturns($orphanOp->fresh()), 'Unposted gateway receipt creates no return plan');
expect(DB::table('domains_obligation_alerts')->where('operation_id',$orphanOp->id)->where('code','refund_repair')->whereNull('resolved_at')->exists(),
    'Unposted gateway receipt retains repair evidence for retry');
InvoiceTransaction::create(['invoice_id'=>$orphanInvoice->id, 'amount'=>'2.00', 'fee'=>'0.00', 'status'=>'succeeded',
    'gateway_id'=>$receiptGateway->id, 'transaction_id'=>'synthetic_before_native']);
foreach (['synthetic_known'=>100, 'synthetic_before_native'=>200] as $receipt=>$minor) {
    MoneyReceiptGateway::automatic($orphanInvoice, $receipt, $minor, 'pending');
}
InvariantReceiptGateway::$ledger = [];
same(null, $refunds->creditRejected($orphanOp->id), 'Posted receipts adopt the existing pending gateway returns');
same(2, count(MoneyFacts::lateReturns($orphanOp->fresh())[0]['allocations']), 'Both gateway returns are retained once');
foreach (['synthetic_known','synthetic_before_native'] as $receipt) { MoneyReceiptGateway::complete($orphanInvoice, $receipt.':excess'); }
$refunds->creditRejected($orphanOp->id); same(0, \Paymenter\Extensions\Servers\Domains\Money\Returns\ReturnOutcome::of($orphanOp->fresh())->pending(), 'Posted gateway receipts finish through their existing returns');
same(null, $refunds->creditRejected($orphanOp->id), 'Completed orphan handoff replays without another payout');
same($orphanBefore, $balance(), 'Gateway-owned money is never also credited by Domains');
same($orphanSends+2, MoneyReceiptGateway::$sends, 'Only the two existing gateway-owned returns send');
InvariantReceiptGateway::$ledger = [];
echo 'PROJECTION_SUMMARY '.json_encode(['checks'=>$projectionChecks, 'failures'=>count($projectionFailures), 'cases'=>$cases, 'steps'=>$steps], JSON_THROW_ON_ERROR)."\n";
echo 'INVARIANT_SUMMARY '.json_encode(['cases'=>$cases, 'steps'=>$steps, 'checks'=>$checks,
    'failures'=>count($failures), 'coverage'=>$coverage], JSON_THROW_ON_ERROR)."\n";
// Step 5 owns deficits created by external losses after a completed credit, including
// later observations of that same deficit without any new payout. Match them exactly.
// Entry is [scenario (mode:seed), one-based action step, violation kind, total payout in minor units].
$callerBaseline = [
];
$callerIdentities = array_map(static fn($failure)=>[$failure['mode'].':'.$failure['seed'], count($failure['sequence']), $failure['rule'], $failure['facts']['out']], $failures);
$encodeIdentity = static fn(array $identity): string => json_encode($identity, JSON_THROW_ON_ERROR);
$expectedIdentities = array_map($encodeIdentity, $callerBaseline);
$actualIdentities = array_map($encodeIdentity, $callerIdentities);
$unexpected = array_values(array_diff($actualIdentities, $expectedIdentities));
$missing = array_values(array_diff($expectedIdentities, $actualIdentities));
echo 'INVARIANT_RATCHET '.json_encode(['baseline'=>count($callerBaseline), 'observed'=>count($callerIdentities),
    'unexpected'=>$unexpected, 'missing'=>$missing], JSON_THROW_ON_ERROR)."\n";
expect($unexpected === [] && $missing === [], 'Caller violation baseline changed: '.json_encode(compact('unexpected','missing'), JSON_THROW_ON_ERROR));
expect($projectionFailures === [], 'Projection checks failed: '.count($projectionFailures));

// Recovery oracle: native Credit deltas and immutable peer shares, independently of the recovery calculation.
use Paymenter\Extensions\Servers\Domains\Services\{AccountMoneyHolds,ReminderSchema,ReminderSchedules,ReminderTemplates,Reminders,StaffOperationReview};
use Paymenter\Extensions\Servers\Domains\Money\Returns\DisputeRecoveries;
require __DIR__.'/Support/reminder-mail.php';
ReminderSchema::install();ReminderTemplates::ensure();
app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,$clock);
app()->instance(Reminders::class,new Reminders($clock,$bindings));
\Illuminate\Support\Facades\Mail::fake();config(['settings.mail_disable'=>false]);
$staff->role->update(['permissions'=>['admin.domains.view','admin.domains.manage',StaffOperationReview::permission('release'),'admin.invoices.update']]);
$recovery=new DisputeRecoveries($clock);$clock->instant=$now;activeCommerceFacts($now,$now->modify('+30 days'),$ports);
$loss=static function($op,int $lost,string $id)use($receiptGateway,$movement):array {
    $payment=InvoiceTransaction::where('invoice_id',$op->invoice_id)->where('amount','>','0')->sole();
    DB::table('invoice_transactions')->where('id',$payment->id)->update(['gateway_id'=>$receiptGateway->id,'transaction_id'=>'synthetic_recovery_'.$id]);$payment->refresh();
    $entry=['invoice_id'=>(int)$op->invoice_id,'user_id'=>(int)$op->domain->user_id,'currency'=>'USD','payment_intent_id'=>$payment->transaction_id,
        'allocation_key'=>'stripe:dispute:'.$id,'state'=>'lost','amount_minor'=>$lost,'updated_at'=>1];
    InvariantReceiptGateway::$ledger=[$entry];InvariantReceiptGateway::$observations=[];MoneyReceiptGateway::disputeObservation($entry);
    $movement((int)$op->invoice_id,'ae-loss-'.hash('sha256',$entry['payment_intent_id'].':'.$entry['allocation_key']),-$lost,(int)$receiptGateway->id);
    return $entry;
};
$credit=Credit::firstOrCreate(['user_id'=>$user->id,'currency_code'=>'USD'],['amount'=>'0.00']);
foreach([0,70,300] as $unused){
    $op=$new('recovery-'.$unused.'-placeholder.com');$payment=InvoiceTransaction::where('invoice_id',$op->invoice_id)->where('amount','>',0)->sole();
    MoneyFacts::retain($op,MoneyFacts::credit($credit->id,[(int)$payment->id=>PricingRule::minor($op->amount)],$now->format(DATE_ATOM)));
    $credit->refresh()->update(['amount'=>PricingRule::decimal($unused)]);$entry=$loss($op,300,'synthetic_recovery_'.$unused);
    $billId=MoneyReceiptGateway::$disputes[$user->id][$entry['allocation_key']]['bill_invoice_id']??null;
    if(!$billId){
        $bill=Invoice::create(['user_id'=>$user->id,'currency_code'=>'USD','status'=>'pending','due_at'=>now()]);
        $bill->items()->create(['quantity'=>1,'price'=>'3.00','description'=>'Synthetic dispute bill']);$billId=(int)$bill->id;
    }
    MoneyReceiptGateway::$disputes[$user->id]=[$entry['allocation_key']=>['invoice_id'=>(int)$op->invoice_id,'dispute'=>$entry['allocation_key'],
        'amount_minor'=>300,'state'=>'lost','bill_invoice_id'=>$billId]];
    ReminderSchedules::enroll((int)$op->server_id);
    $before=$balance();$service=DB::table('services')->find($op->service_id);$recovery->recover($entry);
    same($before-min(300,$unused),$balance(),'Loss removes exactly the available returned credit');
    $removed=min(300,$unused);
    $expectedTransfer=$removed>0?[[MoneyFacts::creditKey($op->id,MoneyFacts::recovery('synthetic_recovery_'.$unused),$credit->id,[$payment->id=>$removed]),$removed]]:[];
    $transfers=fn()=>InvoiceTransaction::where('invoice_id',$billId)->where('is_credit_transaction',true)->where('amount','>',0)->get()
        ->map(fn($row)=>[$row->transaction_id,PricingRule::minor($row->amount)])->all();
    same($expectedTransfer,$transfers(),'Exact native credit payment on the dispute bill');
    same(0,InvoiceTransaction::where('invoice_id',$op->invoice_id)->where('amount','>',0)->where('is_credit_transaction',true)->count(),'No duplicate credit payment on the original invoice');
    $bill=Invoice::findOrFail($billId);
    same([300-$removed,$removed===300?'paid':'pending'],[PricingRule::minor((string)$bill->remaining),$bill->status],'Only available returned credit pays the new bill');
    $holds=MoneyFacts::losses($op->fresh());
    same([300,min(300,$unused),300-min(300,$unused)],[$holds[0]['owed'],$holds[0]['removed'],$holds[0]['remainder']],'Unused credit and spent remainder are recorded once');
    same($removed<300,InvoiceMoney::ownerHeld((int)$user->id),'The account stays held only until its bill is paid');
    same((array)$service,(array)DB::table('services')->find($op->service_id),'A money hold leaves paid service terms unchanged');
    $snapshot=[$balance(),MoneyFacts::evidence($op->fresh())];$recovery->recover($entry);
    same($snapshot,[$balance(),MoneyFacts::evidence($op->fresh())],'Recovery replay changes no money or evidence');
    same($expectedTransfer,$transfers(),'Replay retains exact recovery transfer');
    same($unused>0?1:0,fixtureNoticeEvents($op->domain_id,'domains_dispute_credit_applied')->count(),'One notice only when credit was removed');
    if($removed<300){AccountMoneyHolds::release($staff,(int)$entry['user_id'],hash('sha256',$entry['allocation_key']));}$recovery->recover($entry);
    same($removed<300?1:0,\App\Models\Audit::where('auditable_id',$op->invoice_id)->where('event','account_money_hold_released')->where('user_id',$staff->id)->count(),'Hold release retains one native invoice audit for its actor');
    expect(!InvoiceMoney::ownerHeld((int)$entry['user_id']),'Replay never reopens a staff-released hold');
}
// A historical loss without an invoice to pay never debits credit or takes later credit once assessed.
$op=$new('recovery-no-bill-placeholder.com');$payment=InvoiceTransaction::where('invoice_id',$op->invoice_id)->where('amount','>',0)->sole();
MoneyFacts::retain($op,MoneyFacts::credit($credit->id,[(int)$payment->id=>PricingRule::minor($op->amount)]));
$credit->refresh()->update(['amount'=>'1.00']);$entry=$loss($op,100,'synthetic_no_bill');
$billId=MoneyReceiptGateway::$disputes[$user->id][$entry['allocation_key']]['bill_invoice_id'];
MoneyReceiptGateway::$disputes[$user->id][$entry['allocation_key']]['bill_invoice_id']=null;
$recovery->recover($entry);
same([100,0],[$balance(),MoneyFacts::losses($op->fresh())[0]['removed']],'Missing bill retains credit and freezes the assessment');
expect(DB::table('domains_obligation_alerts')->where('alert_key',DisputeRecoveries::key('dispute_recovery','synthetic_no_bill'))->whereNull('resolved_at')->exists(),'Missing bill leaves a staff recovery alert');
$credit->refresh()->update(['amount'=>'2.00']);MoneyReceiptGateway::$disputes[$user->id][$entry['allocation_key']]['bill_invoice_id']=$billId;
$recovery->recover($entry);
same([200,0],[$balance(),InvoiceTransaction::where('invoice_id',$billId)->count()],'Later credit is not taken for an assessed loss');
AccountMoneyHolds::release($staff,(int)$user->id,hash('sha256',$entry['allocation_key']));
// A customer payment before the scan leaves only the balance of the bill available to pay with credit.
$op=$new('recovery-partly-paid-bill-placeholder.com');$payment=InvoiceTransaction::where('invoice_id',$op->invoice_id)->where('amount','>',0)->sole();
MoneyFacts::retain($op,MoneyFacts::credit($credit->id,[(int)$payment->id=>PricingRule::minor($op->amount)]));
$credit->refresh()->update(['amount'=>'1.00']);$entry=$loss($op,300,'synthetic_partly_paid_bill');
$billId=MoneyReceiptGateway::$disputes[$user->id][$entry['allocation_key']]['bill_invoice_id'];
InvoiceTransaction::create(['invoice_id'=>$billId,'amount'=>'2.50','fee'=>'0.00','status'=>'succeeded']);
$recovery->recover($entry);
same([50,'paid',false],[$balance(),Invoice::findOrFail($billId)->status,InvoiceMoney::ownerHeld((int)$user->id)],'Credit pays only the remaining bill amount and clears the hold');
// When the original invoice is pending it is itself the dispute bill.
$op=$new('recovery-pending-bill-placeholder.com');$payment=InvoiceTransaction::where('invoice_id',$op->invoice_id)->where('amount','>',0)->sole();
MoneyFacts::retain($op,MoneyFacts::credit($credit->id,[(int)$payment->id=>PricingRule::minor($op->amount)]));
DB::table('invoices')->where('id',$op->invoice_id)->update(['status'=>'pending']);
$credit->refresh()->update(['amount'=>'1.00']);$entry=$loss($op,100,'synthetic_pending_bill');
$recovery->recover($entry);
same([0,100],[$balance(),PricingRule::minor((string)InvoiceTransaction::where('invoice_id',$op->invoice_id)->where('is_credit_transaction',true)->where('amount','>',0)->sole()->amount)],'Returned credit pays the disputed pending invoice itself');
AccountMoneyHolds::release($staff,(int)$user->id,hash('sha256',$entry['allocation_key']));
// One shared receipt, A kept, B credited $3, $5 gross and a $3 loss: only $1 is owed.
$op=$new('recovery-shared-placeholder.com');$payment=InvoiceTransaction::where('invoice_id',$op->invoice_id)->where('amount','>',0)->sole();DB::table('invoice_transactions')->where('id',$payment->id)->update(['amount'=>'5.00']);$payment->refresh();
$other=$new('recovery-peer-placeholder.com');
DB::table('domains_operations')->where('id',$other->id)->update(['invoice_id'=>$op->invoice_id]);$other->refresh();
$op->update(['state'=>'succeeded']);
MoneyFacts::retain($other,MoneyFacts::credit($credit->id,[(int)$payment->id=>300]));
$credit->refresh()->update(['amount'=>'3.00']);$entry=$loss($op,300,'synthetic_shared');$recovery->recover($entry);
same(200,$balance(),'Shared receipt recovers $1 once, not once per operation');
same([],MoneyFacts::losses($op->fresh()),'Kept anchor has no returned credit share');
same(100,MoneyFacts::losses($other->fresh())[0]['removed'],'Only the credited peer records the removal');
same(1,fixtureNoticeEvents($op->domain_id,'domains_dispute_credit_applied')->count(),'Anchor sends one notice for credit removed on its peer');
$before=[MoneyFacts::evidence($op->fresh()),MoneyFacts::evidence($other->fresh()),$balance()];$recovery->recover($entry);
same($before,[MoneyFacts::evidence($op->fresh()),MoneyFacts::evidence($other->fresh()),$balance()],'Shared recovery replay retains both peer shares');
AccountMoneyHolds::release($staff,(int)$entry['user_id'],hash('sha256','stripe:dispute:synthetic_shared'));
// A loss with no return still holds a successful operation. Failed and exhausted decisions write durable evidence.
$op=$new('recovery-deferred-placeholder.com');$entry=$loss($op,300,'synthetic_deferred');
$op->update(['state'=>'succeeded']);InvariantReceiptGateway::$conflicts=2;
$recovery->recover($entry,['at'=>1,'key'=>'synthetic_cursor']);
$retry=DB::table('domains_obligation_alerts')->where('code','dispute_recovery')->where('operation_id',$op->id)->sole();
expect($retry->resolved_at===null,'Exhausted recovery commits its retry evidence');
(new ReflectionMethod(Refunds::class,'retryPending'))->invoke($refunds,$op->id-1,1);
expect(DB::table('domains_obligation_alerts')->where('id',$retry->id)->value('resolved_at')===null,'Refund retries preserve dispute evidence');
$recovery->recover($entry);
expect(DB::table('domains_obligation_alerts')->where('id',$retry->id)->value('resolved_at')!==null,'Successful owed-zero recovery resolves its own retry evidence');
same([], MoneyFacts::losses($op->fresh()), 'Owed-zero recovery adds no amount entry');

AccountMoneyHolds::release($staff,(int)$entry['user_id'],hash('sha256','stripe:dispute:synthetic_deferred'));
// Reserved money is not returned money, and recovery never releases a reservation.
// A reservation the gateway does not report has no native form, so only the reported one is checked.
foreach([true] as $gatewayOwned){
    $op=$new('recovery-reservation-'.(int)$gatewayOwned.'-placeholder.com');$entry=$loss($op,300,'synthetic_reserved_'.(int)$gatewayOwned);
    // The loss takes the whole receipt, so nothing undisputed is left for the reservation.
    $payment=InvoiceTransaction::where('invoice_id',$op->invoice_id)->where('amount','>',0)->sole();DB::table('invoice_transactions')->where('id',$payment->id)->update(['amount'=>'3.00']);
    $a=['transaction_id'=>(int)$payment->id,'gateway_id'=>(int)$receiptGateway->id,'receipt'=>$payment->transaction_id,'key'=>'domains:operation:'.$op->id.':refund:receipt:'.hash('sha256',$payment->transaction_id),'amount_minor'=>300];
    MoneyFacts::retain($op,MoneyFacts::card([$a],[(int)$payment->id=>300]));
    if($gatewayOwned){InvariantReceiptGateway::$ledger[]=[...$entry,'allocation_key'=>$a['key'],'state'=>'reserved'];}
    $before=$balance();$recovery->recover($entry);
    same($before,$balance(),'A reservation never removes credit');
    same([],MoneyFacts::losses($op->fresh()),'A reservation creates no returned-money recovery entry');
    AccountMoneyHolds::release($staff,(int)$entry['user_id'],hash('sha256',$entry['allocation_key']));
}
// A newly observed owed loss inside an existing money transaction uses only the locked helper.
$op=$new('recovery-fallback-placeholder.com');$entry=$loss($op,100,'synthetic_fallback');
$payment=InvoiceTransaction::where('invoice_id',$op->invoice_id)->where('amount','>',0)->sole();
MoneyFacts::retain($op,MoneyFacts::credit($credit->id,[(int)$payment->id=>PricingRule::minor($op->amount)]));
$beforeLocks=InvariantReceiptGateway::$ledgerLocks;
$pageOp=clone $op;$pageOp->forceFill(['state'=>'rejected','action'=>'register','safe_code'=>'refund_approved']);
same(\Paymenter\Extensions\Servers\Domains\Money\Returns\ReceiptReturns::REVIEW[1],DB::transaction(fn()=>\Paymenter\Extensions\Servers\Domains\Services\OwnedDomains::order(new \Paymenter\Extensions\Servers\Domains\Models\Domain(['status'=>'registration_rejected']),$pageOp,null)['return']??null),'Page ledger includes a lost payment before the account hold exists');
same($beforeLocks,InvariantReceiptGateway::$ledgerLocks,'Advisory ledger never requests a lock even in a transaction');
$credit->refresh()->update(['amount'=>'1.00']);$notices=fixtureNoticeEvents()->count();
$record=DB::transaction(fn()=>InvoiceMoney::load(HoldingLocks::take($op->domain),(int)$op->invoice_id));
expect(InvariantReceiptGateway::$ledgerLocks>$beforeLocks,'The writer still reads the locked ledger');
same([0,0,$notices],[$balance(),$record['pool'],fixtureNoticeEvents()->count()],'Locked fallback removes credit once and sends no notice inside the transaction');
expect(!InvoiceMoney::ownerHeld((int)$entry['user_id']),'Locked recovery paid the full dispute bill');
// Each regression reports on its own, so one failing case cannot hide another.
$regressions=[];
$regression=static function(string $item,callable $test)use(&$regressions,$clock):void{
    try{$test();echo 'REGRESSION_PASS '.$item."\n";}
    catch(\Throwable $e){$regressions[]=$item;echo 'REGRESSION_FAIL '.json_encode(['item'=>$item,'error'=>$e::class,'message'=>$e->getMessage()],JSON_THROW_ON_ERROR)."\n";}
    finally{MoneyReceiptGateway::$disputes=[];DB::table('domains_obligation_alerts')->where('code','dispute_recovery')->whereNull('resolved_at')->update(['resolved_at'=>$clock->now()->getTimestamp()]);}
};
// Paired receipts on a live three-line invoice. The two closed lines never draw from kept debt.
foreach(['pending','void'] as $state){$regression('Kept debt '.$state,static function()use($state,$user,$product,$staff,$refunds,$balance,$receiptGateway,$movement,$clock):void{
    $cart=commerceCart($user);$names=[];foreach(['a','b','c'] as $side){$names[]=$name='kept-debt-'.$state.'-'.$side.'-placeholder.com';commerceAdd($cart,$product,$name);}
    commerceCheckout($user,$cart)->assertHasNoErrors();
    [$a,$b,$kept]=\Paymenter\Extensions\Servers\Domains\Models\Operation::whereHas('domain',fn($q)=>$q->whereIn('domain',$names))->orderBy('id')->get()->all();
    $id=$a->invoice_id;$line=PricingRule::minor($a->amount);$loss=intdiv($line,2);$gross=PricingRule::minor($a->amount)+PricingRule::minor($b->amount)+PricingRule::minor($kept->amount);
    DB::table('invoices')->where('id',$id)->update(['status'=>'paid']);
    $first='synthetic_mixed_'.$state.'_first';$second='synthetic_mixed_'.$state.'_second';
    $movement($id,$first,$line,$receiptGateway->id);$movement($id,$second,$gross-$line,$receiptGateway->id);
    MoneyReceiptGateway::$outcome='pending';$a->update(['state'=>'held','safe_code'=>'staff_review']);$refunds->refundHeld($staff,$a->id,'customer_cancelled');
    $key=MoneyFacts::returnOf($a->fresh())['allocations'][0]['key'];$before=$balance();
    DB::table('invoice_transactions')->where('transaction_id',$second)->update(['refunded_amount'=>PricingRule::decimal($loss)]);
    InvariantReceiptGateway::$ledger[]=['invoice_id'=>$id,'user_id'=>$user->id,'currency'=>'USD','payment_intent_id'=>$second,'allocation_key'=>'stripe:refund:synthetic_external_'.$state,'state'=>'refunded','amount_minor'=>$loss];
    if($state==='pending'){
        $refused=DB::transaction(function()use($id,$kept,$gross,$loss){
            $funding=\Paymenter\Extensions\Servers\Domains\Money\Native\InvoiceFunding::lock($id);
            same($gross-$loss,$funding->requireInitial($kept,$kept->domain)['succeeded_net_minor'],'Post-send native evidence is unchanged');
            try{$funding->requireInitial($kept,$kept->domain,true);return false;}catch(DomainException){return true;}
        });
        $b->update(['state'=>'held','safe_code'=>'staff_review']);$refunds->refundHeld($staff,$b->id,'customer_cancelled');$refunds->creditRejected($b->id);
        same([0,true],[$balance()-$before,$refused],'Pending residual and acquisition refusal: '.json_encode([$balance()-$before,$refused]));
    }else{
        MoneyReceiptGateway::$returns[$key]['state']='void';MoneyReceiptGateway::$returns[$key]['refund_id']=null;
        \Paymenter\Extensions\Servers\Domains\Money\Returns\ReceiptReturns::release($a->id,$clock->now(),'refund_rejected');
        \Paymenter\Extensions\Servers\Domains\Money\Returns\ReceiptReturns::release($a->id,$clock->now(),'refund_rejected');
        same($line-$loss,$balance()-$before,'Void release returns only true residual once');
    }
});}
// Two operations share one receipt. A credits first; B's credit completes after the first recovery.
$sharedLoss=static function(string $name,int $gross,int $lost,int $first,int $unused)use($new,$loss,$credit):array{
    $a=$new($name.'-a-placeholder.com');$payment=InvoiceTransaction::where('invoice_id',$a->invoice_id)->sole();
    DB::table('invoice_transactions')->where('id',$payment->id)->update(['amount'=>PricingRule::decimal($gross)]);
    $b=$new($name.'-b-placeholder.com');DB::table('domains_operations')->where('id',$b->id)->update(['invoice_id'=>$a->invoice_id]);
    MoneyFacts::retain($a,MoneyFacts::credit($credit->id,[(int)$payment->id=>$first]));
    $credit->refresh()->update(['amount'=>PricingRule::decimal($unused)]);
    return [$a,$b->fresh(),(int)$payment->id,$loss($a,$lost,'synthetic_'.$name)];
};
$later=static function($b,int $pid,int $minor,int $unused)use($credit):void{
    MoneyFacts::retain($b,MoneyFacts::credit($credit->id,[$pid=>$minor]));
    $credit->refresh()->update(['amount'=>PricingRule::decimal($unused)]);
};
$owedBy=static fn($op,string $field)=>array_column(MoneyFacts::losses($op->fresh()),$field);
$regression('Undiscovered loss veto',static function()use($new,$loss,$balance):void{
    $op=$new('loss-veto-placeholder.com');$gross=PricingRule::minor($op->amount);
    DB::table('invoice_transactions')->where('invoice_id',$op->invoice_id)->update(['amount'=>PricingRule::decimal($gross+200)]);
    $loss($op,100,'synthetic_unseen_hold');$before=$balance();$bill=InvoiceMoney::project((int)$op->invoice_id);
    same([$gross+100,0,true,$before,true],[$bill['N'],InvoiceMoney::held($bill),$bill['ownerHold'],$balance(),InvoiceMoney::ownerHeld((int)$op->domain->user_id)],'Undiscovered final loss vetoes otherwise covered spending without recording a recovery');
});
// G6: the first recovery's own removed credit must not shrink the dispute's later obligation.
$regression('G6 own recovery counted once',static function()use($sharedLoss,$later,$recovery,$balance,$owedBy):void{
    [$a,$b,$pid,$entry]=$sharedLoss('recovery-own-twice',100,100,40,40);
    $recovery->recover($entry);
    same([[40],[40]],[$owedBy($a,'owed'),$owedBy($a,'removed')],'First recovery removes the credited share');
    $later($b,$pid,60,60);$recovery->recover($entry);
    same([[60],[60],0],[$owedBy($b,'owed'),$owedBy($b,'removed'),$balance()],'Later completed credit is recovered in full');
});
// G7: a second increment on the same peer and dispute stays readable.
$regression('G7 repeated increments readable',static function()use($sharedLoss,$later,$recovery,$balance,$owedBy):void{
    [$a,$b,$pid,$entry]=$sharedLoss('recovery-increment',100,60,80,0);
    $recovery->recover($entry);
    same([40],$owedBy($a,'owed'),'First recovery records the owed share with nothing removed');
    $later($b,$pid,20,20);$recovery->recover($entry);
    same([[40,20],[0,20],0],[$owedBy($a,'owed'),$owedBy($a,'removed'),$balance()],'The increment uses the headroom of the first peer');
    same(20,InvoiceMoney::project((int)$a->invoice_id)['receipts'][$pid]['recovered'],'Retained increments project their removed credit');
    $snapshot=[MoneyFacts::evidence($a->fresh()),MoneyFacts::evidence($b->fresh()),$balance()];$recovery->recover($entry);
    same($snapshot,[MoneyFacts::evidence($a->fresh()),MoneyFacts::evidence($b->fresh()),$balance()],'Increment replay changes nothing');
});
// C2: a locked load recovers the increase of a dispute it has already recorded.
$regression('C2 locked load recovers increase',static function()use($sharedLoss,$later,$recovery,$balance,$owedBy,$staff):void{
    [$a,$b,$pid,$entry]=$sharedLoss('recovery-growth',100,100,40,40);
    $recovery->recover($entry);
    AccountMoneyHolds::release($staff,(int)$entry['user_id'],hash('sha256','stripe:dispute:synthetic_recovery-growth'));
    $later($b,$pid,60,60);
    $held=InvoiceMoney::project((int)$a->invoice_id);
    same([true,false],[$held['hold'],$held['ownerHold']],'Unreconciled credit blocks payout without reopening the released account hold');
    DB::transaction(fn()=>InvoiceMoney::load(HoldingLocks::take($a->domain),(int)$a->invoice_id));
    same([[60],[60],0],[$owedBy($b,'owed'),$owedBy($b,'removed'),$balance()],'Locked load removes the newly owed credit');
    $snapshot=[MoneyFacts::evidence($b->fresh()),$balance()];
    DB::transaction(fn()=>InvoiceMoney::load(HoldingLocks::take($a->domain),(int)$a->invoice_id));
    same($snapshot,[MoneyFacts::evidence($b->fresh()),$balance()],'Load replay changes nothing');
});
// Discovery finds history on its first sweep, retries failures before new pages and keeps its cursor atomic.
$discoveryGateway->update(['enabled'=>true]);
$otherOut=$new('recovery-other-invoice-placeholder.com');$otherOut->update(['state'=>'held','safe_code'=>'staff_review']);
$op=$new('recovery-history-placeholder.com');$entry=$loss($op,300,'synthetic_historical');$entry['updated_at']=2;
DB::table('invoice_transactions')->where('invoice_id',$op->invoice_id)->update(['gateway_id'=>$discoveryGateway->id]);
InvariantReceiptGateway::$ledger=[$entry];InvariantReceiptGateway::$lostRows=[$entry];
\Paymenter\Extensions\Servers\Domains\Operations\FairDueScan::save('dispute_scan',0,['after_id'=>0,'pending'=>'']);
InvariantReceiptGateway::$unreadable=true;$recovery->sweep();InvariantReceiptGateway::$unreadable=false;
$retry=DB::table('domains_obligation_alerts')->where('operation_id',$op->id)->where('code','dispute_recovery')->sole();
expect($retry->resolved_at===null,'A permanent failure commits its alert and cursor together');
$recovery->sweep();
expect(DB::table('domains_obligation_alerts')->where('id',$retry->id)->value('resolved_at')!==null,'The next sweep retries the historical dispute and resolves its evidence');
$state=DB::table('domains_obligation_alerts')->where('operation_id',$op->id)->get()->toJson();$recovery->sweep();
same($state,DB::table('domains_obligation_alerts')->where('operation_id',$op->id)->get()->toJson(),'Replaying discovery makes no evidence changes');
$cursor=json_encode(\Paymenter\Extensions\Servers\Domains\Operations\FairDueScan::position('dispute_scan'));
$failCursor=true;DB::listen(static function($query)use(&$failCursor):void{if($failCursor&&str_starts_with($query->sql,'insert into "domains_runtime_turns"')&&in_array('dispute_scan',$query->bindings,true)){throw new RuntimeException('Synthetic cursor failure');}});
$bad=[...$entry,'allocation_key'=>'stripe:dispute:synthetic_atomic_failure'];InvariantReceiptGateway::$ledger=[$bad];
try{$recovery->recover($bad,['at'=>3,'key'=>'synthetic_failed_cursor']);throw new LogicException('Expected failed evidence transaction');}catch(RuntimeException $e){same('Synthetic cursor failure',$e->getMessage(),'Evidence transaction failure is surfaced');}
$failCursor=false;
same($cursor,json_encode(\Paymenter\Extensions\Servers\Domains\Operations\FairDueScan::position('dispute_scan')),'A failed evidence transaction never advances discovery');
same(0,DB::table('domains_obligation_alerts')->where('alert_key',DisputeRecoveries::key('dispute_recovery','synthetic_atomic_failure'))->count(),'Failed evidence rolls back its recovery record');

$before=$balance();$refunds->refundHeld($staff,(int)$otherOut->id,'customer_cancelled');
same($before,$balance(),'The customer hold blocks money out on another Domains invoice');
InvariantReceiptGateway::$ledger=[$entry];
AccountMoneyHolds::release($staff,(int)$entry['user_id'],hash('sha256','stripe:dispute:synthetic_historical'));
$refunds->creditRejected((int)$otherOut->id);
same($before+PricingRule::minor($otherOut->amount),$balance(),'Releasing the hold permits money out on other invoices');
// G10: a recorded loss blocks a void before discovery, then only the undisputed share returns.
foreach([100,300] as $lost){$regression('G10 void residual '.$lost,static function()use($new,$loss,$recovery,$balance,$credit,$receiptGateway,$staff,$clock,$lost,$movement):void{
    $op=$new('recovery-residual-'.$lost.'-placeholder.com',false);DB::transaction(fn()=>Invoice::findOrFail($op->invoice_id)->update(['status'=>'cancelled']));
    // A payment already in flight can settle after the unpaid invoice closes.
    \App\Helpers\ExtensionHelper::addPayment($op->invoice_id,null,$op->amount,'0.00');$id='synthetic_residual_'.$lost;$entry=$loss($op,$lost,$id);
    $payment=InvoiceTransaction::where('invoice_id',$op->invoice_id)->where('amount','>',0)->sole();
    DB::table('invoice_transactions')->where('id',$payment->id)->update(['amount'=>'3.00','gateway_id'=>$receiptGateway->id]);
    $a=['transaction_id'=>(int)$payment->id,'gateway_id'=>(int)$receiptGateway->id,'receipt'=>$payment->transaction_id,'key'=>'domains:operation:'.$op->id.':refund:receipt:'.hash('sha256',$payment->transaction_id),'amount_minor'=>300];
    MoneyFacts::retain($op,MoneyFacts::card([$a],[(int)$payment->id=>300]));
    MoneyReceiptGateway::$returns=[$a['key']=>['state'=>'void','amount_minor'=>300,'receipt'=>$a['receipt'],'refund_id'=>null,'sent_at'=>null,'key'=>'fixture-return:'.$a['key']]];
    $credit->refresh()->update(['amount'=>'0.00']);$sends=MoneyReceiptGateway::$sends;
    $poll=fn()=>\Paymenter\Extensions\Servers\Domains\Money\Returns\ReceiptReturns::release((int)$op->id,$clock->now(),'refund_rejected');
    $poll();
    same([0,true,[]],[$balance(),InvoiceMoney::ownerHeld((int)$op->domain->user_id),MoneyFacts::released($op->fresh())],'Release before discovery holds the account and keeps the void outstanding');
    AccountMoneyHolds::release($staff,(int)$entry['user_id'],hash('sha256','stripe:dispute:'.$id));
    if($lost===100){
        $void=MoneyReceiptGateway::$returns[$a['key']];
        MoneyReceiptGateway::$returns[$a['key']]['sent_at']=1;try{$poll();throw new LogicException('Expected sent return refusal');}catch(DomainException){}MoneyReceiptGateway::$returns[$a['key']]=$void;
        unset(MoneyReceiptGateway::$returns[$a['key']]);try{$poll();throw new LogicException('Expected missing void ledger refusal');}catch(DomainException){}
        MoneyReceiptGateway::$returns[$a['key']]=$void;
        same(0,$balance(),'A plan without its ledger row cannot release credit');
    }
    $returned=$poll();$poll();$result=MoneyFacts::released($op->fresh())[$a['key']];
    same([300-$lost,$sends,[$a],300-$lost],[$balance(),MoneyReceiptGateway::$sends,MoneyFacts::returnOf($op->fresh())['allocations'],$result['minor']],'Void returns exactly the undisputed share once without a new key');
    same($lost===300?null:'2.00',$returned['amount']??null,'Release reports only actual credit');
    same(0,\Paymenter\Extensions\Servers\Domains\Money\Returns\ReturnOutcome::of($op->fresh())->pending(),'The released allocation is terminal');
    if($lost===300){same(null,\Paymenter\Extensions\Servers\Domains\Money\Returns\ReceiptReturns::customerSummary($op->fresh()),'Full loss is not a refund');return;}
    $credit->refresh()->update(['amount'=>'0.70']);
    $later=[...$entry,'allocation_key'=>'stripe:dispute:synthetic_residual_later','amount_minor'=>150];InvariantReceiptGateway::$ledger[]=$later;MoneyReceiptGateway::disputeObservation($later);
    $movement((int)$op->invoice_id,'ae-loss-'.hash('sha256',$later['payment_intent_id'].':'.$later['allocation_key']),-150,(int)$receiptGateway->id);
    $recovery->recover($later);$recovery->recover($later);
    $holds=MoneyFacts::losses($op->fresh());
    same([0,[150],[70],[80]],[$balance(),array_column($holds,'owed'),array_column($holds,'removed'),array_column($holds,'remainder')],'Later loss recovers only the newly owed unused credit once');
});}
// Completed reserved returns on a disputed receipt remove the returned credit once.
foreach(['cash','credit'] as $destination){$regression('Completion keeps a recovered increase '.$destination,static function()use($new,$loss,$recovery,$balance,$credit,$receiptGateway,$staff,$clock,$movement,$destination):void{
    $op=$new('recovery-send-increase-'.$destination.'-placeholder.com');$entry=$loss($op,100,'synthetic_send_increase_'.$destination);
    $first=InvoiceTransaction::where('invoice_id',$op->invoice_id)->where('amount','>',0)->sole();
    DB::table('invoice_transactions')->where('id',$first->id)->update(['amount'=>'1.00','gateway_id'=>$receiptGateway->id]);
    $secondId=DB::table('invoice_transactions')->insertGetId(['invoice_id'=>$op->invoice_id,'amount'=>'1.00','fee'=>'0.00','status'=>'succeeded',
        'gateway_id'=>$receiptGateway->id,'transaction_id'=>'synthetic_send_increase_second','created_at'=>now(),'updated_at'=>now()]);
    $a1=['transaction_id'=>(int)$first->id,'gateway_id'=>(int)$receiptGateway->id,'receipt'=>$first->transaction_id,'key'=>'domains:operation:'.$op->id.':refund:receipt:'.hash('sha256',$first->transaction_id),'amount_minor'=>100];
    $a2=['transaction_id'=>$secondId,'gateway_id'=>(int)$receiptGateway->id,'receipt'=>'synthetic_send_increase_second','key'=>'domains:operation:'.$op->id.':refund:receipt:'.hash('sha256','synthetic_send_increase_second'),'amount_minor'=>100];
    MoneyFacts::retain($op,MoneyFacts::card([$a1,$a2],[(int)$first->id=>100,$secondId=>100]));
    MoneyReceiptGateway::$returns=[];foreach([$a1,$a2] as $a){MoneyReceiptGateway::$returns[$a['key']]=['state'=>'reserved','amount_minor'=>100,'refund_id'=>null,'key'=>'fixture-return:'.$a['key'],'receipt'=>$a['receipt']];}MoneyReceiptGateway::$lost=false;MoneyReceiptGateway::$outcome='refunded';MoneyReceiptGateway::$onAllocated=null;
    $credit->refresh()->update(['amount'=>'2.00']);
    // Both returns are still reserved, so nothing is owed yet; staff release the hold.
    $recovery->recover($entry);
    same([200,[]],[$balance(),MoneyFacts::losses($op->fresh())],'Nothing is owed while the returns are reserved');
    AccountMoneyHolds::release($staff,(int)$entry['user_id'],hash('sha256','stripe:dispute:synthetic_send_increase_'.$destination));
    // The gateway finishes both returns; the next sweep reads them from the owner ledger.
    $invoice=Invoice::findOrFail($op->invoice_id);MoneyReceiptGateway::complete($invoice,$a2['key']);
    if($destination==='credit'){MoneyReceiptGateway::credit($invoice,$a1['key']);}
    else{MoneyReceiptGateway::complete($invoice,$a1['key']);InvariantReceiptGateway::$ledger[0]['posted_minor']=0;
        $movement((int)$op->invoice_id,'ae-loss-'.hash('sha256',$entry['payment_intent_id'].':'.$entry['allocation_key']),0,(int)$receiptGateway->id);}
    \Paymenter\Extensions\Servers\Domains\Money\Returns\ReceiptReturns::release((int)$op->id,$clock->now(),'refund_rejected');
    same([$destination==='credit'?[100]:[],200],[array_column(MoneyFacts::losses($op->fresh()),'removed'),$balance()],'Only the actual credited fallback can be recovered');
});}
// G5: records that keep failing cannot take every retry turn from a later recoverable dispute.
$regression('G5 retry turns rotate',static function()use($new,$loss,$recovery):void{
    $op=$new('recovery-starved-placeholder.com');$entry=$loss($op,300,'synthetic_starved');InvariantReceiptGateway::$lostRows=[];
    for($i=0;$i<25;$i++){DB::table('domains_obligation_alerts')->insert(['alert_key'=>hash('sha256','synthetic_stuck_'.$i),'domain_id'=>$op->domain_id,
        'generation'=>$op->authority_generation,'operation_id'=>0,'code'=>'dispute_recovery','first_seen'=>1,'last_seen'=>1]);}
    $retry=DB::table('domains_obligation_alerts')->insertGetId(['alert_key'=>DisputeRecoveries::key('dispute_recovery','synthetic_starved'),'domain_id'=>$op->domain_id,
        'generation'=>$op->authority_generation,'operation_id'=>$op->id,'code'=>'dispute_recovery','first_seen'=>2,'last_seen'=>2]);
    $recovery->sweep();$recovery->sweep();
    expect(DB::table('domains_obligation_alerts')->where('id',$retry)->value('resolved_at')!==null,'A later sweep retries the recoverable dispute');
});
expect($regressions===[],'Regressions failed: '.implode(', ',$regressions));
$nativeSuccessful = true;
