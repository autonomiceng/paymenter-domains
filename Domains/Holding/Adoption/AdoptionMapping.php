<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Adoption;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SettingsInventory;

use Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryAccounts;
use App\Models\{Invoice, Order, Service, User};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Environment};
use Paymenter\Extensions\Servers\Domains\{Registrars\Contract\CanonicalName, Renewal\BillingCalendar};
use Paymenter\Extensions\Servers\Domains\Data\Adoption\{Review, StaffContext, Target};
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain, Operation, Tld};
use Paymenter\Extensions\Servers\Domains\Holding\Retention\DepartureProof;
use Paymenter\Extensions\Servers\Domains\Installation\FreshInstallation;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeDomainGuard;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{NativeCatalogue, PricingRule};
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingIdentityLock;
use Paymenter\Extensions\Servers\Domains\Money\Native\HoldingNativeLocks;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationTerminalProof;

/** Same capture for preview and confirmation; locked confirmation retains the A0 prefix. */
final class AdoptionMapping
{
    public function __construct(private readonly NativeCatalogue $native, private readonly AccountBindings $bindings) {}
    public function capture(Target $target, StaffContext $staff, ?HoldingIdentityLock $lock = null): array
    {
        $service = $lock ? $lock->nativeRows($target->customerId)['service'] : ($target->serviceId ? Service::find($target->serviceId) : null);
        $extension = $lock?->extensionRows();
        ['domain' => $domain, 'departedServices' => $departedServices, 'departureStamps' => $departureStamps] = self::holdingMatches($target, $lock);
        ['rows' => $l, 'service' => $service, 'order' => $order] = $target->serviceId === null
            ? AdoptionDraft::preview($target, $staff, $this->native)
            : self::nativeOrder($service, $target, $staff, $lock, $domain);
        ['mapping' => $mapping, 'annual' => $annual, 'tld' => $tld, 'properties' => $properties] = $this->productRoute($lock, $l, $extension, $service, $target);
        ['account' => $account, 'binding' => $binding] = $this->registrarAccount($extension, $target, $tld);
        $sourceExpiry = self::holdingExpiry($domain, $target, $binding, $service);
        $peerStamps = self::peerStamps($service, $target, $departedServices);
        ['ops' => $ops, 'items' => $items, 'invoices' => $invoices] = self::settledHistory($service, $domain, $lock, $l, $target);
        ['retail' => $retail, 'gross' => $gross] = self::renewalPrice($lock, $binding, $tld, $extension, $l);
        $settings = $extension['settings'] ?? \App\Models\Server::findOrFail($binding->serverId)->settings()->orderBy('id')->get();
        try { $timing = BillingCalendar::timing(); } catch (\DomainException) { throw new \DomainException(Review::PRICE_UNCONFIRMED); }
        $native = ['user_id' => $target->customerId, 'service_id' => $service->id, 'order_id' => $order->id,
            'product_id' => $l['product']->id, 'annual_plan_id' => $annual->id, 'server_id' => $binding->serverId, 'route_action' => $mapping['action'], 'catalogue_slug' => $l['product']->slug,
            'domain_property_id' => $properties->first()->id, 'domain_property' => $target->name];
        // Raw model attributes are hashed locally; encrypted setting values and native PII never enter evidence.
        $stamps = self::identityStamps($l, $order, $service);
        $funding = ComplimentaryAccounts::current($target->customerId, $lock !== null);
        if ($funding['enabled'] ?? false) { ComplimentaryAccounts::require($funding, $target->customerId); }
        $stamps['funding'] = self::stamp($funding);
        $stamps['role'] = self::stamp($l['staff']?->role?->getRawOriginal());
        $stamps['owner_properties'] = self::stamp($l['user']->properties->map(fn ($p) => $p->getRawOriginal())->all());
        $stamps['account'] = self::stamp($account->authorityStampAttributes());
        foreach (['tld' => $tld, 'domain' => $domain, 'price' => $lock ? $extension['prices']->firstWhere('id', $retail->id) : \Paymenter\Extensions\Servers\Domains\Models\Price::find($retail->id),
            'server' => $extension['server'] ?? \App\Models\Server::find($binding->serverId)] as $key => $model) { $stamps[$key] = self::stamp($model?->getRawOriginal()); }
        foreach (['settings' => $settings, 'operations' => $ops, 'items' => $items, 'invoices' => $invoices] as $key => $rows) {
            $stamps[$key] = self::stamp($rows->map(fn ($r) => $r->getRawOriginal())->all());
        }
        $stamps['peer_sources'] = self::stamp($peerStamps);
        $stamps['departed_history'] = self::stamp($departureStamps);
        $stamps['site'] = self::stamp(config('app.url'));
        return ['binding' => $binding, 'complimentary' => $funding['enabled'] ?? false, 'quantity' => 1, 'domain_id' => $domain?->id, 'native_identity' => $native, 'suffix' => $tld->tld,
            'existing_do_not_renew' => $l['cancel']->contains('service_id', $service->id) || (bool) ($domain?->renewal_policy['renewals_stopped'] ?? false), 'expected_provider_id' => $domain?->provider_domain_id,
            'expected_expiry' => $sourceExpiry, 'stamps' => $stamps,
            'prior_generation' => $domain?->authority_generation ?? 0, 'prior_revision' => $domain?->confirmed_revision ?? 0,
            'retail' => ['price_id' => $retail->id, 'revision' => $retail->revision, 'annual_net' => $retail->retail, 'annual_gross' => $gross, 'currency' => 'USD', 'tax_basis' => 'native_exclusive_once', 'tax_digest' => $stamps['tax'], 'retained' => $retail->retained, 'staff_alert' => $retail->staffAlert],
            'calendar_timing' => $timing,
            'history_review' => $invoices->map(fn ($i) => ['invoice_id' => (int) $i->id, 'status' => $i->status])->all()];
    }
    /** The one holding waiting for this name, and the departed holdings it may replace. Refuses a competing holding. */
    private static function holdingMatches(Target $target, ?HoldingIdentityLock $lock): array
    {
        $matches = Domain::where(fn ($q) => $q->where('reservation_name', $target->name)->orWhere('domain', $target->name))->orderBy('id')->limit(101)->when($lock, fn ($q) => $q->lockForUpdate())->get();
        if ($matches->count() > 100) { throw new \DomainException(Review::COMPETING_HOLDING); }
        $departedServices = []; $departureStamps = []; $pending = [];
        foreach ($matches as $match) {
            if ($match->adoptionPending()) { $pending[] = $match; continue; }
            $departureStamps[] = self::departed($match, $target, $lock);
            if (isset($departedServices[$match->service_id])) { throw new \DomainException(Review::COMPETING_HOLDING); }
            $departedServices[$match->service_id] = $match;
        }
        $matches = collect($pending);
        if ($matches->count() > 1) { throw new \DomainException(Review::COMPETING_HOLDING); }
        $domain = $matches->first();
        return ['domain' => $domain, 'departedServices' => $departedServices, 'departureStamps' => $departureStamps];
    }
    /** The customer's order rows for this service: one USD service, pending or active, with no options, upgrade or early cancellation. Refuses an unconfirmed mapping or a native expiry. */
    private static function nativeOrder(?Service $service, Target $target, StaffContext $staff, ?HoldingIdentityLock $lock, ?Domain $domain): array
    {
        if (!$service || (int) $service->user_id !== $target->customerId) { throw new \DomainException(Review::MAPPING_UNCONFIRMED); }
        $l = $lock ? $lock->nativeRows($target->customerId) : HoldingNativeLocks::take($target->customerId, $target->serviceId, $staff->actorId, true, $domain, adoption: true);
        $service = $l['service']; $order = $l['orders']->firstWhere('id', $service->order_id);
        if (!$order || (int) $order->user_id !== $target->customerId || (int) $service->user_id !== $target->customerId
            || $service->quantity !== 1 || $service->currency_code !== 'USD' || $order->currency_code !== 'USD'
            || !in_array($service->status, ['pending', 'active'], true) || $l['configs']->isNotEmpty()
            || $l['cancel']->where('service_id', $service->id)->contains(fn ($c) => $c->type !== 'end_of_period') || $service->upgrade()->exists()) {
            throw new \DomainException(Review::MAPPING_UNCONFIRMED);
        }
        if ($service->expires_at !== null) { throw new \DomainException(Review::NATIVE_EXPIRY_PRESENT); }
        return ['rows' => $l, 'service' => $service, 'order' => $order];
    }
    /** The product registers this TLD on its annual plan, at this server, for this name. Refuses an unconfirmed mapping. */
    private function productRoute(?HoldingIdentityLock $lock, array $l, ?array $extension, Service $service, Target $target): array
    {
        $mapping = $lock ? ['action' => $l['markers']->where('key', SettingsInventory::ACTION)->sole()->value, 'tld' => $extension['tld']] : $this->native->mapping($l['product'], $l['plan']);
        $annual = $lock ? $l['plan'] : $this->native->annualPlan($l['product']);
        $tld = $mapping['tld'] ?? null;
        $properties = $l['properties']->where('key', 'domain');
        if (!$tld || ($mapping['action'] ?? null) !== 'register' || (int) $annual->id !== (int) $service->plan_id || (int) $tld->server_id !== $target->serverId
            || $properties->count() !== 1 || $properties->first()->value !== $target->name) { throw new \DomainException(Review::MAPPING_UNCONFIRMED); }
        CanonicalName::parse($target->name, [$tld->tld]);
        return ['mapping' => $mapping, 'annual' => $annual, 'tld' => $tld, 'properties' => $properties];
    }
    /** The registrar account the TLD sells through, with its registrar, environment and fingerprint. Refuses an unconfirmed account. */
    private function registrarAccount(?array $extension, Target $target, Tld $tld): array
    {
        try { $account = $extension['account'] ?? Account::where('server_id', $target->serverId)->sole(); }
        catch (\Throwable) { throw new \DomainException(Review::ACCOUNT_UNCONFIRMED); }
        $binding = AccountBindings::binding($account);
        if ($binding->registrarKey !== $tld->registrar_key || $binding->environment !== $target->environment
            || $binding->fingerprint !== $tld->account_fingerprint) { throw new \DomainException(Review::ACCOUNT_UNCONFIRMED); }
        $this->bindings->requireAdoptionSource($binding->registrarKey);
        return ['account' => $account, 'binding' => $binding];
    }
    /** The waiting holding matches the order and account, and the expiry it reports. Refuses a mismatch, an expiry that is unconfirmed or disagrees, or another holding on the service. */
    private static function holdingExpiry(?Domain $domain, Target $target, AccountBinding $binding, Service $service): ?string
    {
        if ($domain && ((int) $domain->service_id !== $target->serviceId || (int) $domain->user_id !== $target->customerId
            || (int) $domain->server_id !== $target->serverId || $domain->registrar_key !== $binding->registrarKey
            || $domain->account_fingerprint !== $binding->fingerprint)) { throw new \DomainException(Review::MAPPING_UNCONFIRMED); }
        $sourceExpiry = $domain?->renewal_policy['source_expiry'] ?? $domain?->provider_expires_at?->format('Y-m-d');
        if ($domain) {
            try { new \Paymenter\Extensions\Servers\Domains\Data\DateEvidence($sourceExpiry ?? '', \Paymenter\Extensions\Servers\Domains\Data\ExpiryPrecision::Date, 'import_source'); }
            catch (\Throwable) { throw new \DomainException(Review::EXPIRY_UNCONFIRMED); }
            if ($domain->provider_expires_at !== null && $sourceExpiry !== $domain->provider_expires_at->format('Y-m-d')) { throw new \DomainException(Review::EXPIRY_DISAGREES); }
        }
        if ($service->exists && Domain::where('service_id', $service->id)->when($domain, fn ($q) => $q->whereKeyNot($domain->id))->exists()) { throw new \DomainException(Review::COMPETING_HOLDING); }
        return $sourceExpiry;
    }
    /** Stamps of the other services with this name. Refuses one Domains sells or a holding names, unless it is the departed holding's. */
    private static function peerStamps(Service $service, Target $target, array $departedServices): array
    {
        // Canonical syntax permits surrounding ASCII spaces and one trailing dot; include both candidate spellings.
        $peers = Service::when($service->exists, fn ($q) => $q->whereKeyNot($service->id))
            ->whereHas('properties', fn ($q) => $q->where('key', 'domain')->whereRaw('lower(trim(value)) in (?, ?)', [$target->name, $target->name.'.']))->orderBy('id')->limit(101)->get();
        if ($peers->count() > 100) { throw new \DomainException(Review::COMPETING_HOLDING); }
        $peerStamps = [];
        foreach ($peers as $peer) {
            $peerNames = $peer->properties()->where('key', 'domain')->orderBy('id')->limit(101)->get();
            if ($peerNames->count() > 100 || !$peerNames->contains(function ($property) use ($target): bool {
                try { return CanonicalName::normalize($property->value) === $target->name; } catch (\Throwable) { return false; }
            })) { throw new \DomainException(Review::COMPETING_HOLDING); }
            $p = $peer->product; $server = $p?->server;
            $departed = $departedServices[$peer->id] ?? null;
            if ($departed && ((int) $peer->user_id !== (int) $departed->user_id || $peer->status !== 'cancelled'
                || Domain::where('service_id', $peer->id)->whereKeyNot($departed->id)->exists())) { throw new \DomainException(Review::COMPETING_HOLDING); }
            // Hosting and other services may carry the same name. Only a service Domains sells, or one a holding names, competes.
            if (!$departed && ($p?->settings()->whereIn('key', SettingsInventory::MARKERS)->exists() || Domain::where('service_id', $peer->id)->exists())) {
                throw new \DomainException(Review::COMPETING_HOLDING);
            }
            $peerStamps[] = self::stamp([$peer->getRawOriginal(), $p?->getRawOriginal(), $server?->getRawOriginal(), $peerNames->map(fn ($n) => $n->getRawOriginal())->all()]);
        }
        return $peerStamps;
    }
    /** The service's operations, invoice items and invoices, all settled. Refuses unresolved debt. */
    private static function settledHistory(Service $service, ?Domain $domain, ?HoldingIdentityLock $lock, array $l, Target $target): array
    {
        if (!$service->exists) { return ['ops' => collect(), 'items' => collect(), 'invoices' => collect()]; }
        $ops = Operation::where(fn ($q) => $q->where('service_id', $service->id)->when($domain, fn ($q) => $q->orWhere('domain_id', $domain->id)))->orderBy('id')->limit(101)->when($lock, fn ($q) => $q->lockForUpdate())->get();
        $items = $lock ? $l['items']->where('reference_type', $service->getMorphClass())->where('reference_id', $service->id)->values() : $service->invoiceItems()->orderBy('id')->limit(101)->get();
        $invoices = $lock ? $l['invoices']->whereIn('id', $items->pluck('invoice_id'))->values() : Invoice::whereIn('id', $items->pluck('invoice_id'))->orderBy('id')->get();
        if ($ops->count() > 100 || $items->count() > 100 || $ops->contains(fn ($op) => !$domain || !OperationTerminalProof::safe($op, $domain))
            || $invoices->count() !== $items->pluck('invoice_id')->unique()->count()
            || $invoices->contains(fn ($i) => (int) $i->user_id !== $target->customerId || !in_array($i->status, ['paid', 'cancelled'], true))) {
            throw new \DomainException(Review::UNRESOLVED_DEBT);
        }
        return ['ops' => $ops, 'items' => $items, 'invoices' => $invoices];
    }
    /** The retained annual renewal price, net and gross. Refuses an unconfirmed price. */
    private static function renewalPrice(?HoldingIdentityLock $lock, AccountBinding $binding, Tld $tld, ?array $extension, array $l): array
    {
        try {
            if ($caps=($lock ? \Paymenter\Extensions\Servers\Domains\Catalogue\CallerRouting::afterPrefix(\Paymenter\Extensions\Servers\Domains\Catalogue\Capabilities::class) : \Paymenter\Extensions\Servers\Domains\Catalogue\Capabilities::routed())) { $caps->requireRenewal($binding,$tld->tld,$lock ? $tld : null); } else {
                throw new \DomainException(FreshInstallation::MESSAGE);
            }
            // Preview and confirmation stamp the same contractual holder basis. Confirmation
            // uses its retained price prefix, never a new offer read after ledger locks.
            $holderPrices = $extension['prices'] ?? \Paymenter\Extensions\Servers\Domains\Models\Price::where(['server_id'=>$binding->serverId,'tld'=>$tld->tld,'action'=>'renew'])->orderBy('id')->get();
            $holder = $caps->holding($binding,$tld,$holderPrices);
            $retail = $holder['retail'] ?? throw new \DomainException('No retained annual retail.');
            if($holder['cost']!==null&&PricingRule::units($retail->retail,2)*100<PricingRule::units($holder['cost']->total)){
                $retail=new \Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\RenewalPrice($retail->id,$retail->revision,$retail->retail,$retail->currency,true,'below_cost');
            }
            $gross = NativeDomainGuard::gross($retail->retail, $l['tax']);
        } catch (\Throwable) { throw new \DomainException(Review::PRICE_UNCONFIRMED); }
        return ['retail' => $retail, 'gross' => $gross];
    }
    /** Stamps of this target's own native rows. */
    private static function identityStamps(array $l, Order $order, Service $service): array
    {
        $stamps = [];
        foreach (['user', 'staff', 'orders', 'services', 'products', 'plans', 'cancel', 'configs', 'properties', 'markers', 'upgrades', 'links', 'tax'] as $key) {
            // The full invoice prefix also locks unrelated services. Compare only this target's identity scope.
            $value = match ($key) {
                'orders' => $l[$key]->where('id', $order->id)->values(),
                'services' => $l[$key]->where('id', $service->id)->values(),
                'products' => $l[$key]->where('id', $l['product']->id)->values(),
                'plans' => $l[$key]->where('id', $l['plan']->id)->values(),
                'cancel' => $l[$key]->where('service_id', $service->id)->values(),
                default => $l[$key],
            };
            $stamps[$key] = self::stamp($value instanceof \Illuminate\Support\Collection ? $value->map(fn ($v) => method_exists($v, 'getRawOriginal') ? $v->getRawOriginal() : (array) $v)->all()
                : (is_object($value) ? $value->getRawOriginal() : $value));
        }
        return $stamps;
    }
    /** Isolation relies on the saved departure, never the former owner's invoices, credit or returns.
     * Only operation identity and terminal state are read; late receipt bookkeeping cannot revoke this proof. */
    private static function departed(Domain $domain, Target $target, ?HoldingIdentityLock $lock): string
    {
        if (!DepartureProof::verified($domain) || (int) $domain->service_id === $target->serviceId) { throw new \DomainException(Review::COMPETING_HOLDING); }
        $ops = Operation::where(fn ($q) => $q->where('domain_id', $domain->id)->orWhere('service_id', $domain->service_id))
            ->orderBy('id')->limit(101)->when($lock, fn ($q) => $q->lockForUpdate())->get(['id', 'domain_id', 'service_id', 'server_id',
                'registrar_key', 'account_fingerprint', 'authority_generation', 'action', 'state', 'completed_at']);
        if ($ops->count() > 100 || $ops->contains(fn ($op) => (int) $op->domain_id !== (int) $domain->id || (int) $op->service_id !== (int) $domain->service_id
            || (int) $op->server_id !== (int) $domain->server_id || $op->registrar_key !== $domain->registrar_key
            || $op->account_fingerprint !== $domain->account_fingerprint || $op->authority_generation < 1
            || $op->authority_generation > $domain->authority_generation
            || !in_array($op->state, ['succeeded', 'rejected'], true)
            || ($op->state === 'succeeded' && $op->completed_at === null))) { throw new \DomainException(Review::COMPETING_HOLDING); }
        return self::stamp([$domain->renewal_policy['departure'], $ops->map(fn ($op) => $op->getRawOriginal())->all()]);
    }
    public static function stamp(mixed $value): string { return hash('sha256', json_encode($value, JSON_THROW_ON_ERROR)); }
}
