<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Money\Native;

use Paymenter\Extensions\Servers\Domains\Support\AccountPageReads;
use Paymenter\Extensions\Servers\Domains\Support\FreshTransaction;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\{NativeCancellation, NativeUserDeletion};

use App\Models\{AdjustmentNote, ConfigOptionProduct, Invoice, InvoiceItem, InvoiceTransaction, Order, Plan, Product, ProductUpgrade, Property, Service, ServiceCancellation, Setting, TaxRate, User};
use Illuminate\Database\Eloquent\{Builder, Model, ModelNotFoundException};
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};

/** Shared native prefix: owners, then invoices, then sorted orders and services. Payment rows are not in it: see transactions(). */
final class HoldingNativeLocks
{
    public const OPEN_LIMIT='This domain has reached the request limit. Check History for open requests to finish or cancel.';
    public static function take(int $ownerId, ?int $serviceId, ?int $staffId = null, bool $advisory = false,
        ?Domain $seed = null, ?int $expectedOrderId = null, bool $adoption = false, array $additionalServices = [], bool $completeInvoices = false, ?int $invoice = null,
        ?\Paymenter\Extensions\Servers\Domains\Holding\Adoption\AdoptionDraft $draft = null): array
    {
        if ($serviceId === null && (!$draft || !$adoption || $advisory)) { throw new \LogicException('Missing holding service.'); }
        if (!$advisory && DB::transactionLevel() !== 1) { throw new \LogicException('Holding locks require the outer transaction.'); }
        if ($invoice !== null && ($advisory || $adoption)) { throw new \LogicException('Invoice scope is only for locked money decisions.'); }
        // Customer first, then invoices, as native checkout (Cart locks the user before inserting its invoice).
        // Current locking reads also see invoices committed after an older native cron read view.
        // All owner invoices precede ALL services, matching InvoiceFunding, including mixed invoices.
        // A page needs what is open or concerns money, and the last auth code email for the wait after it.
        $email=$advisory?Operation::where('domain_id',$seed?->id)->where('action','auth_code_email')->selectRaw('MAX(id)'):null;
        $opIds=$advisory?Operation::where('domain_id',$seed?->id)->where(fn($q)=>$q->openOrFunded()->orWhereIn('id',$email))->limit(101)->pluck('id'):null;
        if($advisory&&$opIds->count()>100){throw new \DomainException(self::OPEN_LIMIT);}
        $invoiceIds=$advisory?Operation::whereIn('id',$opIds)->whereNotNull('invoice_id')->limit(100)->pluck('invoice_id'):null;
        $itemIds=$advisory?Operation::whereIn('id',$opIds)->limit(100)->pluck('invoice_item_id'):null;
        // Adoption and unpaid retirement must see even a foreign-owner invoice referencing this service. Discover keys before invoices.
        $related = $adoption && $serviceId !== null ? InvoiceItem::where('reference_type', (new Service)->getMorphClass())->where('reference_id', $serviceId)->pluck('invoice_id') : collect();
        $owner = !$advisory;
        $users = self::matching(User::class, 'id', array_filter([$ownerId, $staffId]), $advisory);
        if (!$advisory) { NativeUserDeletion::requireOwner($ownerId); }
        $user = $users->firstWhere('id', $ownerId) ?? throw new \DomainException('Missing owner.');
        $staff = $staffId === null ? null : $users->firstWhere('id', $staffId);
        if ($staff) { $staff->setRelation('role', $staff->role()->when($owner,fn($q)=>$q->lockForUpdate())->first()); }
        $user->setRelation('properties', self::rows($user->properties()->getQuery(), $advisory));
        $credit = self::rows($user->credits()->getQuery(), $advisory)->firstWhere('currency_code', 'USD');
        // Invoice scope locks one invoice by key; an invoice that moved to another owner ends the attempt.
        $invoices = match (true) {
            $advisory => self::rows(Invoice::where(fn ($q) => $q->where('user_id', $user->id)->when($adoption, fn ($q) => $q->orWhereIn('id', $related)))->whereIn('id', $invoiceIds->merge($related)), true),
            $invoice !== null => self::each(Invoice::class, 'id', [$invoice]),
            default => self::each(Invoice::class, 'id', self::owned((int) $user->id, $related)),
        };
        $ids = $invoices->pluck('id');
        if ($invoice !== null && (int) $invoices->first()?->user_id !== (int) $user->id) { throw new MoneyScopeChanged('The scoped invoice changed owner.'); }
        $references = fn (Builder $q) => $q->where('reference_type', (new Service)->getMorphClass())->where('reference_id', $serviceId);
        if ($advisory) {
            $items = self::rows(InvoiceItem::where(fn ($q) => $q->whereIn('invoice_id', $ids)->when($adoption, fn ($q) => $q->orWhere($references)))
                ->when(!$completeInvoices, fn ($q) => $q->where(fn ($q) => $q->whereIn('id', $itemIds)->when($adoption, fn ($q) => $q->orWhere($references)))), true);
        } else {
            $itemIds = self::each(InvoiceItem::class, 'invoice_id', $ids, ['id'])->pluck('id');
            if ($adoption && $serviceId !== null) { $itemIds = $itemIds->merge(self::keys($references(InvoiceItem::query()))); }
            $items = self::each(InvoiceItem::class, 'id', $itemIds);
        }
        $notes = $ids->isEmpty() ? collect() : self::matching(AdjustmentNote::class, 'invoice_id', $ids, $advisory)->groupBy('invoice_id');
        foreach ($invoices as $bill) { $bill->setRelation('adjustmentNotes',$notes->get($bill->id,collect())); }
        // A current item read must cover discovery, even if an older read view hid a foreign invoice.
        // Missing invoice locks abort here, before any order/service/ledger locks; never acquire them late.
        if ($adoption && $items->pluck('invoice_id')->diff($ids)->isNotEmpty()) { throw new \DomainException('Adoption invoice coverage changed. Verify again.'); }
        $serviceId ??= $draft->insert($staff);
        $checkout = self::checkout($items, [$serviceId, ...$additionalServices], $advisory, $expectedOrderId === null ? [] : [$expectedOrderId]);
        $orders = $checkout->orders; $services = $checkout->services;
        $products = $checkout->products; $plans = $checkout->plans; $cancel = $checkout->cancellations;
        $service = $services->firstWhere('id', $serviceId) ?? throw new \DomainException('Missing holding service.');
        $product = $products->firstWhere('id', $service->product_id); $plan = $plans->firstWhere('id', $service->plan_id);
        $configs = self::rows($service->configs()->getQuery(), $advisory);
        $related = Property::where('model_type', $service->getMorphClass());
        $relatedProperties = $advisory ? $related->whereIn('model_id', $additionalServices)->orderBy('id')->get()
            : collect($additionalServices)->flatMap(fn ($id) => self::rows((clone $related)->where('model_id', $id)));
        $properties = self::rows($service->properties()->getQuery(), $advisory);
        if (!$product || !$plan) { throw new \DomainException('Missing holding route.'); }
        $markers = self::settings($product, $advisory);
        $upgrades = $advisory ? ProductUpgrade::where('product_id', $product->id)->orWhere('upgrade_id', $product->id)->get()
            : self::rows(ProductUpgrade::where('product_id', $product->id))->merge(self::rows(ProductUpgrade::where('upgrade_id', $product->id)));
        $links = self::rows(ConfigOptionProduct::where('product_id', $product->id), $advisory);
        $tax = self::tax($user, $advisory);
        return compact('user', 'staff', 'credit', 'invoices', 'items', 'orders', 'services', 'products', 'plans', 'service', 'product', 'plan', 'cancel', 'configs', 'properties', 'markers', 'upgrades', 'links', 'tax', 'opIds', 'relatedProperties');
    }

    /** Who looks at a page, read as take() reads its advisory staff: the user and their role. */
    public static function viewer(?int $id): ?User
    {
        $staff = $id === null ? null : User::find($id);
        $staff?->setRelation('role', $staff->role()->first());
        return $staff;
    }

    /** A receipt starts at the invoice and never adds an owner lock behind it. */
    public static function receipt(int $invoiceId): ReceiptLocks
    {
        $invoice = self::each(Invoice::class, 'id', [$invoiceId])->first()
            ?? throw (new ModelNotFoundException)->setModel(Invoice::class, [$invoiceId]);
        $items = self::matching(InvoiceItem::class, 'invoice_id', [$invoiceId]);
        $invoice->setRelation('adjustmentNotes', self::matching(AdjustmentNote::class, 'invoice_id', [$invoiceId]));
        return new ReceiptLocks($invoice, $items, self::checkout($items));
    }

    /** The rows of one parent, by key. A lock takes them as matching() does, so the filter must be the front of an index.
     * $as gives the locked rows more columns than the filter's own query. */
    public static function rows(Builder $query, bool $advisory = false, ?Builder $as = null): Collection
    {
        if ($advisory) { return $query->orderBy('id')->get(); }
        return self::each($as ?? $query->getModel()::class, $query->getModel()->getKeyName(), self::keys($query));
    }

    /** Locks a filter's index entries. Whole rows in key order would be read from the table when one parent has many. */
    private static function keys(Builder $query): \Illuminate\Support\Collection
    {
        return (clone $query)->lockForUpdate()->pluck($query->getModel()->getKeyName());
    }

    /** All settings of a product or server the caller holds locked. Core has no index by owner, so a locking read waits on
     * everyone's settings. A FreshTransaction finds the keys plainly; an older read view needs the locking read. */
    public static function settings(Model $owner, bool $advisory = false): Collection
    {
        $query = $owner->settings()->getQuery();
        if (!$advisory && FreshTransaction::active()) { return self::matching(Setting::class, 'id', $query->pluck('id')); }
        return $query->orderBy('id')->when(!$advisory, fn ($q) => $q->lockForUpdate())->get();
    }

    /** The rows whose column has one of these values, by key. A lock finds their keys first, then takes the rows by key. */
    public static function matching(string $model, string $column, iterable $values, bool $advisory = false): Collection
    {
        $key = (new $model)->getKeyName();
        if ($advisory) { return $model::whereIn($column, $values)->orderBy($key)->get(); }
        return self::each($model, $key, $column === $key ? $values : self::each($model, $column, $values, [$key])->pluck($key));
    }

    /** Locks the rows with these values and no others: one index lookup per value, fifty to a statement. Given a list or an
     * OR, the database may read the whole table instead, and a locking read waits on every row it reads, whoever owns it.
     * Ask for the key alone unless the column is the key: whole rows by another index can turn into a table read as well. */
    private static function each(string|Builder $model, string $column, iterable $values, array $columns = []): Collection
    {
        $base = is_string($model) ? $model::query() : $model;
        $rows = $base->getModel()->newCollection();
        foreach (collect($values)->filter()->map(fn ($value) => (int) $value)->unique()->sort()->chunk(50) as $some) {
            $lookups = $some->map(fn (int $value) => (clone $base)->when($columns, fn ($q) => $q->select($columns))->where($column, $value)->lockForUpdate());
            $rows = $rows->concat($lookups->reduce(fn (?Builder $all, Builder $one) => $all?->unionAll($one) ?? $one)->get());
        }
        return $rows->sortBy($base->getModel()->getKeyName())->values();
    }

    /** The ids of this customer's invoices and the related ones, locked. The caller holds the customer, so none can be added. */
    private static function owned(int $userId, Collection $related): Collection
    {
        // Another owner's invoice can have a lower id than ours. Lock them together by rising id; this first read may be old.
        if ($related->isNotEmpty()) { self::each(Invoice::class, 'id', Invoice::where('user_id', $userId)->pluck('id')->merge($related), ['id']); }
        return Invoice::where('user_id', $userId)->orderBy('id')->lockForUpdate()->pluck('id')->merge($related);
    }

    /** Invoice and item locks are already held. The native receipt never takes owner or credit locks here. */
    public static function checkout(Collection $items, array $additionalServices = [], bool $advisory = false, array $expectedOrderIds = []): CheckoutLocks
    {
        $serviceIds = $items->where('reference_type', (new Service)->getMorphClass())->pluck('reference_id')->merge($additionalServices)->unique()->all();
        [$orders, $services] = self::lockServices($serviceIds, $advisory, $expectedOrderIds);
        $products = self::matching(Product::class, 'id', $services->pluck('product_id'), $advisory);
        $plans = self::matching(Plan::class, 'id', $services->pluck('plan_id'), $advisory);
        $cancel = self::matching(ServiceCancellation::class, 'service_id', $serviceIds, $advisory);
        return new CheckoutLocks($orders, $services, $products, $plans, NativeCancellation::withIntents($cancel, $serviceIds, $advisory));
    }

    /** Payment rows of invoices the caller already holds locked. Core inserts or settles a payment only under that
     * invoice's row lock, so a current read needs no lock on invoice_transactions. A FreshTransaction reads them plainly
     * (READ COMMITTED). A caller that joins a core transaction, such as the cron's single run, has a read view that can
     * predate the invoice lock; only a locking read is current there, so it keeps one, taken last. Receipts never get here. */
    public static function transactions($invoiceIds, bool $advisory = false): \Illuminate\Support\Collection
    {
        $current = $advisory || FreshTransaction::active();
        if (!$current) { return self::matching(InvoiceTransaction::class, 'invoice_id', $invoiceIds); }
        $rows = InvoiceTransaction::whereIn('invoice_id', $invoiceIds)->when($advisory,fn($q)=>$q->limit(101))->orderBy('id')->get();
        if ($advisory && $rows->count() > 100) { throw new \DomainException('Advisory payment history requires staff review.'); }
        return $rows;
    }

    /** Native Settings::tax selection, using current locked rows rather than a cached read view. A page asks once per customer. */
    public static function tax(\App\Models\User $user, bool $advisory = true): TaxRate|int
    {
        $read = static function () use ($user, $advisory): TaxRate|int {
            $country = $user->properties->where('key', 'country')->value('value');
            if ($country) { $country = array_search($country, config('app.countries')) ?: $country; }
            if ($advisory) { return TaxRate::whereIn('country', [$country, 'all'])->orderByRaw('country = ? desc', [$country])->orderBy('id')->first() ?? 0; }
            $rate = static fn (string $for) => TaxRate::where('country', $for)->lockForUpdate()->first();
            return ($country ? $rate($country) : null) ?? $rate('all') ?? 0;
        };
        return $advisory ? AccountPageReads::get(__METHOD__, (int) $user->id, $read) : $read();
    }

    /** Shared current-read prefix for mixed invoices. Never acquire an order after a service. */
    public static function lockServices(array $serviceIds, bool $advisory = false, array $expectedOrderIds = []): array
    {
        if (!$advisory && DB::transactionLevel() !== 1) { throw new \LogicException('Identity locks join the outer transaction.'); }
        $orderIds = Service::whereKey($serviceIds)->pluck('order_id')->merge($expectedOrderIds)->filter()->unique();
        $orders = self::matching(Order::class, 'id', $orderIds, $advisory);
        $services = self::matching(Service::class, 'id', $serviceIds, $advisory);
        foreach ($services as $service) {
            if ($service->order_id !== null && !$orders->contains('id', $service->order_id)) {
                throw new \DomainException('Holding native order changed.');
            }
        }
        return [$orders, $services];
    }
}
