<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Holdings;
use App\Models\{Invoice, InvoiceTransaction, Service, ServiceCancellation};
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Presentation\RequestStatus;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\{DomainStateInputs, PendingOrder};
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeCancellation;
use Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney;
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\OperationQueries;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalCycles;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalStop;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ReadStates;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationEvent;
/** What the staff status and the Registration card read beyond the domain row, in one batch per page.
 * Hides nothing from history: the alert rows stay until an inspection closes them. */
final class StaffDomainInputs
{
    /** Renewal request states that still have a next step. */
    /** @param iterable<Domain> $domains
     * @param ?array $ordersOff an OperationQueries::ordersOffAccounts() snapshot, shared with the list's Status filter. Null reads it when a row needs it.
     * @return array<int,array{alerts:list<array{code:string,request:?int,failed:bool}>,late:bool,renewal:?Operation,off:?bool,invoice:?Invoice,closed:bool,service:?Service,cancel:\Illuminate\Support\Collection,owned:bool,waiting:?Operation,orders_off:bool,accounts:?array,reads:ReadStates}> by domain id.
     * off: automatic renewal is off, null when its saved data can't be read. invoice and closed: what PendingOrder::order reads. service, cancel and owned: what DomainBilling::nextInvoice reads. waiting: the newest request not finished.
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
        $open=ObligationAlerts::open($ids)
            ->orderBy('id')->get(['domain_id','code','operation_id','last_seen'])->groupBy('domain_id');
        // We need only the last request in RenewalCycles::current for this holding, account, generation and expiry day.
        $latest=Operation::select('id')->whereColumn('domain_id','domains_domains.id')
            ->whereColumn('domains_operations.authority_generation','domains_domains.authority_generation')
            ->whereColumn('domains_operations.account_fingerprint','domains_domains.account_fingerprint')
            ->where('action','renew')->whereRaw('date(base_expires_at) = date(provider_expires_at)')->latest('id')->limit(1);
        $renewals=Domain::whereKey($ids)->selectSub($latest,'renewal_id')->toBase()->pluck('renewal_id')->filter();
        // A linked alert still needs all requests for its domain to check for fixes.
        $linked=$open->flatten(1)->whereNotNull('operation_id')->pluck('domain_id')->unique()->values()->all();
        $operations=Operation::withAcquisitionStep()->whereIn('domain_id',$ids)->where(function($q)use($linked,$release,$renewals):void{
                $q->whereIn('id',$renewals)->orWhereIn('domain_id',$linked);
                if($release){$q->orWhereIn('state',[...StaffDomainStatus::MOVING,'held','uncertain']);}
            })
            ->with('invoice')->orderBy('domain_id')->orderBy('id')->get()->groupBy('domain_id');
        $services=$domains->pluck('service_id')->filter()->unique()->values()->all();
        // Whole rows: billing's proofs read them too.
        $held=Service::whereIn('id',$services)->get()->keyBy('id');
        $cancel=NativeCancellation::withIntents(ServiceCancellation::whereIn('service_id',$services)->get(),$services,true);
        $invoices=Invoice::whereIn('id',$domains->map(fn(Domain $d)=>$d->latestAcquisition?->invoice_id)->filter()->unique()->all())->get(['id','user_id','status'])->keyBy('id');
        // A cancelled order's payment and a renewal's settled money can change whether an alert still waits for staff.
        $moneyFor=InvoiceMoney::reader($domains->pluck('latestAcquisition')->filter()->filter(PendingOrder::readsOrderMoney(...))
            ->concat($operations->flatten(1)->where('action','renew')->whereIn('id',$open->flatten(1)->pluck('operation_id')))->pluck('invoice_id'));
        $waiting=($release?$operations->flatten(1)->filter(fn(Operation $op)=>in_array($op->state,[...StaffDomainStatus::MOVING,'held','uncertain'],true))
            :Operation::withAcquisitionStep()->whereIn('domain_id',$ids)->whereIn('state',[...StaffDomainStatus::MOVING,'held','uncertain'])->orderBy('id')->get())->keyBy('domain_id');
        $requests=[...$domains->pluck('latestAcquisition')->filter()->all(),...$operations->flatten(1)->all(),...$waiting->all()];
        // Each request's send history is read once here: the status rules ask whether it was sent many times per row.
        Operation::loadAcquisitionAttempts($requests, sends: true);
        $reads=new ReadStates($domains);
        $accounts=$release?['accounts'=>self::accounts([...$domains->all(),...$requests]),'invoices'=>self::invoiceStatuses($requests)]:null;
        $inputs=[];
        $cycles=$domains->keyBy('id')->map(fn(Domain $d)=>RenewalCycles::current($d,$operations[$d->id]??collect())->last())->filter();
        // The alert count shows no renewal, so it doesn't ask.
        if (!$release) { OperationQueries::loadEarlyRenewals($cycles); }
        $owned=$release?[]:DomainStateInputs::ownedCycles($domains->keyBy('id')->all(),$held->all(),$cycles);
        foreach ($domains as $d) {
            $ops=$operations[$d->id]??collect(); $rows=$open[$d->id]??collect(); $current=$cycles->get($d->id);
            $replaced=$current!==null&&$current->safe_code!=='renewal_cancelled_unpaid';
            $stops=$cancel->where('service_id',$d->service_id)->values();
            try { $off=RenewalStop::stopped(['domain'=>$d,'cancel'=>$stops]); } catch (\Throwable) { $off=null; }
            $invoice=$invoices->get($d->latestAcquisition?->invoice_id);
            $live=$rows->reject(fn(object $a)=>$a->code==='renewal_unpaid'&&$replaced||$a->code==='observation_review'&&(DomainDecisions::ended($d)||$d->status==='departed')
                ||ObligationAlerts::outdated($a,$a->operation_id===null?null:$ops->firstWhere('id',(int)$a->operation_id),$ops,$d,$reads,$moneyFor));
            $inputs[$d->id]=['alerts'=>$live->map(function(object $a)use($ops):array {
                    $request=$a->operation_id===null?null:(int)$a->operation_id;
                    $op=$request===null?null:$ops->firstWhere('id',$request);
                    // The head and list keep the failed-request wording without another read per domain.
                    return ['code'=>$a->code,'request'=>$request,'failed'=>$a->code==='operation_review'&&$op?->state==='rejected'&&!RequestStatus::closed($op->state,$op->safe_code),
                        'money'=>$a->code==='operation_review'&&$op!==null&&ObligationAlerts::moneyReview($op)];
                })->values()->all(),
                'late'=>$rows->contains('code','acquisition_late_money'),
                'renewal'=>$current&&in_array($current->state,OperationEvent::OPEN,true)?$current:null,'off'=>$off,
                'invoice'=>(int)$invoice?->user_id===(int)$d->user_id?$invoice:null,'closed'=>PendingOrder::closed($held->get($d->service_id)?->status,$stops->isNotEmpty()),'waiting'=>$waiting->get($d->id),
                'service'=>$held->get($d->service_id),'cancel'=>$stops,'owned'=>isset($owned[$d->id]),
                'orders_off'=>$queued->has($d->getKey())&&OperationQueries::ordersOff($d->latestAcquisition,$ordersOff),'accounts'=>$ordersOff,'reads'=>$reads,
                'order_money'=>$moneyFor,...($accounts?['release'=>$accounts]:[])];
        }
        return $inputs;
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
