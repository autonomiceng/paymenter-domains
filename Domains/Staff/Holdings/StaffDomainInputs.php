<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Holdings;
use App\Models\{Invoice, InvoiceTransaction, Service, ServiceCancellation};
use Illuminate\Support\Facades\Schema;
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Presentation\RequestStatus;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeCancellation;
use Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney;
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\OperationQueries;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalCycles;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalStop;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ReadStates;
/** What the staff status and the Registration card read beyond the domain row, in one batch per page.
 * Hides nothing from history: the alert rows stay until an inspection closes them. */
final class StaffDomainInputs
{
    /** Renewal request states that still have a next step. */
    private const OPEN_RENEWAL=['waiting','queued','pending','held','uncertain'];
    /** @param iterable<Domain> $domains
     * @param ?array $ordersOff an OperationQueries::ordersOffAccounts() snapshot, shared with the list's Status filter. Null reads it when a row needs it.
     * @return array<int,array{alerts:list<array{code:string,request:?int,failed:bool}>,late:bool,renewal:?Operation,off:?bool,invoice:?Invoice,closed:bool,waiting:?Operation,orders_off:bool,accounts:?array,reads:ReadStates}> by domain id.
     * off: automatic renewal is off, null when its saved data can't be read. invoice and closed: what OwnedDomains::order reads. waiting: the newest request not finished.
     * orders_off: Orders are off for the account of a queued registration or transfer request. accounts: the snapshot the row's note and step read.
     * reads: the page's registrar read states (ReadStates), read once if a row asks.
     * $release: for the alert count, which needs only whether staff must act. Each row then carries release, the page's registrar accounts and
     * request invoice statuses read once, and RequestFacts::readyMessage skips its wording-only reads, so the count reads a fixed number of queries per page. */
    public static function for(iterable $domains, ?array $ordersOff=null, bool $release=false): array
    {
        $domains=collect($domains); $ids=$domains->pluck('id')->all();
        $queued=$domains->filter(fn(Domain $d)=>$d->latestAcquisition?->state==='queued')->keyBy('id');
        // Without a queued registration or transfer no row reads the snapshot for its word, so its notes read the accounts now.
        $ordersOff??=$queued->isEmpty()?null:OperationQueries::ordersOffAccounts();
        $open=Schema::hasTable('domains_obligation_alerts') ? ObligationAlerts::open($ids)
            ->orderBy('id')->get(['domain_id','code','operation_id','last_seen'])->groupBy('domain_id') : collect();
        // Every renewal, because only the newest one counts. All requests of a domain with a linked alert, to check its fixes.
        $linked=$open->flatten(1)->whereNotNull('operation_id')->pluck('domain_id')->unique()->values()->all();
        $operations=Operation::withAcquisitionStep()->whereIn('domain_id',$ids)->where(function($q)use($linked,$release):void{
                $q->where('action','renew')->orWhereIn('domain_id',$linked);
                if($release){$q->orWhereIn('state',[...StaffDomainStatus::MOVING,'held','uncertain']);}
            })
            ->with('invoice')->orderBy('id')->get()->groupBy('domain_id');
        $services=$domains->pluck('service_id')->filter()->unique()->values()->all();
        $statuses=Service::whereIn('id',$services)->pluck('status','id');
        $cancel=NativeCancellation::withIntents(ServiceCancellation::whereIn('service_id',$services)->get(),$services,true);
        $invoices=Invoice::whereIn('id',$domains->map(fn(Domain $d)=>$d->latestAcquisition?->invoice_id)->filter()->unique()->all())->get(['id','user_id','status'])->keyBy('id');
        $moneyFor = $release ? self::orderMoney($domains->pluck('latestAcquisition')->filter()) : null;
        $waiting=($release?$operations->flatten(1)->filter(fn(Operation $op)=>in_array($op->state,[...StaffDomainStatus::MOVING,'held','uncertain'],true))
            :Operation::withAcquisitionStep()->whereIn('domain_id',$ids)->whereIn('state',[...StaffDomainStatus::MOVING,'held','uncertain'])->orderBy('id')->get())->keyBy('domain_id');
        $requests=[...$domains->pluck('latestAcquisition')->filter()->all(),...$operations->flatten(1)->all(),...$waiting->all()];
        // Each request's send history is read once here: the status rules ask whether it was sent many times per row.
        Operation::loadAcquisitionAttempts($requests, sends: true);
        $reads=new ReadStates($domains);
        $accounts=$release?['accounts'=>self::accounts([...$domains->all(),...$requests]),'invoices'=>self::invoiceStatuses($requests)]:null;
        $inputs=[];
        foreach ($domains as $d) {
            $ops=$operations[$d->id]??collect(); $rows=$open[$d->id]??collect(); $current=RenewalCycles::current($d,$ops)->last();
            $replaced=$current!==null&&$current->safe_code!=='renewal_cancelled_unpaid';
            $stops=$cancel->where('service_id',$d->service_id)->values();
            try { $off=RenewalStop::stopped(['domain'=>$d,'cancel'=>$stops]); } catch (\Throwable) { $off=null; }
            $invoice=$invoices->get($d->latestAcquisition?->invoice_id);
            $live=$rows->reject(fn(object $a)=>$a->code==='renewal_unpaid'&&$replaced||$a->code==='observation_review'&&(DomainDecisions::ended($d)||$d->status==='departed')
                ||ObligationAlerts::outdated($a,$a->operation_id===null?null:$ops->firstWhere('id',(int)$a->operation_id),$ops,$d,$reads));
            $inputs[$d->id]=['alerts'=>$live->map(function(object $a)use($ops):array {
                    $request=$a->operation_id===null?null:(int)$a->operation_id;
                    $op=$request===null?null:$ops->firstWhere('id',$request);
                    // The head and list keep the failed-request wording without another read per domain.
                    return ['code'=>$a->code,'request'=>$request,'failed'=>$a->code==='operation_review'&&$op?->state==='rejected'&&!RequestStatus::closed($op->state,$op->safe_code),
                        'money'=>$a->code==='operation_review'&&$op!==null&&ObligationAlerts::moneyReview($op)];
                })->values()->all(),
                'late'=>$rows->contains('code','acquisition_late_money'),
                'renewal'=>$current&&in_array($current->state,self::OPEN_RENEWAL,true)?$current:null,'off'=>$off,
                'invoice'=>(int)$invoice?->user_id===(int)$d->user_id?$invoice:null,'closed'=>OwnedDomains::closed($statuses->get($d->service_id),$stops->isNotEmpty()),'waiting'=>$waiting->get($d->id),
                'orders_off'=>$queued->has($d->getKey())&&OperationQueries::ordersOff($d->latestAcquisition,$ordersOff),'accounts'=>$ordersOff,'reads'=>$reads,
                ...($accounts?['release'=>$accounts,'order_money'=>$moneyFor]:[])];
        }
        return $inputs;
    }
    /** A cancelled order's payment outcome can change whether its alert still waits for staff. */
    private static function orderMoney(\Illuminate\Support\Collection $orders): \Closure
    {
        $ids = $orders->filter(OwnedDomains::readsOrderMoney(...))->pluck('invoice_id')->filter()->unique()->values();
        $money = [];
        if ($ids->isNotEmpty()) {
            $invoices = Invoice::whereIntegerInRaw('id', $ids)->get();
            $rows = InvoiceTransaction::with('gateway')->whereIntegerInRaw('invoice_id', $ids)->orderBy('id')->get();
            $money = InvoiceMoney::projectBatch($invoices, $rows, InvoiceMoney::peers($ids->all()));
        }
        return static fn (int $id): array => $money[$id] ?? throw new \DomainException('Order payment outcome is unavailable.');
    }
    /** Each request invoice's status in one query, by invoice id; null when the invoice is missing.
     * @param list<Operation> $requests
     * @return array<int,?string> */
    private static function invoiceStatuses(array $requests): array
    {
        $ids=array_values(array_unique(array_map('intval',array_filter(array_map(fn(Operation $op)=>$op->invoice_id,$requests),fn($id)=>$id!==null))));
        if (!$ids) { return []; }
        return array_replace(array_fill_keys($ids,null),Invoice::whereIn('id',$ids)->pluck('status','id')->all());
    }
    /** The registrar account of each domain and request, in one query, keyed by OperationQueries::accountKey. A missing account maps to null.
     * @param list<Domain|Operation> $rows
     * @return array<string,?Account> */
    private static function accounts(array $rows): array
    {
        $keys=[];
        foreach ($rows as $r) { $keys[OperationQueries::accountKey($r->server_id,$r->registrar_key,$r->account_fingerprint)]=[$r->server_id,$r->registrar_key,$r->account_fingerprint]; }
        if (!$keys) { return []; }
        $found=Account::query()->where(function ($q) use ($keys): void {
            foreach ($keys as [$server,$registrar,$fingerprint]) {
                $q->orWhere(fn($w)=>$w->where('server_id',$server)->where('registrar_key',$registrar)->where('account_fingerprint',$fingerprint));
            }
        })->orderBy('id')->get();
        $accounts=array_fill_keys(array_keys($keys),null);
        foreach ($found as $a) { $accounts[OperationQueries::accountKey($a->server_id,$a->registrar_key,$a->account_fingerprint)]??=$a; }
        return $accounts;
    }
}
