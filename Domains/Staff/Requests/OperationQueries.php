<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Requests;
use App\Enums\InvoiceTransactionStatus;
use Illuminate\Database\Eloquent\Builder;
use Paymenter\Extensions\Servers\Domains\Models\{Account, Operation};
use Paymenter\Extensions\Servers\Domains\Money\Returns\RefundCandidates;
use Paymenter\Extensions\Servers\Domains\Presentation\RequestStatus;
use Paymenter\Extensions\Servers\Domains\Presentation\State;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalCycles;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAttempt;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\ContactProfileHold;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationEvent, Operations};
use Paymenter\Extensions\Servers\Domains\Operations\Work\BalanceRetries;
final class OperationQueries
{
    public static function bound(Builder $q): Builder
    {
        return $q->whereHas('domain',function($d) {
            foreach (['service_id','server_id','registrar_key','account_fingerprint','authority_generation'] as $key) {
                $d->whereColumn('domains_domains.'.$key,'domains_operations.'.$key);
            }
        });
    }
    /** Requests whose word (RequestFacts::status) is one of the RequestStatus::SET keys. Built from the same map as the word:
     * RequestStatus::STATES for each state, less the rows RequestStatus::READS_AS moves to another word, plus the rows it moves in.
     * $ordersOff: an ordersOffAccounts() snapshot, so the filter and the row words a list builds from it agree. Null reads the accounts now. */
    public static function status(Builder $q, array $keys, ?array $ordersOff=null): Builder
    {
        if (!$keys) { return $q; }
        return self::applyStatus($q, $keys, $ordersOff ?? self::ordersOffAccounts(), self::statusCandidates($q));
    }

    /** Counts for one account use the same status filters, with one read of the exceptional requests. */
    public static function statusCounts(Builder $q, array $keys, ?array $ordersOff = null): array
    {
        $candidates = self::statusCandidates($q); $ordersOff ??= self::ordersOffAccounts();
        $counts = [];
        foreach ($keys as $key) {
            $counts[$key] = self::applyStatus(clone $q, [$key], $ordersOff, $candidates)->count();
        }
        return $counts;
    }

    private static function statusCandidates(Builder $q): array
    {
        $automatic=[];$delayed=[];$staff=[];$queued=[];
        (clone $q)->reorder()->withAcquisitionStep()->withCloseAuthority()->where(fn($q)=>$q
            ->where(fn($q)=>$q->where('action','transfer')->whereIn('state',OperationEvent::SENT))
            ->orWhere(fn($q)=>$q->whereIn('action',['register','renew'])->where('state','uncertain'))
            ->orWhere(fn($q)=>$q->where('action','register')->where('state','held')->where('safe_code',ContactProfileHold::CODE))
            ->orWhere(fn($q)=>$q->where('state','held')->whereIn('safe_code',BalanceRetries::DAILY_LIMITS))
            ->orWhere(RefundCandidates::staffCandidates(...)))
            ->chunkById(200,function($rows)use(&$automatic,&$delayed,&$staff,&$queued):void{
                Operation::loadAcquisitionAttempts($rows);
                [$renewals,$known]=self::checkReads($rows);
                foreach ($rows as $op) {
                    if (BalanceRetries::waitingForDailyLimit($op)) { $queued[]=(int)$op->id; continue; }
                    if (RefundCandidates::waitsForStaff($op)) { $staff[]=(int)$op->id; continue; }
                    $check=RequestFacts::checkState($op,$known[$op->server_id]??null,$renewals[(int)$op->id]??null);
                    if ($check===State::Delayed || TransferChecks::delayedTransfer($op)) { $delayed[]=(int)$op->id; }
                    elseif ($check===State::Checking || TransferChecks::automaticTransfer($op)) { $automatic[]=(int)$op->id; }
                }
            },'domains_operations.id','id');
        return [$automatic, $delayed, $staff, $queued];
    }

    /** Read unpaid invoices once per staff page: each one's payments, and the closing proof only for rows that can show an early date. */
    public static function loadUnpaid(iterable $rows): void
    {
        $unpaid = (new \Illuminate\Database\Eloquent\Collection($rows))->filter(static fn($op) => $op instanceof Operation && $op->safe_code === null && $op->state === 'waiting');
        $unpaid->loadMissing('invoice.transactions');
        $early = $unpaid->filter(static fn(Operation $op) => RenewalCycles::early($op) !== null && $op->invoice?->status === 'pending');
        if ($early->isEmpty()) { return; }
        $early->loadMissing(['domain.service', 'invoice.items', 'invoice.transactions']);
        $attempts = RenewalAttempt::loaded($early);
        foreach ($early as $op) { $op->listedRenewal = $attempts[$op->id] ?? null; }
    }
    /** A renewal still being confirmed reads its attempt, domain, account and server. Loaded once for a chunk, picked by plain columns: [attempts by request, known reads by server]. */
    private static function checkReads(\Illuminate\Database\Eloquent\Collection $rows): array
    {
        $waiting=$rows->where('action','renew')->where('state','uncertain');if($waiting->isEmpty()){return [[],[]];}
        $waiting->loadMissing('domain');$ids=$waiting->pluck('server_id')->unique();
        $servers=\App\Models\Server::with('settings')->whereIn('id',$ids)->get()->keyBy('id');$accounts=Account::whereIn('server_id',$ids)->get()->groupBy('server_id');
        return [RenewalAttempt::loaded($waiting),$ids->mapWithKeys(static fn($id)=>[$id=>['accounts'=>$accounts->get($id,collect()),'server'=>$servers->get($id)]])->all()];
    }
    private static function applyStatus(Builder $q, array $keys, array $ordersOff, array $candidates): Builder
    {
        [$automatic, $delayed, $staff, $queued] = $candidates;
        $in=fn(string $state)=>in_array(RequestStatus::key($state),$keys,true);
        return $q->where(function($query)use($automatic,$delayed,$staff,$queued,$keys,$in,$ordersOff):void {
        if(in_array('queued',$keys,true)){$query->orWhereIntegerInRaw('domains_operations.id',$queued);}
        if(in_array('in_progress',$keys,true)){$query->orWhereIn('domains_operations.id',$automatic);}
        if(in_array('delayed',$keys,true)){$query->orWhereIn('domains_operations.id',$delayed);}
        if(in_array('under_review',$keys,true)){$query->orWhereIntegerInRaw('domains_operations.id',$staff);}
        $query->orWhere(function($q)use($automatic,$delayed,$staff,$queued,$in,$keys,$ordersOff):void {
        $q->whereIntegerNotInRaw('domains_operations.id',[...$automatic,...$delayed,...$staff,...$queued])->where(function($q) use ($in,$keys,$ordersOff) {
            if (in_array('on_hold',$keys,true)) { $q->orWhere(fn($held)=>self::heldAcquisition($held,$ordersOff)); }
            $paying=in_array('payment_processing',$keys,true);
            $q->orWhere(function($q) use ($in,$paying,$ordersOff) {
            $q->whereNot(fn($held)=>self::heldAcquisition($held,$ordersOff))->where(function($q) use ($in,$paying,$ordersOff) {
            // Matches nothing until a state matches. An empty group would be dropped and match every request.
            $q->whereRaw('0 = 1');
            foreach (array_keys(RequestStatus::STATES) as $state) {
                if (!$in($state)) { continue; }
                $q->orWhere(function($q) use ($state,$ordersOff) {
                    $q->where('state',$state);
                    if ($state==='waiting') { $q->whereNot(fn($q)=>self::paymentProcessing($q)); }
                    foreach (RequestStatus::READS_AS as $rule) { if ($rule[0]===$state) { $q->whereNot(fn($q)=>self::readsAs($q,$rule,$ordersOff)); } }
                });
            }
            if ($paying) { $q->orWhere(fn($q)=>self::paymentProcessing($q->where('state','waiting'))); }
            foreach (RequestStatus::READS_AS as $as=>$rule) { if ($in($as)) { $q->orWhere(fn($q)=>self::readsAs($q,$rule,$ordersOff)); } }
            });
            });
        });
        });
        });
    }
    /** SQL form of Labels::paymentProcessing for a waiting request. */
    private static function paymentProcessing(Builder $q): Builder
    {
        return $q->whereNull('safe_code')->whereExists(fn($paid)=>$paid->selectRaw('1')->from('invoices')->join('invoice_transactions','invoice_transactions.invoice_id','=','invoices.id')
            ->whereColumn('invoices.id','domains_operations.invoice_id')->where('invoices.status','pending')->where('invoice_transactions.status',InvoiceTransactionStatus::Processing->value));
    }
    /** SQL form of RequestFacts::heldAcquisition, including queued registrations stopped by Orders off and transfers staff held. */
    private static function heldAcquisition(Builder $q, array $ordersOff): Builder
    {
        return $q->where(fn($q)=>$q->where('action','register')->where(fn($q)=>$q
            ->where(fn($q)=>$q->where('state','held')->where(fn($q)=>$q->whereNull('safe_code')->orWhereNotIn('safe_code',RequestStatus::SETUP_CODES)))
            ->orWhere(fn($q)=>self::whereOrdersOff($q->where('state','queued')->whereNot(fn($q)=>Operations::whereClaimed($q)),$ordersOff))))
            ->orWhere(fn($q)=>$q->where('action','transfer')->where('state','held')->where('safe_code',RequestFacts::HELD_TRANSFER_CODE));
    }
    /** Orders are off for the request's own account. The word (RequestFacts::status) and the filter (whereOrdersOff) use this one rule.
     * With an ordersOffAccounts() snapshot it reads that, so every row of one list uses the same accounts. */
    public static function ordersOff(Operation $op, ?array $accounts=null): bool
    {
        if ($accounts!==null) { return $op->account_fingerprint!==null&&isset($accounts[self::accountKey($op->server_id,$op->registrar_key,$op->account_fingerprint)]); }
        $account=Account::where('server_id',$op->server_id)->where('registrar_key',$op->registrar_key)->where('account_fingerprint',$op->account_fingerprint)->first();
        return $account!==null&&!$account->processing_enabled;
    }
    /** The accounts with Orders off, read once. A list passes this to its Status filter and its row words.
     * @return array<string,array{0:int,1:string,2:string}> by accountKey() */
    public static function ordersOffAccounts(): array
    {
        $accounts=[];
        // A missing fingerprint matches no request, as in SQL.
        // Whether an account sends is not a column: a Live account saved On reads off without its approval, so each Live account is asked.
        $rows=Account::query()->whereNotNull('account_fingerprint')->where(fn($q)=>$q->where('processing_enabled',false)->orWhere('environment','live'))
            ->orderBy('server_id')->get();
        foreach ($rows->reject->processing_enabled as $a) {
            $accounts[self::accountKey($a->server_id,$a->registrar_key,$a->account_fingerprint)]=[(int)$a->server_id,(string)$a->registrar_key,(string)$a->account_fingerprint];
        }
        return $accounts;
    }
    public static function accountKey(mixed $server, mixed $registrar, mixed $fingerprint): string
    { return (int)$server."\0".$registrar."\0".$fingerprint; }
    private static function whereOrdersOff(Builder $q, array $accounts): Builder
    {
        // Matches nothing until an account matches. An empty group would be dropped and match every request.
        return $q->where(function($q) use ($accounts) {
            $q->whereRaw('0 = 1');
            foreach ($accounts as [$server,$registrar,$fingerprint]) {
                $q->orWhere(fn($q)=>$q->where('domains_operations.server_id',$server)->where('domains_operations.registrar_key',$registrar)
                    ->where('domains_operations.account_fingerprint',$fingerprint));
            }
        });
    }
    /** One RequestStatus::READS_AS rule. Codes need a value, so NOT of a rule keeps rows with no code. */
    private static function readsAs(Builder $q, array $rule, array $ordersOff): Builder
    {
        [$state,$codes,$off]=$rule; $q->where('state',$state);
        if ($codes!==null) { $q->whereNotNull('safe_code')->whereIn('safe_code',$codes); }
        // Orders off holds queued work no worker has claimed (RequestFacts::status).
        return $off ? self::whereOrdersOff($q->whereNot(fn($q)=>Operations::whereClaimed($q)),$ordersOff) : $q;
    }
    public static function paidUncertainty(Builder $q): Builder
    {
        return $q->where('funding_basis','paid_invoice')->where(function($q) {
            $q->whereIn('state',OperationEvent::UNCONFIRMED)->orWhere(fn($q)=>Operations::whereClaimed($q))->orWhere('safe_code','transfer_provider_rejected')
                ->orWhereIn('safe_code',['transfer_needs_action','management_provider_refused']);
        });
    }
}
