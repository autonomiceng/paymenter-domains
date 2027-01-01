<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal\Cycle;

use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationClaims, Operations};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Money\Allocations\RenewalFunding;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Accounts;
use Paymenter\Extensions\Servers\Domains\Support\{FreshTransaction, UnexpectedError};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationEvent;
use App\Models\{BillingAgreement, Gateway, Invoice, InvoiceItem, InvoiceTransaction, Service, ServiceCancellation};
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock, RenewalAuthority};
use Paymenter\Extensions\Servers\Domains\Money\StripeGateway;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalRetries;
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain, Operation, Tld};
use Paymenter\Extensions\Servers\Domains\Holding\Identity\{HoldingLocks, NativeCancellation};
use Paymenter\Extensions\Servers\Domains\Holding\Identity\{HoldingIdentitySource, HoldingNativeIdentity};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;

/** Public retained renewal authority; the gateway owns all attempts and results. */
final readonly class AutoPayAuthorization implements RenewalAuthority
{
    public function __construct(private Clock $clock) {}

    /** New debt only, under the issuing transaction's owner locks, after native credit. */
    public function issued(Operation $op, Invoice $invoice, array $l, bool $scheduled): void
    {
        if (array_key_exists('renewal_auto_pay', $op->policy)) { throw new \LogicException('Renewal collection permission is frozen.'); }
        $permission = $scheduled ? $this->permission($op,$invoice,$l,true,issuing:true) : null;
        Operations::apply($op, OperationEvent::Note, ['policy'=>[...$op->policy,'renewal_auto_pay'=>$permission]]);
        if ($permission !== null) {
            DB::afterCommit(function () use ($op): void {
                try { $this->start($op->fresh()); }
                catch (\Throwable $error) { UnexpectedError::log($error, 'renewal Auto Pay start', (int) $op->id); }
            });
        }
    }

    /** Starts the first charge. Minute work repeats this until collection closes, in case a start was lost: the gateway asks for
     * permission each time and ignores an invoice it already started. */
    public function start(Operation $op): void
    {
        if ($op->action !== 'renew' || $op->state !== 'waiting' || !($permission = $op->policy['renewal_auto_pay'] ?? null)
            || $this->cutoff($op) <= $this->clock->now()) { return; }
        $gateway = Gateway::find($permission['gateway_id']);
        if ($gateway?->enabled) { StripeGateway::checked($gateway)->dispatch(Invoice::findOrFail($op->invoice_id)); }
    }
    private function cutoff(Operation $op): \DateTimeImmutable
    {
        $until = $op->policy['renewal_auto_pay']['stop_at'] ?? null;
        return $until === null
            ? new \DateTimeImmutable($op->policy['calendar']['due'].'T00:00:00', $this->clock->now()->getTimezone())
            : new \DateTimeImmutable('@'.$until);
    }

    /** Current retained authority, outside payment locks. Recheck with renewalAutoPayStillAllowed before confirmation.
     * @return array{service_id:int,agreement_id:int,operation_id:int,operation_key:string,generation:int,cutoff:int,timing?:array{first_at:int,day:string,zone:string}}|null
     */
    public function renewalAutoPayContext(int $invoiceId): ?array
    {
        OperationClaims::outside();
        try{
            $ops=Operation::where('invoice_id',$invoiceId)->get();
            if($ops->count()!==1){return null;}
            $seed=$ops->first()->domain()->firstOrFail();
            return FreshTransaction::run(function()use($seed,$invoiceId):?array{
                $l=HoldingLocks::take($seed);$op=$l['operations']->firstWhere('invoice_id',$invoiceId);
                return $op ? $this->context($op,$l,true) : null;
            });
        }catch(\DomainException){return null;}
    }

    /** Plain-read final check for gateways already holding payment locks. False is an answer; an error is thrown, and grants no debit. */
    public function renewalAutoPayStillAllowed(int $invoiceId, array $expected): bool
    { return ($current=$this->current($invoiceId))!==null && $current===$expected; }

    /** Whether Auto Pay covers an issued invoice, for the pages: the final check's answer, then the gateway's, which knows its retries. Null when either can't be read, which is not a "no".
     * paused: Auto Pay may collect this invoice, but the gateway takes no payments now. Never said of an invoice it may not collect. It promises no
     * retry: during a pause the gateway's "no" can also mean that its retries have ended.
     * @return array{covers:?bool,paused:bool} */
    public function answer(int $invoiceId): array
    {
        try {
            return DB::transaction(function()use($invoiceId):array{
                if($this->current($invoiceId)===null){return ['covers'=>false,'paused'=>false];}
                $covers=StripeGateway::covers(Invoice::findOrFail($invoiceId));
                return ['covers'=>$covers,'paused'=>$covers===false&&rescue(StripeGateway::paused(...))===true];
            });
        } catch(\Exception $error) { UnexpectedError::log($error,'renewal Auto Pay answer',$invoiceId);return ['covers'=>null,'paused'=>false]; }
    }

    /** The whole check with plain reads: no locks and no writes. */
    private function current(int $invoiceId): ?array
    {
        try {
            $op=Operation::where('invoice_id',$invoiceId)->sole();
            if(!self::granted($op)){return null;}
            $domain=$op->domain()->firstOrFail();$service=Service::findOrFail($domain->service_id);
            $server=$service->product->server;$account=Account::where('server_id',$domain->server_id)->firstOrFail();
            $cancel=NativeCancellation::withIntents(ServiceCancellation::where('service_id',$service->id)->get(),[(int)$service->id],true);
            $operations=Operation::where('domain_id',$domain->id)->orderBy('id')->get();
            $invoices=Invoice::whereIn('id',$operations->pluck('invoice_id'))->get();
            $items=InvoiceItem::whereIn('invoice_id',$invoices->pluck('id'))->get();
            $transactions=InvoiceTransaction::whereIn('invoice_id',$invoices->pluck('id'))->get();
            $tld=Tld::where(['server_id'=>$domain->server_id,'tld'=>$domain->tld])->firstOrFail();
            $native=['user'=>$service->user,'service'=>$service,'product'=>$service->product,'plan'=>$service->plan,
                'orders'=>collect([$service->order]),'properties'=>$service->properties()->get(),'markers'=>$service->product->settings()->get(),
                'configs'=>$service->configs()->get(),'upgrades'=>DB::table('product_upgrades')->where('product_id',$service->product_id)->orWhere('upgrade_id',$service->product_id)->get(),
                'links'=>DB::table('config_option_products')->where('product_id',$service->product_id)->get()];
            if($domain->adoptionPending()||!$domain->billing_managed||$domain->reservation_name!==$domain->domain
                ||$account->account_fingerprint!==$domain->account_fingerprint||$account->registrar_key!==$domain->registrar_key){return null;}
            $identity_source=HoldingIdentitySource::resolve($domain,HoldingNativeIdentity::capture($domain,$native,$tld),$account,$cancel);
            return $this->context($op,compact('domain','service','server','account','cancel','operations','invoices','items','transactions','identity_source'),false);
        } catch(\DomainException|ModelNotFoundException) { return null; }
    }

    /** The renewal's own part of the check, before its ledger is read: a customer's own invoice never had permission. */
    private static function granted(Operation $op): bool
    { return isset($op->policy['renewal_auto_pay'])&&$op->action==='renew'&&in_array($op->state,OperationEvent::CLAIMABLE,true)&&RenewalCycles::registrarVirgin($op); }

    private function context(Operation $op,array $l,bool $lock): ?array
    {
        if(!self::granted($op)||Accounts::holdsRenewalInvoices(AccountBindings::binding($l['account']))
            ||($l['domain']->renewal_policy['automatic_spend_paused']??false)||!ObservationRecords::readable($l['domain'])){return null;}
        app(AccountBindings::class)->requireProcessingLocked($l['server'],$l['account'],!$lock);
        RenewalFunding::requireAuthority($op,$l);
        $invoice=DomainBilling::existingInvoice($op,$l);
        RenewalFunding::requireIssuedDebt($invoice,$l['items']->firstWhere('id',$op->invoice_item_id),$l);
        $permission=$this->permission($op,$invoice,$l,$lock);
        $cutoff=$this->cutoff($op);
        $saved=$op->policy['renewal_auto_pay'];
        $timing=$saved['timing']??null;
        unset($saved['timing'],$saved['stop_at']);
        if($permission===null||$permission!==$saved||$cutoff<=$this->clock->now()){return null;}
        if($timing && RenewalRetries::autoPayUntil(RenewalRetries::sendUntil($op,$l['domain'])) <= $this->clock->now()){return null;}
        return ['service_id'=>(int)$op->service_id,'agreement_id'=>$permission['agreement_id'],'operation_id'=>(int)$op->id,
            'operation_key'=>$op->operation_key,'generation'=>$op->authority_generation,'cutoff'=>$cutoff->getTimestamp()]
            + ($timing ? ['timing'=>$timing] : []);
    }

    /** The writer or context has already proved the obligation's identity and authority. An error is not a "no": it is thrown,
     * so a new invoice rolls back and the next minute issues it with the right answer. */
    private function permission(Operation $op, Invoice $invoice, array $l, bool $lock, bool $issuing=false): ?array
    {
        $s = $l['service']; $d = $l['domain'];
        if (isset($op->policy['renewal']['late']) || RenewalOwnership::blocked($d)
            || $invoice->currency_code !== 'USD' || $s->currency_code !== 'USD' || $s->subscription_id || RenewalStop::stopped($l)
            || $invoice->status !== Invoice::STATUS_PENDING || PricingRule::minor($invoice->remaining) <= 0
            || !$s->billing_agreement_id) { return null; }
        $agreement = BillingAgreement::whereKey($s->billing_agreement_id)->when($lock,fn($q)=>$q->lockForUpdate())->first();
        if (!$agreement || (int)$agreement->user_id !== (int)$s->user_id) { return null; }
        $gateway = Gateway::whereKey($agreement->gateway_id)->when($lock,fn($q)=>$q->lockForUpdate())->first();
        if (!StripeGateway::known($gateway) || !$gateway->enabled) { return null; }
        try {
            $stripe = StripeGateway::checked($gateway);
            $permission = ['agreement_id'=>(int)$agreement->id,'gateway_id'=>(int)$gateway->id,
                'generation'=>$stripe->generation($s->user)];
            $schedule = $issuing ? self::schedule($stripe, $invoice, $d, $op->registrar_key) : [];
            return $schedule === null ? null : $permission + $schedule;
        } catch (\DomainException) { return null; }
    }

    /** Ordinary scheduled renewals only. Empty for collection at issue, null if the first try misses the cutoff. */
    public static function schedule(StripeGateway $stripe, Invoice $invoice, Domain $domain, string $registrar): ?array
    {
        if (!$timing = $stripe->timing($invoice)) { return []; }
        $stop = RenewalRetries::autoPayUntil(RenewalRetries::ordinaryUntil($domain, $registrar))->getTimestamp();
        return $stop <= $timing['first_at'] ? null : ['timing'=>$timing, 'stop_at'=>$stop];
    }
}
