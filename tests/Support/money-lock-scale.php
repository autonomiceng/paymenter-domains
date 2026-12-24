<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/acquisition-retirement.php';
use App\Models\{Credit, Invoice, InvoiceItem, InvoiceTransaction, Service};
use Illuminate\Support\Facades\{Cache, DB, Event, Queue};
use Paymenter\Extensions\Servers\Domains\Models\{Account, Operation};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationWriter, Transition};
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationTerminalProof;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds;
use Paymenter\Extensions\Servers\Domains\Operations\Work\{RuntimeDiagnostics, RuntimeSchema};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{
    AcquisitionRetirement, CheckoutEvidence, UnpaidAcquisitionProof,
};
RuntimeSchema::install(); Queue::fake();
$refunds = new Refunds($clock); app()->instance(Refunds::class, $refunds);
$seed=$new(placeholderComFixtureName('scaling-seed-placeholder.com'),paid:false);
$seedDomain=$seed->domain;
$rows=[];
foreach(['operations'=>['domains_operations',$seed->id], 'domains'=>['domains_domains',$seed->domain_id], 'services'=>['services',$seed->service_id], 'invoices'=>['invoices',$seed->invoice_id], 'items'=>['invoice_items',$seed->invoice_item_id], 'orders'=>['orders',Service::findOrFail($seed->service_id)->order_id]] as $k=>[$table,$id]){$rows[$k]=(array)DB::table($table)->find($id);}
$rows['property']=(array)DB::table('properties')->where('model_type',(new Service)->getMorphClass())->where('model_id',$seed->service_id)->where('key','domain')->sole();
// Finished fixtures are marked succeeded so no later scan selects them.
DB::table('domains_operations')->where('id',$seed->id)->update(['state'=>'succeeded']);
$account=Account::where('server_id',$seed->server_id)->sole();
$insert=static function(string $table,array $row,array $replace=[]):int {unset($row['id']);return DB::table($table)->insertGetId(array_replace($row,$replace));};
$serial=0;
$make=static function(int $owner,string $mode)use($rows,$seed,$seedDomain,$insert,$clock,&$serial):Operation {
 $serial++;$name='scale-'.$serial.'-placeholder.com';$key='scale-operation-'.$serial;
 $closed=str_starts_with($mode,'closed');
 $orderId=$insert('orders',$rows['orders'],['user_id'=>$owner]);
 $serviceId=$insert('services',$rows['services'],['user_id'=>$owner,'order_id'=>$orderId,'status'=>$closed?'cancelled':'pending']);
 $insert('properties',$rows['property'],['model_id'=>$serviceId,'value'=>$name]);
 $invoiceId=$insert('invoices',$rows['invoices'],['user_id'=>$owner,'number'=>null,'status'=>$closed?'pending':'paid']);
 $itemId=$insert('invoice_items',$rows['items'],['invoice_id'=>$invoiceId,'reference_id'=>$serviceId]);
 if($closed){DB::transaction(fn()=>Invoice::findOrFail($invoiceId)->update(['status'=>'cancelled']));}
 $c=[...$seedDomain->snapshot['checkout'],'user_id'=>$owner,'order_id'=>$orderId,'service_id'=>$serviceId,'invoice_id'=>$invoiceId,'invoice_item_id'=>$itemId,'name'=>$name];
 $d=clone $seedDomain;$d->setRawAttributes($rows['domains']);
 $d->forceFill(['user_id'=>$owner,'service_id'=>$serviceId,'domain'=>$name,'reservation_name'=>$closed?null:$name,'status'=>$closed?'cancelled':'registration_pending','snapshot'=>[...$seedDomain->snapshot,'checkout'=>$c]]);
 $domainId=$insert('domains_domains',$d->getAttributes());
 $d->id=$domainId;
 DB::table('invoice_transactions')->insert(['invoice_id'=>$invoiceId,'amount'=>$seed->amount,'fee'=>'0.00','status'=>'succeeded']);
 $op=clone $seed;$op->setRawAttributes($rows['operations']);
 $op->forceFill(['operation_key'=>$key,'domain_id'=>$domainId,'service_id'=>$serviceId,'invoice_id'=>$invoiceId,'invoice_item_id'=>$itemId,'state'=>'rejected','safe_code'=>$closed?UnpaidAcquisitionProof::CODE:'refund_approved','completed_at'=>$clock->now(),'policy'=>[...$seed->policy,CheckoutEvidence::DIGEST=>CheckoutEvidence::digest($d,$c)]]);
 $op->forceFill(MoneyFacts::blank());
 $persisted=Operation::findOrFail($insert('domains_operations',$op->getAttributes()));
 DB::transaction(static function () use ($closed, $persisted, $clock): void {
     if (!$closed) {
         OperationTerminalProof::recordUnsent($persisted, null, $clock->now());
         return;
     }
     same(Transition::Applied, (new OperationWriter($clock))->recordTerminal((int) $persisted->id, 'unpaid_closed',
         UnpaidAcquisitionProof::terminalEvidence($persisted)), 'Unpaid closure audit recorded');
 });
 return $persisted;
};

// Fixed before measurement. Required rows come from the fixture's exact invoice identities.
// These constants do not depend on the collections selected by HoldingLocks.
const MONEY_SCALE_ROWS = 4;
const MONEY_SCALE_STATEMENTS = 100;
const MONEY_SCALE_PAGE_STATEMENTS = 20;
const MONEY_SCALE_ROW_STATEMENTS = 10;
// Measured per decision, per cursor page (excluding position SQL), and per nonempty inspection page.
const MONEY_SCALE_SQL_CEILINGS = [
    'refund:fresh' => [79, 1, 0], // Locked debt, one numbered credit note, signed transfer, native settlement events, two writer stale checks, the close authority row and the waiver note.
    'refund:settled' => [45, 1, 0], // Current note, peer postings, owner hold, gateway availability proof and the waiver note.
    'closed:fresh' => [47, 2, 0], // Current note and gateway availability, signed transfer, native settlement, one writer stale check.
    'closed:settled' => [51, 2, 9], // Current note, gateway availability and the close authority row; batched inspection reads item/note evidence.
];
const MONEY_SCALE_HISTORY_CEILINGS = [
    'refund:fixed-target' => [[45, 1, 1, 2], [45]], // original payment, its signed local credit and the waiver note
    'closed:fixed-target' => [[51, 1, 1, 2], [51]],
];
final class MoneyScaleMeter
{
    public static bool $active = false; public static int $positionSql=0;
    public static array $total = [], $decisions = [], $domains = [];
    public static function zero(): array { return ['sql'=>0, 'Invoice'=>0, 'InvoiceItem'=>0, 'InvoiceTransaction'=>0]; }
    public static function start(array $ops): void
    {
        self::$total = self::zero(); self::$decisions = []; self::$domains = []; self::$positionSql=0;
        foreach ($ops as $op) {
            self::$decisions[$op->id] = self::zero(); self::$domains[$op->domain_id] = $op->id;
        }
        self::$active = true;
    }
    public static function hit(string $kind): void
    {
        if (!self::$active) { return; }
        self::$total[$kind]++;
        // Attribute the entire real caller, including repeated contexts and inspection fallthrough.
        // No production hooks or query-predicate assumptions are needed. Arguments stay in process.
        $id = null;
        foreach (debug_backtrace(0, 64) as $frame) {
            if (($frame['class'] ?? '') === Refunds::class) {
                if ($frame['function'] === 'creditRejected') { $id = is_object($frame['args'][0]) ? $frame['args'][0]->id : $frame['args'][0]; break; }
                if ($frame['function'] === 'creditClosed') { $id = $frame['args'][0]->id; break; }
            }
            // The scheduler reads each refund row and its domain again before it decides: part of that row's decision.
            if (($frame['class'] ?? '') === RuntimeDiagnostics::class && $frame['function'] === 'attempt' && $frame['args'][0] === 'refund') { $id = $frame['args'][2]; break; }
            if (($frame['class'] ?? '') === AcquisitionRetirement::class && $frame['function'] === 'inspect') {
                $id = self::$domains[$frame['args'][0]] ?? null; break;
            }
        }
        if ($id !== null) {
            expect(isset(self::$decisions[$id]), 'Every measured decision belongs to the scheduled fixture');
            self::$decisions[$id][$kind]++;
        }
    }
}
DB::listen(static function($q){MoneyScaleMeter::hit('sql');if(MoneyScaleMeter::$active&&str_contains($q->sql,'domains_runtime_turns')){MoneyScaleMeter::$positionSql++;}});
foreach ([Invoice::class, InvoiceItem::class, InvoiceTransaction::class] as $model) {
    Event::listen('eloquent.retrieved: '.$model, static fn()=>MoneyScaleMeter::hit(class_basename($model)));
}
$failures = [];
$bound = static function(bool $ok, string $key, array $facts) use (&$failures): void {
    if (!$ok) { $failures[] = $key; echo 'MONEY_SCALE_RED '.json_encode(['case'=>$key, ...$facts], JSON_THROW_ON_ERROR)."\n"; }
};
$checkCeilings = static function(string $key, array $counts, array $ceilings) use ($bound): void {
    foreach (array_keys(MoneyScaleMeter::zero()) as $index=>$class) {
        $ceiling = $ceilings[$index] ?? null;
        if ($ceiling === null) { continue; }
        $bound($counts[$class] <= $ceiling, $key.':'.$class.':ceiling', ['actual'=>$counts[$class], 'ceiling'=>$ceiling]);
    }
};
$measure = static function(string $label, array $ops, array $required, Closure $run) use ($bound): mixed {
    MoneyScaleMeter::start($ops); $start = hrtime(true);
    try { [$result, $pages] = $run(); }
    finally { MoneyScaleMeter::$active = false; }
    $counts = MoneyScaleMeter::$total; $decisions = MoneyScaleMeter::$decisions;
    [$decisionCeiling,$pageSql,$inspectionSql] = MONEY_SCALE_SQL_CEILINGS[explode(':N',$label,2)[0]];
    $passCeiling = $decisionCeiling*count($ops) + $pageSql*$pages + $inspectionSql*(int)ceil(count($ops)/100);
    $bound(MoneyScaleMeter::$positionSql<=5*$pages+count($ops)+1,$label.':scan:sql',['actual'=>MoneyScaleMeter::$positionSql,'limit'=>5*$pages+count($ops)+1]);
    $bound($counts['sql']-MoneyScaleMeter::$positionSql <= $passCeiling, $label.':pass:sql', ['actual'=>$counts['sql'],'scan'=>MoneyScaleMeter::$positionSql,'ceiling'=>$passCeiling]);
    $seconds = (hrtime(true)-$start)/1e9;
    $sum = ['Invoice'=>0, 'InvoiceItem'=>0, 'InvoiceTransaction'=>0];
    foreach ($required as $rows) { foreach ($sum as $class=>$n) { $sum[$class] += $rows[$class]; } }
    $statementLimit = MONEY_SCALE_STATEMENTS*count($ops) + MONEY_SCALE_PAGE_STATEMENTS*$pages + MONEY_SCALE_ROW_STATEMENTS*array_sum($sum);
    expect($counts['sql'] <= $statementLimit, 'Fixed complete-pass SQL bound: '.$label);
    foreach ($sum as $class=>$rows) {
        $bound($counts[$class] <= MONEY_SCALE_ROWS*$rows, $label.':pass:'.$class, ['actual'=>$counts[$class], 'limit'=>MONEY_SCALE_ROWS*$rows]);
    }
    foreach ($decisions as $id=>$countsForDecision) {
        $bound($countsForDecision['sql'] <= $decisionCeiling, $label.':decision:'.$id.':sql', ['actual'=>$countsForDecision['sql'], 'ceiling'=>$decisionCeiling]);
        expect($countsForDecision['sql'] > 0, 'Each scheduled decision was executed and measured');
        expect($countsForDecision['sql'] <= MONEY_SCALE_STATEMENTS + MONEY_SCALE_PAGE_STATEMENTS + MONEY_SCALE_ROW_STATEMENTS*array_sum($required[$id]), 'Fixed per-decision SQL bound');
        foreach ($sum as $class=>$rows) {
            $bound($countsForDecision[$class] <= MONEY_SCALE_ROWS*$required[$id][$class], $label.':decision:'.$id.':'.$class,
                ['actual'=>$countsForDecision[$class], 'limit'=>MONEY_SCALE_ROWS*$required[$id][$class]]);
        }
    }
    echo 'MONEY_SCALE_CELL '.json_encode(['case'=>$label, 'pages'=>$pages, 'required'=>$sum, 'counts'=>$counts,
        'decision_min'=>array_combine(array_keys($counts),array_map(static fn($k)=>min(array_column($decisions,$k)), array_keys($counts))),
        'decision_max'=>array_combine(array_keys($counts),array_map(static fn($k)=>max(array_column($decisions,$k)), array_keys($counts))), 'seconds'=>$seconds], JSON_THROW_ON_ERROR)."\n";
    return $result;
};
$requiredFor = static function(array $ops): array {
    $required = [];
    foreach ($ops as $op) {
        // Assert independently retained identities, not the implementation's loaded model collections.
        same(1, DB::table('invoices')->where('id',$op->invoice_id)->count(), 'Fixture target invoice exists');
        $required[$op->id] = ['Invoice'=>1,
            'InvoiceItem'=>DB::table('invoice_items')->where('invoice_id',$op->invoice_id)->count(),
            'InvoiceTransaction'=>DB::table('invoice_transactions')->where('invoice_id',$op->invoice_id)->count()];
        same(1,$required[$op->id]['InvoiceItem'],'One exact fixture line');
        same(1,DB::table('invoice_transactions')->where('invoice_id',$op->invoice_id)->where('amount','>',0)->count(),'One exact original payment');
    }
    return $required;
};
$pass = static function(array $ops, bool $closed) use ($refunds,$account): array {
    $pages = 0; $done = 0;
    if ($closed) {
        fixtureScan('closed_credit',(int)$account->server_id);
        for($i=0;$i<=intdiv(count($ops),100);$i++){ $done+=count($refunds->creditRetired($account));$pages++; }
    } else {
        // Queue selection includes settled replays. The account reads its paid and its complimentary list; each full page of 25 costs one more read.
        $pages = refundTurn($account); $done = null;
    }
    same($closed ? intdiv(count($ops),100)+1 : 2+intdiv(count($ops),25), $pages, 'Complete pass consumes all cursor pages');
    return [$done,$pages];
};
$checkMoney = static function(array $ops, array $owners, bool $closed, array $before = []): array {
    $funding = [];
    foreach ($owners as $owner) {
        $owned = array_filter($ops,static fn($op)=>$op->domain->user_id === $owner);
        same(array_sum(array_map(static fn($op)=>PricingRule::minor($op->amount),$owned)),
            PricingRule::minor(Credit::where('user_id',$owner)->where('currency_code','USD')->sole()->amount), 'Exact credit per owner');
    }
    foreach ($ops as $op) {
        $saved = $op->fresh(); $funding[$op->id] = MoneyFacts::evidence($saved);
        if ($before) { same($before[$op->id],$funding[$op->id],'Settled replay preserves complete immutable funding'); }
        $plans = $closed ? MoneyFacts::lateReturns($saved) : array_filter([MoneyFacts::returnOf($saved)]);
        same(1,count($plans),'Exactly one retained credit plan'); $plan = $plans[0];
        same(PricingRule::minor($op->amount),$plan['minor'],'Plan amount exact'); same('USD',$plan['currency'],'Plan currency exact');
        same('account_credit',$plan['to'],'Receipt returns as account credit');
        $receipt = DB::table('invoice_transactions')->where('invoice_id',$op->invoice_id)->where('amount','>',0)->sole();
        same([$receipt->id=>PricingRule::minor($op->amount)],$plan['paid'],'Plan covers the exact native receipt identity');
        same(PricingRule::minor($op->amount),PricingRule::minor((string)$receipt->amount),'Native receipt remains unchanged'); same('succeeded',$receipt->status,'Native receipt stays successful');
        same('cancelled',Service::findOrFail($op->service_id)->status,'Credited native service is closed');
        same(false,DB::table('domains_obligation_alerts')->where('operation_id',$op->id)->where('code','refund_repair')->whereNull('resolved_at')->exists(),'Valid money fixture needs no repair');
    }
    return $funding;
};
foreach ($moneyScaleCells as [$n,$customers]) { foreach ([false,true] as $closed) {
    $ops = []; $owners = [];
    for ($c=0;$c<$customers;$c++) {
        $owner = commerceUser(); $owners[] = $owner->id;
        Credit::create(['user_id'=>$owner->id,'currency_code'=>'USD','amount'=>'0.00']);
        for ($j=0;$j<$n;$j++) { $ops[] = $make($owner->id,$closed ? 'closed_fresh' : 'refund_fresh'); }
    }
    foreach (['fresh','settled'] as $phase) {
        $required=$requiredFor($ops);
        $label = ($closed ? 'closed' : 'refund').':'.$phase.':N'.$n.':C'.$customers;
        $done = $measure($label,$ops,$required,static fn()=>$pass($ops,$closed));
        // The refund turn reports no count: the money check below proves each payment returned once.
        if ($closed) { same($phase === 'fresh' ? count($ops) : 0,$done,'Complete pass returns each fresh payment exactly once'); }
        $funding = $checkMoney($ops,$owners,$closed,$phase === 'settled' ? $funding : []);
    }
    DB::table('domains_operations')->whereIn('id',array_column($ops,'id'))->update(['state'=>'succeeded']);
}}
// Keep the exact target fixed while unrelated invoices/items/payments grow on the same owner.
foreach ($moneyScaleHistory ? [false,true] : [] as $closed) {
    $owner = commerceUser(); Credit::create(['user_id'=>$owner->id,'currency_code'=>'USD','amount'=>'0.00']);
    $target = $make($owner->id,$closed ? 'closed_fresh' : 'refund_fresh');
    $pass([$target],$closed); $before = $checkMoney([$target],[$owner->id],$closed);
    $previous = null;
    foreach ([0,10] as $history) {
        for ($j=0;$j<$history;$j++) {
            $other = $make($owner->id,$closed ? 'closed_fresh' : 'refund_fresh');
            DB::table('domains_operations')->where('id',$other->id)->update(['state'=>'succeeded']);
        }
        MoneyScaleMeter::start([$target]);
        try { $pass([$target],$closed); } finally { MoneyScaleMeter::$active = false; }
        $counts = MoneyScaleMeter::$decisions[$target->id];
        $label = ($closed ? 'closed' : 'refund').':fixed-target';
        // Freeze both endpoints: allowing the before count to grow would conceal regressions.
        $checkCeilings($label.($history === 0 ? ':before' : ':after'), $counts,
            MONEY_SCALE_HISTORY_CEILINGS[$label][$history === 0 ? 0 : 1]);
        if ($previous !== null) {
            expect($counts['sql'] <= $previous['sql'], 'Unrelated owner history does not add per-decision SQL statements');
            foreach (['Invoice','InvoiceItem','InvoiceTransaction'] as $class) {
                $key = $label.':history:'.$class;
                $bound($counts[$class] <= $previous[$class],$key,['before'=>$previous[$class],'after'=>$counts[$class]]);
            }
            echo 'MONEY_SCALE_HISTORY '.json_encode(['case'=>$label,'before'=>$previous,'after'=>$counts],JSON_THROW_ON_ERROR)."\n";
        }
        $previous = $counts; $checkMoney([$target],[$owner->id],$closed,$before);
    }
    DB::table('domains_operations')->where('id',$target->id)->update(['state'=>'succeeded']);
}
expect($failures === [], 'Money scaling exceeded: '.implode(', ', $failures));
same(0,$writer->calls,'No provider writes'); $nativeSuccessful = true;
