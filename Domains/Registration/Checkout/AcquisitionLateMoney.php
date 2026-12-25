<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registration\Checkout;
use Paymenter\Extensions\Servers\Domains\Money\Native\HoldingNativeLocks;
use App\Models\{Invoice, InvoiceTransaction, Service, ServiceCancellation};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney;
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\Support\FreshTransaction;
use Paymenter\Extensions\Servers\Domains\Money\Returns\{ReceiptReturns, RefundPayment, ReturnOutcome};
/** Payment activity on an order already closed: a late receipt, a refund or a reactivated service. Staff get an
 * alert; each alert writer rereads under the native locks before it records. */
final readonly class AcquisitionLateMoney
{
    public function __construct(private Clock $clock){}
    /** Reads a scan page's financial history once, so each row's inspection shares it.
     * Every alert writer still rereads under its native locks. */
    public static function observe(array $domains): ?array
    {
        if(DB::transactionLevel()>0){return null;}
        try {
            // One read for the acquisitions and every other operation on their invoices. Each half reads its own index;
            // an OR of the two read every operation.
            $acquisitions = static fn ($q) => $q->whereIn('domain_id', $domains)->whereIn('action', ['register', 'transfer']);
            $rows = Operation::withAcquisitionStep()->where($acquisitions)
                ->unionAll(Operation::withAcquisitionStep()->whereNot($acquisitions)
                    ->whereIn('invoice_id', $acquisitions(Operation::query()->select('invoice_id')->whereNotNull('invoice_id'))))->orderBy('id')->get();
            $ops = $rows->filter(fn ($op) => in_array((int) $op->domain_id, $domains) && in_array($op->action, ['register', 'transfer'], true))->values();
            Operation::loadAcquisitionAttempts($ops);
            return self::observations($ops, $rows->whereNotNull('invoice_id')) + ['operationsByDomain' => $ops->groupBy('domain_id')];
        }
        catch(\Exception){ return null; /* Individual inspection retains its usual diagnostics on an unreadable batch. */ }
    }
    private static function observations(\Illuminate\Support\Collection $ops,?\Illuminate\Support\Collection $peers=null): array
    {
        $ids=$ops->pluck('invoice_id')->filter()->unique();
        $invoices=Invoice::whereIn('id',$ids)->get()->keyBy('id');
        $payments=InvoiceTransaction::with('gateway')->whereIn('invoice_id',$ids)->orderBy('id')->get()->groupBy('invoice_id');
        $peers=($peers??Operation::whereIn('invoice_id',$ids)->orderBy('id')->get())->groupBy('invoice_id');
        $money=InvoiceMoney::projectBatch($invoices,$payments->flatten(1),$peers->flatten(1));
        return compact('invoices','payments','peers','money');
    }
    public function lateMoney(Domain $seed,?array $observations=null): void
    {
        $service=Service::whereKey($seed->service_id)->value('status');
        $cancelled=ServiceCancellation::where('service_id',$seed->service_id)->exists()
            ||DB::table('domains_native_intents')->where('service_id',$seed->service_id)->exists();
        // Batch the preliminary history reads only outside transactions. The authoritative path below
        // still takes the native prefix and rereads each operation before recording any alert.
        $observed=DB::transactionLevel()===0;
        if ($observed && $observations !== null) {
            $ops = $observations['operationsByDomain']->get($seed->id, collect());
        } else {
            $ops = $seed->operations()->when($observed, fn ($q) => $q->withAcquisitionStep())
                ->whereIn('action', ['register', 'transfer'])->get();
            if ($observed) { Operation::loadAcquisitionAttempts($ops); }
        }
        ['invoices'=>$invoices,'payments'=>$payments,'peers'=>$peers,'money'=>$money]=$observed
            ?($observations??self::observations($ops)):['invoices'=>null,'payments'=>null,'peers'=>null,'money'=>[]];
        $hit=$ops->contains(function($op)use($seed,$service,$cancelled,$observed,$invoices,$payments,$peers,$money){
            if(self::needsSnapshot($op,$service)){return true;}
            if(!self::closed($op,$seed,$service,$cancelled)){return false;}
            $status=$observed?($invoices[$op->invoice_id]?->status??null):InvoiceMoney::status($op->invoice_id);
            $transactions=$observed?($payments[$op->invoice_id]??collect()):InvoiceMoney::postings($op->invoice_id)->orderBy('id')->get();
            $projection=$observed?$money[$op->invoice_id]??null:self::money($op,$transactions);
            if(!self::activity($op,$service,$status,$transactions,$projection,$observed?($peers[$op->invoice_id]??collect()):null)){
                return ObligationAlerts::hasOpen((int)$op->id,['acquisition_late_money']);
            }
            $key=ObligationAlerts::key($seed,'acquisition_late_money',(int)$op->id,self::identity($seed,$service,$status,$transactions,$projection));
            return !DB::table('domains_obligation_alerts')->where('alert_key',$key)->whereNull('resolved_at')->exists();
        });
        if(!$hit){return;}
        FreshTransaction::run(function()use($seed):void {
            $l=HoldingNativeLocks::take((int)$seed->user_id,(int)$seed->service_id,seed:$seed);
            $d=Domain::whereKey($seed->id)->lockForUpdate()->firstOrFail();
            $ops=$d->operations()->orderBy('id')->lockForUpdate()->get();
            $l['transactions']=HoldingNativeLocks::transactions($l['invoices']->pluck('id'));
            $service=$l['service']->status;$cancelled=$l['cancel']->where('service_id',$d->service_id)->isNotEmpty();
            foreach($ops->whereIn('action',['register','transfer'])as$op){
                $transactions=$l['transactions']->where('invoice_id',$op->invoice_id);$status=$l['invoices']->firstWhere('id',$op->invoice_id)?->status;
                if(self::needsSnapshot($op,$service)){
                    self::retainClosure($op,$transactions,$status,$this->clock->now(),cancelled:true);
                    continue;
                }
                if(!self::closed($op,$d,$service,$cancelled)){continue;}
                $projection=self::money($op,$transactions);
                if(!self::activity($op,$service,$status,$transactions,$projection)){
                    ObligationAlerts::resolveOperation((int)$op->id,['acquisition_late_money'],$this->clock->now()->getTimestamp());
                    continue;
                }
                // Existing alert identities distinguish later activity from repeated observations.
                $identity=self::identity($d,$service,$status,$transactions,$projection);
                ObligationAlerts::record($d,'acquisition_late_money',$this->clock->now()->getTimestamp(),(int)$op->id,$identity);
            }
        });
    }
    private static function money(Operation $op, \Illuminate\Support\Collection $transactions): ?array
    { try{return InvoiceMoney::project((int)$op->invoice_id,$transactions);}catch(\Exception){return null;} }
    private static function identity(Domain $d,?string $service,?string $invoice,\Illuminate\Support\Collection $transactions,?array $projection): string
    {
        $basis=[$service,$invoice,AcquisitionClosure::payments($transactions),$projection['attentionFingerprint']??'unreadable'];
        // The native guard retains each reactivation before its status SQL.
        if($service==='active'&&isset($d->renewal_policy['late_payment_service_event'])){$basis[]=$d->renewal_policy['late_payment_service_event'];}
        return hash('sha256',json_encode($basis,JSON_THROW_ON_ERROR));
    }
    /** Caller holds the native service prefix, domains and operations before the status SQL. */
    public static function prepareReactivation(Domain $d,\Illuminate\Support\Collection $ops,string $service): void
    {
        if($service==='active'||!$ops->where('domain_id',$d->id)->contains(fn($op)=>self::closed($op,$d,$service,false))){return;}
        $event=bin2hex(random_bytes(16));
        if(!$d->update(['renewal_policy'=>[...($d->renewal_policy??[]),'late_payment_service_event'=>$event]])
            ||($d->fresh()->renewal_policy['late_payment_service_event']??null)!==$event){
            throw new \DomainException('Domain reactivation could not be recorded. Reload this page and try again.');
        }
    }
    private static function closed($op,Domain $d,?string $service,bool $cancelled): bool
    {
        if(isset($op->policy['native_acquisition_closure'])){return true;}
        if($op->closeAuthority()!==null){return true;}
        if($op->state==='succeeded'){return false;}
        return $op->safe_code===UnpaidAcquisitionProof::CODE||$op->returnDecided()
            ||(($service==='cancelled'||$cancelled)&&in_array($d->status,[...Domain::PENDING,'cancelled'],true));
    }
    private static function needsSnapshot($op,?string $service): bool
    {return $service==='cancelled'&&$op->safe_code!==UnpaidAcquisitionProof::CODE&&!$op->returnDecided()&&(!isset($op->policy['native_acquisition_closure'])||!isset($op->policy['native_acquisition_cancelled_at']));}
    /** Caller already owns the native invoice/service prefix and the operation lock. */
    public static function retainClosure(Operation $op, \Illuminate\Support\Collection $transactions, ?string $invoice,
        \DateTimeInterface $at, bool $cancelled = false): void
    { AcquisitionClosure::retain($op, $transactions, $invoice, $at, $cancelled); }
    /** Only receipts above the remaining charges can be late on a shared invoice. */
    public static function paidOtherLines(Operation $op,?array $money): bool
    { return $op->safe_code===UnpaidAcquisitionProof::CODE && isset($money['closedLineShares'][$op->invoice_item_id]) && $money['T']>0 && $money['pool']<=$money['T']; }
    private static function activity($op,?string $service,?string $invoice,\Illuminate\Support\Collection $transactions,?array $money,?\Illuminate\Support\Collection $observedPeers=null): bool
    {
        if($service==='active'&&(isset($op->policy['native_acquisition_cancelled_at'])||$op->returnDecided()||$op->closeAuthority()===null)){return true;}
        try{
            if(self::paidOtherLines($op,$money)){return false;}
            if(!$money||InvoiceMoney::returnBlocked($money)||$money['pending']){return true;}
            $closure=$op->policy['native_acquisition_closure']??null;
            if(is_array($closure)){
                $activity=ReceiptReturns::activityTransactions($op,$transactions,$money);
                return AcquisitionClosure::payments($activity)!==$closure['payments']||($invoice==='paid'&&$closure['invoice_status']!=='paid');
            }
            if($op->moneyRecorded()&&ReturnOutcome::of($op,$money)->pending()===0){
                $credited=RefundPayment::lateCredited($op,$money,$observedPeers);
                // Kept peers retain their original receipt share. A new receipt still needs inspection, and so does a
                // receipt that grew past its credit on a fully retired order, which returns every receipt in full.
                $full=$op->safe_code===UnpaidAcquisitionProof::CODE;
                foreach($money['receipts'] as $id=>$receipt){if($receipt['net']>0&&(!isset($credited[$id])||$full&&$credited[$id]<$receipt['gross'])){return true;}}
                return false;
            }
            return !InvoiceMoney::settled($money);
        }
        catch(\Throwable){return true;} // Unreadable evidence still needs a check.
    }
}
