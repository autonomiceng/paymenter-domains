<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Identity;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SettingsInventory;
use Paymenter\Extensions\Servers\Domains\{Admin\Support\PricingEditorNotice, Staff\Access\Staff, Staff\Requests\RequestOffers, Staff\Requests\StaffOperationReview};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{HolderPricing, RetailLine};
use Paymenter\Extensions\Servers\Domains\Holding\Retention\DepartureProof;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\HookRegistration;
use Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney;
use Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryInvoices;
use Paymenter\Extensions\Servers\Domains\Staff\Access\StaffGrants;

use Paymenter\Extensions\Servers\Domains\Money\Native\InvoiceFunding;
use Paymenter\Extensions\Servers\Domains\Money\Native\InvoiceTotals;
use Paymenter\Extensions\Servers\Domains\Money\Native\MoneyLockContext;
use App\Models\{AdjustmentNote, Invoice, InvoiceItem, InvoiceTransaction, Order, Plan, Price, Product, Service, ServiceConfig, User};
use Paymenter\Extensions\Servers\Domains\Catalogue\Projection;
use Paymenter\Extensions\Servers\Domains\Money\{Allocations\AccountCredit, StripeGateway};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Money\Returns\{RefundCandidates, RefundPayment, RefundProof, Refunds};

/** Native adapters. Runtime boots them once, before checkout and binding. No financial/provider execution. */
final class NativeDomainGuard
{
    private static function paidCancelRefusal(Invoice $invoice): string
    {
        // A shared invoice cannot tell us which domain staff meant to cancel.
        $requests=Operation::where('invoice_id',$invoice->id)->limit(2)->get();
        $step=$requests->count()===1&&Staff::can()&&RequestOffers::relevant('refund',$requests->first())
            ?StaffGrants::step('Use Cancel and refund on the domain request.',Staff::VIEW,'admin.domains.manage',StaffOperationReview::permission('refund'),'admin.invoices.update')
            :StaffGrants::step('Review the domain request and its payments on the Domains page.',Staff::VIEW);
        return 'This invoice is paid. '.$step.' '.StaffGrants::step('Use a credit note for other charges.','admin.adjustment_notes.viewAny','admin.adjustment_notes.create');
    }

    /** Exact-object, synchronous grants; never exposed to native forms or persisted. */
    private static ?\WeakMap $projections = null;
    public function __construct(private readonly HolderPricing $pricing, private readonly Clock $clock) {}

    public function boot(): void
    {
        if(!HookRegistration::claim(Service::getEventDispatcher(),self::class)){return;} NativeExpiry::boot(); NativeUserDeletion::boot();
        Domain::updating(static function (Domain $d): void {
            if ($d->isDirty('price_mode') || (!$d->attachingAdoption() && $d->isDirty('billing_managed'))) { throw new \DomainException('Managed pricing authority requires a dedicated audited transition.'); }
        });
        // Native staff receipt/note actions need the same transaction as gateway settlement.
        foreach ([\Filament\Actions\CreateAction::class, \Filament\Actions\EditAction::class] as $action) {
            $action::configureUsing(static fn ($action) => $action->databaseTransaction(static fn () =>
                ($action->getLivewire() instanceof \App\Admin\Resources\InvoiceResource\RelationManagers\TransactionsRelationManager
                || $action->getLivewire() instanceof \App\Admin\Resources\InvoiceResource\RelationManagers\AdjustmentNotesRelationManager)
                && Operation::where('invoice_id',$action->getLivewire()->getOwnerRecord()->getKey())->exists()));
        }
        InvoiceTotals::boot();
        // Receipt return processing remains after commit.
        InvoiceTransaction::saved(static function(InvoiceTransaction $payment):void {
            $invoice=(int)$payment->invoice_id;
            if(!Operation::where('invoice_id',$invoice)->where(static fn($q)=>$q->where('action','renew')->orWhere('funding_basis','complimentary'))->exists()){return;}
            DB::afterCommit(static function()use($invoice):void {
                try{app(Refunds::class)->creditRenewalReceipts($invoice);}
                catch(\Throwable $e){\Illuminate\Support\Facades\Log::warning('Domains renewal receipt credit deferred to scheduler.',['invoice_id'=>$invoice,'exception_class'=>$e::class]);}
            });
        });
        InvoiceTransaction::creating(static function (InvoiceTransaction $payment): void {
            if (str_starts_with($payment->transaction_id??'','domains-credit:') && !AccountCredit::ownsTransfer($payment)) {
                throw new \DomainException('This transaction key belongs to a domain payment return. Return payment from the request instead.');
            }
        });
        foreach (['updating', 'deleting'] as $event) {
            InvoiceTransaction::$event(static function (InvoiceTransaction $payment) use ($event): void {
                if (str_starts_with($payment->getRawOriginal('transaction_id')??'','domains-credit:') || Operation::whereIn('invoice_id', [$payment->invoice_id, $payment->getRawOriginal('invoice_id')])->exists()) {
                    // Native gateways settle an existing processing row; signed financial fields stay fixed.
                    $dirty = array_diff(array_keys($payment->getDirty()), ['status', 'fee', 'updated_at', 'is_credit_transaction']);
                    // The staff form saves the gateway in a second write on the row it just created.
                    if ($event === 'updating' && $payment->wasRecentlyCreated && array_values($dirty) === ['gateway_id'] && $payment->getRawOriginal('gateway_id') === null) { return; }
                    if ($event === 'updating' && $dirty === [] && (int) $payment->is_credit_transaction === (int) $payment->getRawOriginal('is_credit_transaction')
                        && ($payment->status->value === $payment->getRawOriginal('status') || ($payment->getRawOriginal('status') !== 'succeeded'
                            && in_array($payment->status->value, ['processing', 'succeeded', 'failed'], true)))) { return; }
                    // Core refunds send before this write; the panel refuses the action before the send.
                    throw new \DomainException('This transaction is on an invoice with a domain request and cannot be changed or deleted here. Money may already have moved. Do not refund again. Ask billing to reconcile the invoice and payment history.');
                }
            });
        }
        Service::updating(fn (Service $s) => $this->saving($s));
        Service::deleting(static function (Service $s): void {
            if (Domain::whereIn('service_id', self::ids($s))->exists()) { NativeServiceRefusal::notify($s,'delete'); throw new \DomainException('Managed holding services are retained.'); }
        });
        Order::updating(static function (Order $order): void {
            if ($order->isDirty(['id', 'user_id']) && Domain::whereIn('service_id', Service::whereIn('order_id', self::ids($order))->select('id'))->exists()) {
                throw new \DomainException('Holding order ownership is permanent.');
            }
        });
        Order::deleting(static function (Order $order): void {
            if (Domain::whereIn('service_id', Service::whereIn('order_id', self::ids($order))->select('id'))->exists()) {
                throw new \DomainException('Managed holding orders are retained.');
            }
        });
        foreach (['saving', 'deleting'] as $event) {
            ServiceConfig::$event(static function (ServiceConfig $config): void {
                // Respect morph types so unrelated hosting upgrades with colliding IDs still work.
                $ids = [];
                foreach ([$config->getAttributes(), $config->getRawOriginal()] as $row) {
                    if (($row['configurable_type'] ?? null) === (new Service)->getMorphClass()) { $ids[] = $row['configurable_id'] ?? null; }
                    if (!isset($row['configurable_type'])) { $ids[] = $row['service_id'] ?? null; }
                }
                if (Domain::whereIn('service_id', array_filter($ids))->exists()) { throw new \DomainException('Managed domains cannot use native configs.'); }
            });
        }
        Product::updating(static function (Product $p): void {
            if ($p->isDirty(['id', 'server_id', 'slug', 'hidden', 'allow_quantity']) && Domain::whereIn('service_id', Service::whereIn('product_id', self::ids($p))->select('id'))->exists()) {
                NativeServiceRefusal::notifyProduct($p);
                throw new \DomainException('Holding product mapping is permanent.');
            }
        });
        Plan::updating(static function (Plan $p): void {
            if ($p->isDirty(['id', 'priceable_id', 'priceable_type', 'type', 'billing_period', 'billing_unit'])
                && Domain::whereIn('service_id', Service::whereIn('plan_id', self::ids($p))->select('id'))->exists()) { NativeServiceRefusal::notifyProduct($p); throw new \DomainException('Holding plan must remain annual.'); }
        });
        // Domains publishes its catalogue plan prices; a stock edit would sell at a price no publication set.
        foreach (['creating', 'updating', 'deleting'] as $event) {
            Price::$event(static function (Price $price): void {
                if (Projection::publishing($price) || !self::cataloguePrice($price)) { return; }
                $refusal = 'This price was not saved. '.PricingEditorNotice::priceStep();
                NativeServiceRefusal::notifyCataloguePrice($refusal);
                throw new \DomainException($refusal);
            });
        }
        Product::deleting(static function (Product $p): void {
            if (Domain::whereIn('service_id', Service::whereIn('product_id', self::ids($p))->select('id'))->exists()) { NativeServiceRefusal::notifyProduct($p, true); throw new \DomainException('Holding products are retained.'); }
        });
        Plan::deleting(static function (Plan $p): void {
            if (Domain::whereIn('service_id', Service::whereIn('plan_id', self::ids($p))->select('id'))->exists()) { NativeServiceRefusal::notifyProduct($p, true); throw new \DomainException('Holding annual plans are retained.'); }
        });
        InvoiceItem::creating(static function (InvoiceItem $item): void {
            if (Operation::where('invoice_id', $item->invoice_id)->where(fn($q)=>$q->where('action','renew')->orWhere('funding_basis','complimentary'))->exists()
                || ($item->reference_type === (new Service)->getMorphClass() && Domain::where('service_id', $item->reference_id)->exists())) {
                throw new \DomainException('Managed renewal items require the billing authority.');
            }
        });
        foreach (['updating', 'deleting'] as $event) {
            InvoiceItem::$event(static function (InvoiceItem $item): void {
                if (Operation::whereIn('invoice_item_id', self::ids($item))->exists()
                    || Operation::whereIn('invoice_id', [$item->invoice_id, $item->getRawOriginal('invoice_id')])->where(fn($q)=>$q->where('action','renew')->orWhere('funding_basis','complimentary'))->exists()) {
                    throw new \DomainException('Issued domain invoice items and renewal membership are immutable.');
                }
            });
        }
        Invoice::updating(static function (Invoice $invoice): ?bool {
            if($invoice->isDirty('status')&&Operation::whereIn('invoice_id',self::ids($invoice))->where('funding_basis','complimentary')->exists()){throw new \DomainException('Complimentary receipts stay paid.');}
            $managedStatus = $invoice->isDirty('status') && Operation::whereIn('invoice_id',self::ids($invoice))->exists();
            if ($managedStatus && self::fenceStatus($invoice) === false) { return false; }
            if ($invoice->isDirty(['id', 'user_id', 'currency_code', 'due_at']) && Operation::whereIn('invoice_id', self::ids($invoice))->exists()) {
                throw new \DomainException('Issued domain invoice routing and calendar are immutable.');
            }
            return null;
        });
        Invoice::saved(static function (Invoice $invoice): void {
            if ($invoice->wasChanged('status') && $invoice->status==='cancelled' && Operation::where('invoice_id',$invoice->id)->exists()) {
                InvoiceTotals::requireTotal(InvoiceTotals::lock($invoice));
            }
        });
        Invoice::deleting(static function (Invoice $invoice): void {
            if (Operation::whereIn('invoice_id', self::ids($invoice))->exists()) { throw new \DomainException('Issued domain invoices are retained.'); }
        });
    }

    private static function fenceStatus(Invoice $invoice): ?bool
    {
        $locked=InvoiceTotals::inTransaction();
        $current = Invoice::whereKey($invoice->getRawOriginal('id'))->useWritePdo()->when($locked,fn($q)=>$q->lockForUpdate())->firstOrFail();
        if ($current->status !== $invoice->getRawOriginal('status') || $current->status === 'cancelled'
            || ($current->status === 'paid' && $invoice->status !== 'cancelled')) {
            return self::refuseStatus($invoice,'Invoice status changed or is closed. Refresh and reconcile the invoice; issue a new invoice for new charges.',$current->status==='cancelled');
        }
        if (!$locked) {
            return self::refuseStatus($invoice,match (true) {
                $invoice->status !== 'cancelled' => 'Invoice status cannot be changed here. Record the payment or reconcile the invoice before retrying.',
                $current->status === 'paid' => self::paidCancelRefusal($current),
                default => 'Cancel invoice must save the status and credit note together. Use Cancel invoice on the invoice page.',
            });
        }
        if ($invoice->status==='cancelled') {
            InvoiceTotals::requireTotal(InvoiceTotals::lock($current));
            if ($current->status==='paid' && !InvoiceTotals::returningRenewal($current)) {
                return self::refuseStatus($invoice,self::paidCancelRefusal($current));
            }
            $invoice->setRelation('items',$current->items)->setRelation('adjustmentNotes',$current->adjustmentNotes);
            $invoice->properties()->updateOrCreate(['key'=>'domains_pre_cancel_note_id'],['value'=>(string)($current->adjustmentNotes->max('id')??0)]);
        }
        if ($invoice->status !== 'paid' || StripeGateway::paidGateBooted()) { return null; }
        if (($held=StripeGateway::paidOwnerRefusal($current))!==null) { return self::refuseStatus($invoice,$held); }
        if ($current->remaining > 0) { return self::refuseStatus($invoice,'Payments do not cover this invoice. Record the remaining payment or reconcile its payment history.'); }
        return null;
    }

    private static function refuseStatus(Invoice $invoice,string $message,bool $closed=false): false
    {
        if (($page=\Livewire\Livewire::current()) instanceof \App\Admin\Resources\InvoiceResource\Pages\EditInvoice || $page instanceof \App\Admin\Resources\InvoiceResource\Pages\ListInvoices || $page instanceof \App\Admin\Resources\InvoiceResource\Pages\ViewInvoice || $page instanceof \App\Admin\Resources\InvoiceResource\RelationManagers\TransactionsRelationManager || $page instanceof \App\Admin\Resources\InvoiceResource\RelationManagers\AdjustmentNotesRelationManager) {
            \Filament\Notifications\Notification::make()->title($closed?NativeServiceRefusal::CLOSED_INVOICE:'Change refused')->body($message)->danger()->send();
            throw (new \Filament\Support\Exceptions\Halt)->rollBackDatabaseTransaction();
        }
        if (!InvoiceTotals::inTransaction() || $invoice->status !== 'paid') { abort(409,$message); }
        // Stop the save, not the payment transaction. No Updated or Paid event runs for this veto.
        $id=(int)$invoice->getKey();$invoice->status=$invoice->getRawOriginal('status');
        DB::afterCommit(static function()use($id,$message):void {
            try{logger()->warning('Invoice status not changed. '.$message,['invoice_id'=>$id]);}catch(\Throwable){}
            try{\Paymenter\Extensions\Servers\Domains\Staff\Alerts\StaffAlert::send('Invoice not marked Paid',$message,'filament.admin.resources.invoices.view','admin.invoices.view',parameters:['record'=>$id]);}catch(\Throwable){}
        });
        return false;
    }

    /** A price, before or after the write, on a plan of a Domains catalogue product. */
    private static function cataloguePrice(Price $price): bool
    {
        $product = (new Product)->getMorphClass();
        return DB::table('plans')->whereIn('plans.id', array_filter([$price->plan_id, $price->getRawOriginal('plan_id')]))
            ->where('plans.priceable_type', $product)
            ->join('settings', static fn ($j) => $j->on('settings.settingable_id', '=', 'plans.priceable_id')
                ->where('settings.settingable_type', $product)->where('settings.key', SettingsInventory::CATALOGUE))->exists();
    }

    /** Eloquent deletion targets the original primary key even if the in-memory key was changed. */
    private static function ids(\Illuminate\Database\Eloquent\Model $model): array
    {
        return array_values(array_unique(array_filter([$model->getKey(), $model->getRawOriginal($model->getKeyName())])));
    }

    private function saving(Service $service): void
    {
        if (self::identityProjection($service)) { return; }
        $domain = Domain::whereIn('service_id', self::ids($service))->first(); if (!$domain) { return; }
        self::assertSave($service, $domain, $this->clock->now(), $this->pricing);
    }

    /** Native lifecycle saves continue; financial and binding edits require owned authority. */
    public static function assertSave(Service $service, Domain $domain, \DateTimeImmutable $now, HolderPricing $pricing): void
    {
        if ((int) $domain->service_id !== (int) $service->id) { throw new \DomainException('Foreign holding service.'); }
        // Native paid/cron code must never fabricate a registrar expiry.
        $service->expires_at = null;
        if ($service->isDirty(['product_id', 'plan_id', 'user_id', 'order_id', 'quantity', 'currency_code', 'coupon_id'])) {
            NativeServiceRefusal::notify($service,'save');
            throw new \DomainException('Managed service binding is permanent.');
        }
        if (!$service->isDirty('price')) { return; } // Lifecycle saves do not depend on stale retail/mode.
        NativeServiceRefusal::notify($service,'save','price');
        throw new \DomainException('Managed pricing authority requires a dedicated audited transition.');
    }

    /** Internal initial checkout transition, validated against the just-frozen admitted checkout. */
    public static function initial(Service $service, Domain $domain): void
    {
        $c = $domain->snapshot['checkout'] ?? [];
        if (DB::transactionLevel() !== 1 || $domain->isDirty() || $domain->provider_expires_at !== null
            || (int) $service->id !== (int) $domain->service_id || (int) $service->plan_id !== ($c['annual_plan_id'] ?? null)
            || (int) $service->product_id !== ($c['product_id'] ?? null) || (int) $service->user_id !== ($c['user_id'] ?? null)
            || $service->expires_at !== null || RetailLine::decimal($service->price) !== ($c['annual_price'] ?? null)
            || array_diff(array_keys($service->getDirty()), ['plan_id', 'price', 'label', 'expires_at'])) { throw new \DomainException('Unadmitted initial projection.'); }
        foreach (['id' => 'service_id', 'product_id' => 'product_id', 'plan_id' => 'plan_id', 'user_id' => 'user_id', 'order_id' => 'order_id'] as $key => $frozen) {
            if ((int) $service->getRawOriginal($key) !== ($c[$frozen] ?? null)) { throw new \DomainException('Unadmitted initial projection.'); }
        }
        self::persist($service, $service->getDirty());
    }

    /** Confirmed adoption projects a retained native service without purchase or payment authority. */
    public static function adopt(HoldingIdentityLock $lock, Domain $domain, array $e): void
    {
        $rows = $lock->nativeRows((int) $domain->user_id); $s = $rows['service'];
        if ($domain->provenance !== 'adopted' || ($domain->snapshot['holding']['reviewed_digest'] ?? null) !== \Paymenter\Extensions\Servers\Domains\Holding\Adoption\AdoptionReader::digest($e)
            || ($e['native_identity'] ?? null) !== $lock->nativeIdentity($domain) || $s->isDirty()) {
            throw new \DomainException('Unadmitted adoption projection.');
        }
        if (is_bool($privacy=$e['settings']['privacy']??null)) {
            $domain->update(['renewal_policy'=>[...$domain->renewal_policy,'privacy'=>$privacy]]);
        }
        self::persist($s, ['status' => Service::STATUS_ACTIVE, 'price' => $e['retail']['annual_gross'], 'expires_at' => null]);
    }

    /** Caller holds HoldingLocks; retained retail is allowed only through this billing projection. */
    public function project(array $locked): array
    {
        if (DB::transactionLevel() !== 1) { throw new \LogicException('Projection requires holding locks.'); }
        $domain = $locked['domain']; $service = $locked['service'];
        if (($locked['advisory'] ?? true) || $service->isDirty()) { throw new \DomainException(HoldingNativeIdentity::AUTHORITY_CHANGED); }
        if ($domain->price_mode !== 'standard') { throw new \DomainException('Complimentary authority belongs to renewal execution.'); }
        $price = $this->quote($locked);
        self::persist($service, ['price' => $price['annual_gross'], 'expires_at' => null]);
        return $price;
    }

    /** Read-only preview; caller has validated holding identity. Uses the execution price basis. */
    public function quote(array $locked): array
    {
        $domain=$locked['domain'];
        if($domain->price_mode!=='standard'){throw new \DomainException('Complimentary authority belongs to renewal execution.');}
        $retail = isset($locked['offer']) ? ($locked['offer']['retail'] ?? throw new \DomainException('No retained annual retail.'))
            : $this->pricing->renewal($domain, 'USD', $this->clock->now(), !($locked['advisory']??true), $locked['tld']);
        $gross = self::gross($retail->retail, $locked['tax']);
        return ['id' => $retail->id, 'revision' => $retail->revision, 'annual_net' => $retail->retail, 'annual_gross' => $gross,
            'currency' => 'USD', 'unit' => 'term_total', 'retained' => $retail->retained, 'staff_alert' => $retail->staffAlert];
    }

    /** The funding context selects the already locked object; callers cannot substitute a Service. */
    public static function completeInitial(InvoiceFunding $funding, Operation $op, Domain $domain): void
    {
        $service = $funding->initialService($op, $domain);
        self::persist($service, ['status' => Service::STATUS_ACTIVE, 'expires_at' => null]);
    }

    /** Proven failed order and exact native invoice checks remain mandatory for owned terminal projections. */
    public static function terminal(array $locked, Operation $op): void
    {
        if (($locked['advisory'] ?? true) || $op->state !== 'rejected' || !in_array($op->action, ['register', 'transfer'], true)
            || !$locked['operations']->contains(static fn ($row) => $row === $op)) { throw new \DomainException('No retained refund disposition.'); }
        RefundProof::requireReturnable($op, $locked['domain'],$sentReason);
        if($op->funding_basis==='complimentary'){ComplimentaryInvoices::require($op,$locked);}
        else {
            $sentReason!==null?RefundPayment::requireSent($op,$locked):RefundPayment::requireCurrent($op,$locked,closing:true);
            if (!RefundCandidates::staffClosed($op)) { InvoiceMoney::waive($op,$locked); }
        }
        $service = $locked['service'];
        self::persist($service, ['status' => Service::STATUS_CANCELLED, 'expires_at' => null]);
    }

    /** A confirmed departure cancels its own service. The caller has written the frozen record under the same locks. */
    public static function departed(array $locked): void
    {
        $d = $locked['domain'];
        if (($locked['advisory'] ?? true) || !MoneyLockContext::ownsFullHolding($locked) || $d->status !== 'departed' || !DepartureProof::matches($d)
            || (int) $locked['service']->id !== (int) $d->service_id) { throw new \DomainException('No retained departure.'); }
        self::persist($locked['service'], ['status' => Service::STATUS_CANCELLED, 'expires_at' => null]);
    }

    /** Read-only guard check: a different instance, row, field, value or preimage grants nothing. */
    public static function identityProjection(Service $service): bool
    {
        if (self::$projections === null || !isset(self::$projections[$service])) { return false; }
        self::matchProjection($service); return true;
    }

    private static function matchProjection(Service $service): void
    {
        $grant = self::$projections[$service];
        if (!$grant['active'] || DB::transactionLevel() !== $grant['level'] || DB::connection() !== $grant['connection']
            || !$grant['connection']->getPdo()->inTransaction() || !$service->exists
            || $service->getConnection() !== $grant['connection'] || $service->getKey() !== $grant['id']
            || $service->getKeyName() !== 'id' || $service->getTable() !== (new Service)->getTable()
            || $service->getRawOriginal() !== $grant['before'] || $service->getAttributes() !== $grant['after']
            || $service->getDirty() !== $grant['dirty']) { throw new \DomainException('Unadmitted initial projection.'); }
    }

    /** Private issuance only after an owned writer's checks. One saving event consumes the grant. */
    private static function persist(Service $service, array $values): void
    {
        if (DB::transactionLevel() !== 1 || !$service->exists) {
            throw new \LogicException('Projection requires holding locks.');
        }
        $before = $service->getRawOriginal();
        self::$projections ??= new \WeakMap;
        if (HookRegistration::claim(Service::getEventDispatcher(),self::class.'::persist')) {
            Service::saving(static function (Service $row): void {
                if (!isset(self::$projections[$row])) { return; }
                self::matchProjection($row); $grant = self::$projections[$row];
                if ($grant['consumed']) { throw new \LogicException('Nested projection refused.'); }
                $grant['consumed'] = true; self::$projections[$row] = $grant;
            });
            Service::updating(static function (Service $row): void {
                if (!isset(self::$projections[$row])) { return; }
                self::matchProjection($row); $grant = self::$projections[$row];
                if (!$grant['consumed'] || $grant['updating']) { throw new \LogicException('Nested projection refused.'); }
                $grant['updating'] = true; self::$projections[$row] = $grant;
            });
            foreach ([\Illuminate\Database\Events\TransactionBeginning::class, \Illuminate\Database\Events\TransactionCommitted::class, \Illuminate\Database\Events\TransactionRolledBack::class] as $event) {
                \Illuminate\Support\Facades\Event::listen($event, static function ($e): void {
                    foreach (self::$projections as $row => $grant) {
                        if ($grant['connection'] === $e->connection && ($e instanceof \Illuminate\Database\Events\TransactionRolledBack
                            || $e->connection->transactionLevel() === 0 || ($e instanceof \Illuminate\Database\Events\TransactionBeginning && $e->connection->transactionLevel() === 1))) {
                            $grant['active'] = false; self::$projections[$row] = $grant;
                        }
                    }
                });
            }
        }
        if (count(self::$projections) !== 0 || array_diff(array_keys($service->getDirty()), array_keys($values))) {
            throw new \LogicException('Nested projection refused.');
        }
        // Savepoint contains late public callbacks too; a caught refusal cannot commit their SQL.
        DB::transaction(static function () use ($service, $before, $values): void {
            $timestamps = $service->timestamps;
            $service->forceFill($values);
            if ($service->isDirty() && $service->usesTimestamps()) { $service->updateTimestamps(); }
            $service->timestamps = false; // Do not let Eloquent restamp a clean same-second timestamp.
            // Copy scalars by value; no mutable caller references or reusable token escapes.
            self::$projections[$service] = ['connection' => DB::connection(), 'level' => DB::transactionLevel(), 'id' => $service->getKey(),
                'before' => $before, 'after' => $service->getAttributes(), 'dirty' => $service->getDirty(), 'active' => true, 'consumed' => false, 'updating' => false];
            try {
                if (!$service->save() || !self::$projections[$service]['consumed']) { throw new \LogicException('Projection requires holding locks.'); }
                $grant = self::$projections[$service];
                if (!$grant['active'] || !$service->exists || DB::transactionLevel() !== $grant['level'] || $service->getAttributes() !== $grant['after']
                    || $service->getConnection() !== $grant['connection'] || $service->getKeyName() !== 'id'
                    || $service->getTable() !== (new Service)->getTable()) { throw new \DomainException('Unadmitted initial projection.'); }
            } catch (\Throwable $e) {
                $service->setRawAttributes($before, true); $service->exists = true;
                $service->setTable((new Service)->getTable())->setKeyName('id')->setConnection(DB::connection()->getName());
                throw $e;
            } finally { $service->timestamps = $timestamps; unset(self::$projections[$service]); }
        });
    }

    public static function gross(string $retail, \App\Models\TaxRate|int $tax): string
    {
        $currency = \Paymenter\Extensions\Servers\Domains\Support\AccountPageReads::get(__METHOD__, 'USD', fn () => \App\Models\Currency::where('code', 'USD')->sole());
        $price = new \App\Classes\Price(['price' => $retail, 'currency' => $currency],
            apply_exclusive_tax: true, tax: $tax);
        return RetailLine::decimal($price->price);
    }
}
