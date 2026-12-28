<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Identity;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SettingsInventory;

use App\Models\Server;
use Paymenter\Extensions\Servers\Domains\Catalogue\Capabilities;
use Illuminate\Support\Facades\{Auth, DB};
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementAttempt;
use Paymenter\Extensions\Servers\Domains\Money\Native\{HoldingNativeLocks, MoneyLockContext};
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain, Operation, Price, Tld};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationAttempts, ProfileAttempt};
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalProof;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Support\AccountPageReads;
use Paymenter\Extensions\Servers\Domains\Support\FreshTransaction;

/** Internal billing/save prefix, joining exactly one caller-owned transaction. Never performs I/O. */
final class HoldingLocks
{
    /** The holding with every line of its invoices, read once for the page being drawn (AccountPageReads), and now anywhere else. It offers and explains; what saves, prices or sends takes its own locks.
     * $actor is the signed-in person unless named. Callers read the models and change none. */
    public static function page(Domain $seed, ?int $actor = null, ?Capabilities $catalogue = null): array
    {
        $actor ??= Auth::id();
        $read = static fn (): array => self::take($seed, $actor, advisory: true, completeInvoices: true, catalogue: $catalogue);
        if ($catalogue !== null) { return $read(); }
        // The holding is the same whoever looks: a page reads it once, and each viewer gets their own row.
        $l = AccountPageReads::get(__METHOD__, $seed->id, $read);
        return (int) $l['staff']?->id === (int) $actor ? $l : ['staff' => HoldingNativeLocks::viewer($actor)] + $l;
    }
    public static function take(Domain $seed, ?int $staffId = null, bool $advisory = false, array $additionalServices = [], bool $completeInvoices = false, bool $foreignInvoices = false, bool $released = false, ?\Closure $beforeCatalogue = null, ?Capabilities $catalogue = null, ?MoneyLockContext $money = null): array
    {
        $invoiceId = $money?->invoiceId();
        if (!$advisory && DB::transactionLevel() !== 1) { throw new \LogicException('Holding locks require the outer transaction.'); }
        ['user' => $user, 'staff' => $staff, 'credit' => $credit, 'invoices' => $invoices, 'items' => $items,
            'orders' => $orders, 'services' => $services, 'products' => $products,
            'plans' => $plans, 'service' => $service, 'product' => $product, 'plan' => $plan, 'cancel' => $cancel,
            'configs' => $configs, 'properties' => $properties, 'markers' => $markers, 'tax' => $tax,
            'upgrades' => $upgrades, 'links' => $links, 'opIds' => $opIds]
            = $nativeLocks = HoldingNativeLocks::take((int) $seed->user_id, (int) $seed->service_id, $staffId, $advisory, $seed, adoption: $foreignInvoices, additionalServices: $additionalServices, completeInvoices: $completeInvoices, invoice: $invoiceId);
        // A pay-check guard takes its ENTIRE offer batch after native locks, before any domain/operation.
        if ($beforeCatalogue) { $beforeCatalogue(); }
        $order = $orders->firstWhere('id', $service->order_id);
        $server = Server::whereKey($seed->server_id)->when(!$advisory,fn($q)=>$q->lockForUpdate())->firstOrFail();
        $account = Account::where('server_id', $seed->server_id)->when(!$advisory,fn($q)=>$q->lockForUpdate())->firstOrFail();
        $routed = $advisory ? Capabilities::routed() : \Paymenter\Extensions\Servers\Domains\Catalogue\CallerRouting::afterPrefix(Capabilities::class);
        $catalogue ??= $routed; // Its holding read below checks the catalogue generation again.
        $settings = $advisory ? $server->settings()->whereIn('key',[SettingsInventory::CREDENTIALS,SettingsInventory::VERIFIED_CREDENTIALS])->orderBy('id')->get() : HoldingNativeLocks::rows($server->settings()->getQuery());
        $tld = Tld::where(['server_id' => $seed->server_id, 'tld' => $seed->tld])->when(!$advisory,fn($q)=>$q->lockForUpdate())->firstOrFail();
        $prices = HoldingNativeLocks::rows(Price::where(['server_id' => $seed->server_id, 'tld' => $seed->tld, 'action' => 'renew']), $advisory);
        $offer = $catalogue?->holding(AccountBindings::binding($account), $tld, $prices);
        $domain = Domain::whereKey($seed->id)->when(!$advisory,fn($q)=>$q->lockForUpdate())->firstOrFail();
        // Domains writers at READ COMMITTED already hold the holding row, which serializes creation of acquisition steps.
        $currentView = $advisory || FreshTransaction::active();
        $facts = static fn ($q) => $q->when($currentView, fn ($q) => $q->withAcquisitionStep())->when($money !== null, fn ($q) => $q->withCloseAuthority());
        $requests = Operation::where('domain_id', $seed->id);
        $operations = $advisory ? $facts($requests)->whereIn('id', $opIds)->limit(100)->orderBy('id')->get()
            : HoldingNativeLocks::rows($requests, as: $facts(Operation::query()));
        foreach ($operations as $op) { if ($line = $items->firstWhere('id', $op->invoice_item_id)) { $op->setRelation('item', $line); } } // Amounts read the locked line.
        // Payment rows of the locked invoices, last (HoldingNativeLocks::transactions).
        $transactions = HoldingNativeLocks::transactions($invoices->pluck('id'), $advisory);
        // Core may already have a snapshot. Follow the writer's operation, attempt, evidence lock order.
        if (!$currentView) { Operation::loadAcquisitionAttempts($operations, lock: true); }
        if ($domain->service_id !== $seed->service_id || $domain->user_id !== $seed->user_id || $domain->server_id !== $seed->server_id || $domain->tld !== $seed->tld
            || $domain->adoptionPending() || !$domain->billing_managed || $domain->reservation_name !== ($released ? null : $domain->domain) || $domain->authority_generation < 1
            || $server->extension !== 'Domains' || $account->account_fingerprint !== $domain->account_fingerprint || $account->registrar_key !== $domain->registrar_key
            || $tld->account_fingerprint !== $domain->account_fingerprint || $tld->registrar_key !== $domain->registrar_key) {
            throw new \DomainException(HoldingNativeIdentity::AUTHORITY_CHANGED);
        }
        $nativeIdentity = HoldingNativeIdentity::capture($domain, $nativeLocks, $tld);
        $identity_source = HoldingIdentitySource::resolve($domain, $nativeIdentity, $account, $cancel);
        $service->setRelation('user', $user);
        $rows = [$user, ...$user->properties, ...$invoices, ...$items, ...$transactions, ...$orders, ...$services, ...$products, ...$plans, ...$cancel, ...$configs, ...$properties, ...$markers, $server, $account, ...$settings, $tld, ...$prices, $domain, ...$operations, ...$upgrades, ...$links, ...($tax === 0 ? [] : [$tax])];
        Operation::loadManagementAttempts($operations, lock: !$advisory);
        // Reuse the held models after saving an operation. Read its current steps and attempts without repeating the lock prefix.
        $attemptIds = $operations->filter(static fn (Operation $op) => $op->action === 'renew' || ManagementAttempt::applies($op->action))
            ->pluck('id')->map(static fn ($id) => (int) $id)->values()->all();
        $profileIds = $operations->filter(static fn (Operation $op) => ProfileAttempt::applies($op))
            ->pluck('id')->map(static fn ($id) => (int) $id)->values()->all();
        $stampForHeldRows = static function () use ($rows, $identity_source, $invoiceId, $attemptIds, $profileIds): string {
            $profile = OperationAttempts::profileStamp($profileIds);
            return hash('sha256', json_encode([
                array_map(static fn ($row) => match (true) {
                    $row instanceof Account => $row->authorityStampAttributes(),
                    $row instanceof Operation => RenewalProof::stampRow($row),
                    method_exists($row, 'getRawOriginal') => $row->getRawOriginal(),
                    default => (array) $row,
                }, $rows),
                $identity_source,
                ...($invoiceId !== null ? [['invoice_scope' => $invoiceId]] : []),
                ...($attemptIds ? [OperationAttempts::stamp($attemptIds)] : []),
                ...($profile ? [$profile] : []),
            ], JSON_THROW_ON_ERROR));
        };
        $stamp = $stampForHeldRows();
        return compact('catalogue', 'offer', 'identity_source', 'advisory', 'credit', 'staff', 'stamp', 'stampForHeldRows', 'prices', 'transactions', 'domain', 'service', 'product', 'plan', 'user', 'tax', 'server', 'account', 'settings', 'tld', 'operations', 'invoices', 'items', 'cancel', 'services', 'orders', 'products') + ['relatedProperties' => $nativeLocks['relatedProperties']];
    }
}
