<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Identity;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\AcquisitionRetryProof;
use Paymenter\Extensions\Servers\Domains\Money\Native\HoldingNativeLocks;
use App\Models\{Invoice,InvoiceItem,Service,ServiceCancellation};
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\{DB,Schema};
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAuthority;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\HookRegistration;
use Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{AcquisitionRetirement, UnpaidAcquisitionProof};
use Paymenter\Extensions\Servers\Domains\Support\FreshTransaction;
/** Scoped native write guards. No provider calls and no transaction spans two model events. */
final class NativeCancellation
{
    private static ?\WeakMap $adoptions = null;
    private static ?\WeakMap $intentTables = null;
    public const MESSAGE="The registration or transfer result has not been verified. Check the domain's requests on the Domains page before cancelling or suspending it.";
    public static function boot(): void
    {
        if(!HookRegistration::claim(Service::getEventDispatcher(),self::class)){return;}
        // Creation and ordinary reassignment are guarded. Privileged numeric reassignment is
        // unsupported: Eloquent passes extras to SQL after events, concealing arithmetic targets.
        foreach(['creating','updating']as$event){ServiceCancellation::$event(static function(ServiceCancellation $c):void {
            if (isset(self::$adoptions[$c])) {
                $expected = self::$adoptions[$c];
                if ($c->exists || $c->getTable() !== (new ServiceCancellation)->getTable()
                    || array_intersect_key($c->getAttributes(), $expected) !== $expected
                    || array_diff(array_keys($c->getAttributes()), ['service_id', 'type', 'reason', 'created_at', 'updated_at']) !== []) {
                    throw new \DomainException('Adoption cancellation changed during save.');
                }
                return;
            }
            if ($c->exists && $c->isDirty()) { self::retained($c); }
            $ids=[...array_column(NativeIdentity::rows($c),'service_id'),...self::values($c->getAttributes(),'service_id')];
            foreach(array_unique(array_filter($ids))as$id){self::guard((int)$id,'cancellation',$c);}
        });}
        ServiceCancellation::deleting(static function(ServiceCancellation $c):void {
            self::retained($c);
        });
        Service::updating(static function(Service $s):void {
            if($s->isDirty('status')&&$s->status==='active'&&!NativeDomainGuard::identityProjection($s)){
                foreach(array_unique(array_filter(array_column(NativeIdentity::rows($s),'id'))) as $id){self::guard((int)$id,'reactivation',reactivation:$s);}
            }
            // Active is native paid billing state, regardless of caller or registrar progress.
            $unsafe=['cancelled','suspended'];$attrs=$s->getAttributes();$aliases=$attrs;unset($aliases['status']);
            if(NativeDomainGuard::identityProjection($s)){return;}
            $proposed=array_map('strtolower',self::values($attrs,'status'));
            if(!array_intersect($proposed,$unsafe)){return;}
            $stored=Service::find($s->getRawOriginal('id')??$s->id)?->status;
            if((!NativeIdentity::dirty($s,['status'])&&!array_diff(array_intersect($proposed,$unsafe),[(string)$stored])
                    &&!array_intersect(array_map('strtolower',self::values($aliases,'status')),$unsafe))
                ){return;}
            foreach(array_unique(array_filter(array_column(NativeIdentity::rows($s),'id')))as$id){self::guard((int)$id,'status',closing:strtolower((string)$s->status)==='cancelled');}
        });
    }
    /** Exact one-row public model write under the retained native prefix; no general callback grant. */
    public static function forAdoption(HoldingIdentityLock $lock, array $e): ?int
    {
        $n = $lock->nativeRows($e['native_identity']['user_id']); $service = $n['service'];
        $rows = $n['cancel']->where('service_id', $service->id);
        if ($rows->count() > 1 || $rows->contains(fn ($c) => !($c instanceof ServiceCancellation) || $c->type !== 'end_of_period')) {
            throw new \DomainException('Conflicting domain cancellation requires review.');
        }
        if (!$e['do_not_renew']) {
            if ($rows->isNotEmpty()) { throw new \DomainException('Cancellation intent changed. Verify again.'); }
            return null;
        }
        if ($e['native_identity']['service_id'] !== (int) $service->id
            || ($e['do_not_renew'] ?? null) !== true || $service->expires_at !== null) {
            throw new \DomainException('Verified adoption cancellation required.');
        }
        if ($rows->isNotEmpty()) { return (int) $rows->sole()->id; }
        $attrs = ['service_id' => (int) $service->id, 'type' => 'end_of_period', 'reason' => $e['reason']];
        $c = new ServiceCancellation($attrs); self::$adoptions ??= new \WeakMap; self::$adoptions[$c] = $attrs;
        try {
            $c->save(); $saved = ServiceCancellation::findOrFail($c->id);
            foreach ($attrs as $key => $value) { if ($saved->$key !== $value) { throw new \DomainException('Adoption cancellation changed during save.'); } }
            $lock->owners($e['native_identity']['user_id']);
            return (int) $saved->id;
        } finally { unset(self::$adoptions[$c]); }
    }
    /** Add owned intent to cancellation checks without inventing a native cancellation row. */
    public static function withIntents(Collection $cancel,array $serviceIds,bool $advisory=false): Collection
    {
        self::$intentTables ??= new \WeakMap; $connection=DB::connection();
        if(!isset(self::$intentTables[$connection])){
            if(!Schema::hasTable('domains_native_intents')){return $cancel;}
            self::$intentTables[$connection]=true;
        }
        $rows=\Paymenter\Extensions\Servers\Domains\Models\NativeIntent::whereIn('service_id',$serviceIds)->orderBy('service_id')
            ->when(!$advisory,fn($q)=>$q->lockForUpdate())->get();
        return $cancel->toBase()->concat($rows);
    }
    private static function guard(int $id,string $kind,?ServiceCancellation $cancellation=null,bool $closing=false,?Service $reactivation=null): void
    {
        $seed=Service::find($id);if(!$seed||!NativeIdentity::routed($seed)){return;}
        if(!Schema::hasTable('domains_native_intents')){
            self::refuse('Can’t cancel this domain right now. Contact support.',(int)$seed->id,$kind);
        }
        // Invoice prefix before all orders/services, then owned intents/domains/operations. We
        // never acquire a user lock after a native cron caller already locked its invoices.
        $write=static function()use($seed,$kind,$cancellation,$closing,$reactivation):void {
            $invoiceIds=InvoiceItem::where('reference_type',$seed->getMorphClass())->where('reference_id',$seed->id)->pluck('invoice_id')
                ->merge(Operation::where('service_id',$seed->id)->whereNotNull('invoice_id')->pluck('invoice_id'))->unique()->sort()->values();
            $invoices=HoldingNativeLocks::rows(Invoice::whereKey($invoiceIds));
            $items=HoldingNativeLocks::rows(InvoiceItem::whereIn('invoice_id', $invoiceIds));
            [$orders, $services]=HoldingNativeLocks::lockServices($items->where('reference_type',$seed->getMorphClass())->pluck('reference_id')->push($seed->id)->unique()->all());
            $service=$services->firstWhere('id',$seed->id);
            if(!$service){self::refuse('This domain changed while you were saving. Reload the page and try again.',(int)$seed->id,$kind);}
            DB::table('domains_native_intents')->where('service_id',$seed->id)->lockForUpdate()->get();
            $domains=Domain::where('service_id',$seed->id)->orderBy('id')->lockForUpdate()->get();
            $ops=Operation::where('service_id',$seed->id)->orderBy('id')->lockForUpdate()->get();
            // Payment rows of the locked invoices, last (HoldingNativeLocks::transactions).
            $money=HoldingNativeLocks::transactions($invoiceIds);
            if($ops->whereNotNull('invoice_id')->pluck('invoice_id')->diff($invoiceIds)->isNotEmpty()){
                self::refuse('This domain changed while you were saving. Reload the page and try again.',(int)$seed->id,$kind);
            }
            $acquisitions=$ops->whereIn('action',['register','transfer']);$allTerminal=$acquisitions->isNotEmpty();
            if($reactivation){
                // Paying the rest of a shared invoice tries to activate every service on it, even a waived order.
                if($service->status==='cancelled'&&$acquisitions->where('safe_code',UnpaidAcquisitionProof::CODE)->whereNotNull('waiver_note_id')->isNotEmpty()){$reactivation->status='cancelled';return;}
                foreach($domains as $d){AcquisitionRetirement::prepareReactivation($d,$acquisitions,$service->status);}
                return;
            }
            if($acquisitions->isEmpty()){
                // Require its authenticated current billing anchor, including later renewals; never a state label.
                foreach($domains as$d){
                    $anchor=$ops->firstWhere('operation_key',$d->renewal_policy['billing_anchor']['operation_key']??null);
                    $account=Account::where('server_id',$d->server_id)->first();
                    if($anchor&&$account&&HoldingAnchor::completed($anchor,$d,AccountBindings::binding($account))){$allTerminal=true;}
                }
            }
            // A stop grants no spending or mutation authority. Accept the original immutable
            // adoption root for end-of-period cancellation, never immediate termination.
            if ($kind === 'cancellation' && $cancellation?->type === 'end_of_period') {
                foreach ($domains as $d) {
                    if ($d->provenance !== 'adopted') { continue; }
                    $h = $d->snapshot['holding'] ?? []; $n = $h['native_identity'] ?? [];
                    $order = $orders->firstWhere('id', $service->order_id);
                    if (preg_match('/^[a-f0-9]{64}$/D', $h['reviewed_digest'] ?? '')
                        && $d->billing_managed && $service->expires_at === null
                        && (int) $d->user_id === (int) $service->user_id && (int) $order?->user_id === (int) $d->user_id
                        && ($n['service_id'] ?? null) === (int) $service->id && ($n['order_id'] ?? null) === (int) $service->order_id
                        && ($n['product_id'] ?? null) === (int) $service->product_id && ($n['annual_plan_id'] ?? null) === (int) $service->plan_id) { $allTerminal = true; }
                }
            }
            foreach($acquisitions as$op){
                $d=$domains->firstWhere('id',$op->domain_id);$account=$d?Account::where('server_id',$d->server_id)->first():null;
                $terminal=$d&&$account&&RenewalAuthority::resolved($op,$d,AccountBindings::binding($account));
                $allTerminal=$allTerminal&&$terminal;
                $status=$invoices->firstWhere('id',$op->invoice_id)?->status;
                $paid=$status==='paid'
                    ||$money->where('invoice_id',$op->invoice_id)->whereInStrict('status',InvoiceMoney::MOVING)->isNotEmpty();
                $attempted=!AcquisitionRetryProof::virgin($op)||($op->state==='rejected'&&$op->acquisitionTerminalProof(true)!==[]);
                if(!$terminal&&$paid&&!$attempted&&$op->state!=='uncertain'){
                    if($status==='cancelled'){$paid=false;}
                    elseif($status==='pending'){self::refuse("This order has a payment, so it can't be cancelled here. Ask billing to cancel its invoice; the payment is then returned.",(int)$seed->id,$kind);}
                }
                if(!$terminal&&($paid||$attempted)){self::refuse(self::MESSAGE,(int)$seed->id,$kind);}
            }
            if($acquisitions->isEmpty()&&!$allTerminal
                &&($service->status==='active'||$invoices->contains('status','paid')||$money->whereInStrict('status',InvoiceMoney::MOVING)->isNotEmpty())){
                self::refuse(self::MESSAGE,(int)$seed->id,$kind); // A missing ledger is not terminal proof.
            }
            // The committed intent closes the creating-check/INSERT gap. Never clear it on a
            // timeout or staff acknowledgement: the paused native request could still insert.
            // An unpaid pending service has no paid period to finish, including a closed ledger.
            if($cancellation&&$service->status==='pending'&&!$invoices->contains('status','paid')){$cancellation->type='immediate';}
            // Keep closure evidence at the guarded decision, before a lost after-commit wake
            // or native re-payment can erase the observable Cancelled state.
            if($closing){foreach($acquisitions as$op){
                AcquisitionRetirement::retainClosure($op,$money->where('invoice_id',$op->invoice_id),
                    $invoices->firstWhere('id',$op->invoice_id)?->status,now(),cancelled:true);
            }}
            if(!$allTerminal){
                DB::table('domains_native_intents')->insertOrIgnore(['service_id'=>$seed->id,'kind'=>$kind,'created_at'=>now()]);
            }
        };
        if(DB::transactionLevel()===0){FreshTransaction::run($write);}else{$write();}
    }
    private static function retained(ServiceCancellation $c): void
    {
        // A projected or stale model may omit its service; the persisted row names it.
        $stored = $c->exists ? ServiceCancellation::whereKey($c->getRawOriginal('id') ?? $c->id)->value('service_id') : null;
        foreach (Domain::whereIn('service_id', array_filter([$c->getRawOriginal('service_id'), $c->service_id, $stored]))->where('provenance', 'adopted')->get() as $d) {
            $h = $d->snapshot['holding'] ?? [];
            if (isset($h['cancellation_id']) ? !in_array($h['cancellation_id'], [(int) $c->getRawOriginal('id'), (int) $c->id], true)
                : (($h['do_not_renew'] ?? null) === false && array_key_exists('cancellation_id', $h))) { continue; }
            logger()->warning('Original adoption cancellation change refused.', ['domain_id' => $d->id, 'service_id' => $d->service_id]);
            throw \Illuminate\Validation\ValidationException::withMessages(['reason' => 'This cancellation stopped renewal when the domain was imported, so it has to stay.']);
        }
    }
    private static function values(array $attrs,string $column): array
    {
        $values=[];foreach($attrs as$key=>$value){$parts=explode('.',explode('->',$key,2)[0]);if(strtolower(end($parts))===$column){$values[]=(string)$value;}}
        return $values;
    }
    private static function refuse(string $message,int $serviceId,string $kind): never
    { logger()->warning('Managed domain unsafe lifecycle write refused.',['service_id'=>$serviceId,'kind'=>$kind,'reason'=>$message]);throw \Illuminate\Validation\ValidationException::withMessages(['reason'=>$message,'status'=>$message,'data.reason'=>$message,'data.status'=>$message]); }
}
