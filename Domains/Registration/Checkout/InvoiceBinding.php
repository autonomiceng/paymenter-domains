<?php
// Adapted from Enom 444f31c Services/CartOrdering.php; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registration\Checkout;

use App\Models\{Invoice, InvoiceItem, Order, Product, Service};
use Illuminate\Support\Facades\{DB, Event};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\HookRegistration;
use Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactValidation;
use Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryInvoices;
use Paymenter\Extensions\Servers\Domains\Money\Native\{HoldingNativeLocks, InvoiceDescription};
use Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\NewDomainDns;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Offers;
use Paymenter\Extensions\Servers\Domains\Storefront\Checkout\{CartAdmission, OrderContact};
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Holding\Customer\NameHosting;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\Operations;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\{DomainReservations, NativeIdentity};
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{NativeCatalogue, PriceSnapshot, PricingRule, RetailLine};
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeDomainGuard;

/** Synchronous native hooks. No jobs, provider calls or spending grants. */
final class InvoiceBinding
{
    public const CHECKOUT_CHANGED='Frozen checkout identity changed.';
    public const BINDING_CHANGED='Frozen domain invoice binding changed.';
    private \WeakMap $creating;
    private array $prepared = [];
    private array $services = [];
    private array $nativeServices = [];
    public function __construct(private readonly CartAdmission $admission, private readonly NativeCatalogue $native,
        private readonly Clock $clock) { $this->creating = new \WeakMap; }

    public function boot(): void
    {
        if(!HookRegistration::claim(Event::getFacadeRoot(),self::class)){return;}
        Event::listen(\App\Events\Order\Creating::class, fn ($e) => $this->prepare($e->order));
        Service::creating(function (Service $service): void {
            if (!$this->native->mapping($service->product, $service->plan)) { return; }
            $this->admitIdentity($service);
        });
        Event::listen(\App\Events\Service\Created::class, function ($e): void {
            if (isset($this->creating[$e->service])) {
                $this->services[$e->service->id] = $this->creating[$e->service]; $this->nativeServices[$e->service->id]=$e->service; unset($this->creating[$e->service]);
            }
        });
        $finalizing=[];
        Service::saving(function(Service $service)use(&$finalizing):void {
            $line=$this->services[$service->id]??null;
            if(!$line||!$line['complimentary']||isset($finalizing[$service->id])){return;}
            // Native free checkout saves Active after its property savepoints have closed.
            // Bind inside the original outer transaction, using the same service object.
            $finalizing[$service->id]=true;$status=$service->status;$service->setRawAttributes($service->getRawOriginal(),true);
            try{
                $item=ComplimentaryInvoices::create((int)$service->user_id,$line['name'].' '.$line['selection']->action.', '.$line['selection']->term.' year',(int)$service->id);
                ComplimentaryInvoices::paid($item->invoice);
                if($line['selection']->action==='transfer'){(new TransferInputs($this->clock,new Refunds($this->clock)))->complimentaryIssued(Operation::where('invoice_item_id',$item->id)->sole());}
            }finally{$service->status=$status;unset($finalizing[$service->id]);}
        });
        Event::listen(\App\Events\InvoiceItem\Creating::class, function ($e): void {
            $line = $e->invoiceItem->reference_type === (new Service)->getMorphClass() ? ($this->services[$e->invoiceItem->reference_id] ?? null) : null;
            if ($line) {
                $e->invoiceItem->description = InvoiceDescription::acquisition($line['name'],
                    $line['selection']->action, $line['selection']->term, $this->clock->now());
            }
        });
        Event::listen(\App\Events\InvoiceItem\Created::class, fn ($e) => $this->bind($e->invoiceItem));
        foreach ([\Illuminate\Database\Events\TransactionCommitted::class, \Illuminate\Database\Events\TransactionRolledBack::class] as $event) {
            Event::listen($event, function ($e): void {
                if ($e->connection === DB::connection() && $e->connection->transactionLevel() === 0) {
                    $this->prepared = $this->services = $this->nativeServices = []; $this->creating = new \WeakMap;
                    OrderContact::clear();
                }
            });
        }
    }

    /** The route guard and checkout hook share one exact-object admission, never a caller flag. */
    public function admitIdentity(Service $service): void
    {
        if (isset($this->creating[$service])) { return; }
        if (!$service->product || !$service->plan || !$this->native->mapping($service->product, $service->plan)) { NativeIdentity::refuse(); }
        $line = $this->admission->take($service);
        $annual = $this->prepared[$line['item_id']] ?? throw new \DomainException('Domain renewal projection was not admitted.');
        $this->creating[$service] = [...$line, ...$annual];
    }

    /** Only the admitted checkout line may initially persist its canonical service property. */
    public function identityProperty(\App\Models\Property $property): bool
    {
        $line=$this->services[$property->model_id]??null;
        return DB::transactionLevel()>=1&&$line!==null&&$property->model_type===(new Service)->getMorphClass()
            &&$property->key==='domain'&&$property->value===$line['name']&&empty($property->custom_property_id)
            &&!\App\Models\Property::where('model_type',$property->model_type)->where('model_id',$property->model_id)->where('key','domain')->exists();
    }

    private function prepare(Order $order): void
    {
        $lines = $this->admission->batch($order); if (!$lines) { return; }
        // All price/annual projections precede every domain lock, for the ENTIRE batch.
        foreach ($lines as $line) {
            $s = $line['snapshot'];
            $tld = $line['contact_tld'];
            try {
                $setup = OrderContact::capture($order->user, $tld, $s->action, $line['item_id']);
                $firstContact ??= $setup['contacts']['registrant'];
            }
            catch (ContactValidation $error) { throw new \App\Exceptions\DisplayException('Check your domain contact details before payment: '.implode(', ', $error->labels()).'.'); }
            $renew = $line['renewal_snapshot'];
            $product = Product::findOrFail($line['product_id']); $annual = $this->native->annualPlan($product);
            $price = new \App\Classes\Price(['price' => $renew->retail, 'currency' => $order->currency],
                apply_exclusive_tax: true, tax: \App\Classes\Settings::tax($order->user));
            $defaults=NewDomainDns::capture($s->action,$tld,$line['hosting']||NameHosting::active((int)$order->user_id,$line['name']));
            try{if($defaults){Offers::purchaseNameservers($s->registrar,$defaults['nameservers'],$line['name']);}}
            catch(\InvalidArgumentException){throw new \App\Exceptions\DisplayException('The default nameservers cannot be used for '.$line['name'].'. Ask support to choose nameservers outside this domain before payment.');}
            $this->prepared[$line['item_id']] = ['annual_plan_id' => $annual->id, 'annual_price' => RetailLine::decimal($price->price), 'renewal' => self::price($renew), 'default_dns'=>$defaults];
        }
        // Reentrant reservation checks may lock these rows later; never first acquire another
        // domain after operations for an earlier cart line. Global unique name arbitrates absence.
        OrderContact::saveRequested($order->user, $firstContact);
        $domains = Domain::whereIn('reservation_name', array_column($lines, 'name'))->orderBy('id')->lockForUpdate()->get();
        HoldingNativeLocks::matching(Operation::class, 'domain_id', $domains->pluck('id'));
    }

    public function bind(InvoiceItem $item): void
    {
        $item = $item->fresh() ?? throw new \DomainException('Invoice item must be persisted.');
        if ($item->reference_type !== (new Service)->getMorphClass()) { return; }
        $service = $this->nativeServices[$item->reference_id] ?? Service::findOrFail($item->reference_id);
        $existing = Operation::where('invoice_item_id', $item->id)->first();
        if ($existing) {
            // Repeated delivery is read-only. It never refreshes snapshots or reprojects a service.
            self::requireIdentity($existing, $existing->domain()->firstOrFail(), $service, $item->invoice()->firstOrFail(), $item->fresh()); return;
        }
        if (!$this->native->mapping($service->product, $service->plan)) { return; }
        $line = $this->services[$service->id] ?? throw new \DomainException('Domain invoice has no native admission.');
        $this->admission->recheck($line);
        $s = $line['snapshot']; $invoice = $item->invoice()->firstOrFail();
        if (DB::transactionLevel() !== 1 || $invoice->status !== Invoice::STATUS_PENDING || $invoice->currency_code !== 'USD'
            || $service->currency_code !== 'USD' || (int) $service->order_id !== $line['order_id']
            || (int) $service->user_id !== $line['admitted_user_id'] || (int) $invoice->user_id !== (int) $service->user_id || (int) $service->product_id !== (int) $line['product_id']
            || (int) $service->plan_id !== (int) $line['plan_id'] || (string) $service->quantity !== '1'
            || (string) $item->quantity !== '1' || RetailLine::decimal($item->price) !== $line['retail']['total']
            || $service->properties()->where('key', 'domain')->sole()->value !== $line['name']) {
            throw new \DomainException('Native domain invoice changed after admission.');
        }
        // Retain the finalized native line tax after coupons, using the invoice's own tax basis.
        $retail=$line['retail'];
        $finalPrice=new \App\Classes\Price(['price'=>$item->price,'currency'=>$invoice->currency,'tax'=>$invoice->tax]);
        $retail['tax']=RetailLine::decimal($finalPrice->total_tax);
        $retail['net']=PricingRule::decimal(PricingRule::units($retail['total'],2)-PricingRule::units($retail['tax'],2));
        $checkout = [...$retail, 'name' => $line['name'], 'user_id' => (int) $service->user_id, 'order_id' => (int) $service->order_id,
            'service_id' => (int) $service->id, 'product_id' => (int) $line['product_id'], 'plan_id' => (int) $line['plan_id'],
            'annual_plan_id' => (int) $line['annual_plan_id'], 'annual_price' => $line['annual_price'],
            'invoice_id' => (int) $invoice->id, 'invoice_item_id' => (int) $item->id, 'term' => $s->term, 'action' => $s->action, 'currency' => 'USD',
            'catalogue' => get_object_vars($line['selection'])];
        $privacy = \Paymenter\Extensions\Servers\Domains\Staff\Settings\SiteRules::included($s->registrar, $s->tld);
        $domain = DomainReservations::reserve(['service_id' => $service->id, 'user_id' => $service->user_id,
            'domain' => $line['name'], 'server_id' => $s->serverId, 'registrar_key' => $s->registrar,
            'account_fingerprint' => $s->fingerprint, 'authority_generation' => 1, 'status' => $s->action === 'register' ? 'registration_pending' : 'transfer_pending',
            'snapshot' => ['checkout' => $checkout], 'renewal_policy' => [...$line['renewal'], 'privacy'=>$privacy], 'price_mode'=>$line['complimentary']?'complimentary':'standard'], [$s->tld]);
        $defaults=$line['default_dns'];
        $operation = Operations::issue(['domain_id' => $domain->id, 'service_id' => $service->id, 'server_id' => $s->serverId,
            'registrar_key' => $s->registrar, 'account_fingerprint' => $s->fingerprint, 'authority_generation' => 1,
            'invoice_id' => $invoice->id, 'invoice_item_id' => $item->id, 'operation_key' => 'invoice-item:'.$item->id,
            'action' => $s->action, 'term' => $s->term, 'funding_basis' => $line['complimentary']?'complimentary':'paid_invoice', 'state' => $line['complimentary']?'queued':'waiting',
            'policy' => [
                CheckoutEvidence::DIGEST => CheckoutEvidence::digest($domain, $checkout), 'price' => self::price($s),
                ...($line['complimentary']?['account_complimentary'=>$line['complimentary']]:[])],
            'cost' => ['estimated' => $s->wholesale, 'currency' => 'USD', 'unit' => 'term_total'], 'payload' => ['privacy'=>$privacy] + OrderContact::capture($service->user()->firstOrFail(), $line['contact_tld'], $s->action, $line['item_id']) + $defaults]);
        $service->forceFill(['plan_id' => $line['annual_plan_id'], 'price' => $line['annual_price'], 'label' => $line['name'], 'expires_at' => null]);
        NativeDomainGuard::initial($service, $domain);
        self::requireIdentity($operation, $domain, $service->fresh(), $invoice, $item);
        // Cart evidence and comparison prices are temporary.
        $service->properties()->whereIn('key', ['domains_check', CartAdmission::PRICE])->delete();
        unset($this->services[$service->id],$this->nativeServices[$service->id]);
    }

    /** Current native rows must match the frozen operation; no DTO alone grants authority. */
    public static function requireIdentity(Operation $op, Domain $domain, Service $service, Invoice $invoice, InvoiceItem $item, ?Product $product = null): void
    {
        if (isset($domain->snapshot['holding']) || $domain->provenance === 'adopted') {
            throw new \DomainException('Adoption does not authorize acquisition.');
        }
        $c = CheckoutEvidence::require($op, $domain);
        $product ??= $service->product()->firstOrFail();
        foreach (['user_id' => $service->user_id, 'order_id' => $service->order_id, 'service_id' => $service->id,
            'product_id' => $service->product_id, 'annual_plan_id' => $service->plan_id, 'invoice_id' => $invoice->id, 'invoice_item_id' => $item->id] as $key => $id) {
            if (!isset($c[$key]) || $c[$key] !== (int) $id) { throw new \DomainException(self::CHECKOUT_CHANGED); }
        }
        if ((int) $op->domain_id !== (int) $domain->id || (int) $op->service_id !== (int) $service->id || (int) $domain->service_id !== (int) $service->id
            || (int) $domain->user_id !== (int) $service->user_id || (int) $invoice->user_id !== (int) $service->user_id
            || (int) $op->invoice_id !== (int) $invoice->id || (int) $op->invoice_item_id !== (int) $item->id || (int) $item->invoice_id !== (int) $invoice->id
            || $item->reference_type !== $service->getMorphClass() || (int) $item->reference_id !== (int) $service->id
            || (string) $item->quantity !== '1' || (string) $service->quantity !== '1' || ($c['name'] ?? null) !== $domain->domain || ($domain->reservation_name !== $domain->domain && ($domain->reservation_name !== null || $op->safe_code !== UnpaidAcquisitionProof::CODE))
            || ($c['term'] ?? null) !== (int) $op->term || ($c['action'] ?? null) !== $op->action || ($c['currency'] ?? null) !== 'USD'
            || $service->currency_code !== 'USD' || $invoice->currency_code !== 'USD' || $op->authority_generation !== $domain->authority_generation || $domain->authority_generation < 1
            || $op->server_id !== $domain->server_id || $op->registrar_key !== $domain->registrar_key || $op->account_fingerprint !== $domain->account_fingerprint
            || (int) $product->id !== (int) $service->product_id || (int) $product->server_id !== (int) $domain->server_id || PricingRule::minor($c['total'] ?? null) !== PricingRule::minor($op->funding_basis === 'complimentary' ? '0.00' : $item->price)) {
            throw new \DomainException(self::BINDING_CHANGED);
        }
    }
    private static function price(PriceSnapshot $s): array
    {
        return [...get_object_vars($s), 'observedAt' => $s->observedAt->format(DATE_ATOM), 'freshUntil' => $s->freshUntil->format(DATE_ATOM)];
    }
}
