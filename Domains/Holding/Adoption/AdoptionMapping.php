<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Adoption;

use App\Models\{Invoice, Service, User};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Environment};
use Paymenter\Extensions\Servers\Domains\{Registrars\Contract\CanonicalName, Renewal\BillingCalendar};
use Paymenter\Extensions\Servers\Domains\Data\Adoption\{StaffContext, Target};
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Services\{AccountBindings, DepartureProof, FreshInstallation, HoldingIdentityLock, NativeCatalogue, NativeDomainGuard, PriceCatalogue, PricingRule};
use Paymenter\Extensions\Servers\Domains\Money\Native\HoldingNativeLocks;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationTerminalProof;

/** Same capture for preview and confirmation; locked confirmation retains the A0 prefix. */
final class AdoptionMapping
{
    public function __construct(private readonly NativeCatalogue $native, private readonly PriceCatalogue $prices, private readonly Clock $clock,
        private readonly AccountBindings $bindings) {}
    public function capture(Target $target, StaffContext $staff, ?HoldingIdentityLock $lock = null): array
    {
        $service = $lock ? $lock->nativeRows($target->customerId)['service'] : Service::find($target->serviceId);
        $extension = $lock?->extensionRows();
        $matches = Domain::where(fn ($q) => $q->where('reservation_name', $target->name)->orWhere('domain', $target->name))->orderBy('id')->limit(101)->when($lock, fn ($q) => $q->lockForUpdate())->get();
        if ($matches->count() > 100) { throw new \DomainException('competing_holding'); }
        $departedServices = []; $departureStamps = []; $pending = [];
        foreach ($matches as $match) {
            if ($match->adoptionPending()) { $pending[] = $match; continue; }
            $departureStamps[] = self::departed($match, $target, $lock);
            if (isset($departedServices[$match->service_id])) { throw new \DomainException('competing_holding'); }
            $departedServices[$match->service_id] = $match;
        }
        $matches = collect($pending);
        if ($matches->count() > 1) { throw new \DomainException('competing_holding'); }
        $domain = $matches->first();
        if (!$service || (int) $service->user_id !== $target->customerId) { throw new \DomainException('mapping_unconfirmed'); }
        $l = $lock ? $lock->nativeRows($target->customerId) : HoldingNativeLocks::take($target->customerId, $target->serviceId, $staff->actorId, true, $domain, adoption: true);
        $service = $l['service']; $order = $l['orders']->firstWhere('id', $service->order_id);
        if (!$order || (int) $order->user_id !== $target->customerId || (int) $service->user_id !== $target->customerId
            || $service->quantity !== 1 || $service->currency_code !== 'USD' || $order->currency_code !== 'USD'
            || !in_array($service->status, ['pending', 'active'], true) || $l['configs']->isNotEmpty()
            || $l['cancel']->where('service_id', $service->id)->contains(fn ($c) => $c->type !== 'end_of_period') || $service->upgrade()->exists()) {
            throw new \DomainException('mapping_unconfirmed');
        }
        if ($service->expires_at !== null) { throw new \DomainException('native_expiry_present'); }
        $mapping = $lock ? ['action' => $l['markers']->where('key', 'domains_action')->sole()->value, 'tld' => $extension['tld']] : $this->native->mapping($l['product'], $l['plan']);
        $annual = $lock ? $l['plan'] : $this->native->annualPlan($l['product']);
        $tld = $mapping['tld'] ?? null;
        $properties = $l['properties']->where('key', 'domain');
        if (!$tld || ($mapping['action'] ?? null) !== 'register' || (int) $annual->id !== (int) $service->plan_id || (int) $tld->server_id !== $target->serverId
            || $properties->count() !== 1 || $properties->first()->value !== $target->name) { throw new \DomainException('mapping_unconfirmed'); }
        CanonicalName::parse($target->name, [$tld->tld]);
        try { $account = $extension['account'] ?? Account::where('server_id', $target->serverId)->sole(); }
        catch (\Throwable) { throw new \DomainException('account_unconfirmed'); }
        $binding = AccountBindings::binding($account);
        if ($binding->registrarKey !== $tld->registrar_key || $binding->environment !== $target->environment
            || $binding->fingerprint !== $tld->account_fingerprint) { throw new \DomainException('account_unconfirmed'); }
        $this->bindings->requireAdoptionSource($binding->registrarKey);
        if ($domain && ((int) $domain->service_id !== $target->serviceId || (int) $domain->user_id !== $target->customerId
            || (int) $domain->server_id !== $target->serverId || $domain->registrar_key !== $binding->registrarKey
            || $domain->account_fingerprint !== $binding->fingerprint)) { throw new \DomainException('mapping_unconfirmed'); }
        $sourceExpiry = $domain?->renewal_policy['source_expiry'] ?? $domain?->provider_expires_at?->format('Y-m-d');
        if ($domain) {
            try { new \Paymenter\Extensions\Servers\Domains\Data\DateEvidence($sourceExpiry ?? '', \Paymenter\Extensions\Servers\Domains\Data\ExpiryPrecision::Date, 'import_source'); }
            catch (\Throwable) { throw new \DomainException('expiry_unconfirmed'); }
            if ($domain->provider_expires_at !== null && $sourceExpiry !== $domain->provider_expires_at->format('Y-m-d')) { throw new \DomainException('expiry_disagrees'); }
        }
        if (Domain::where('service_id', $service->id)->when($domain, fn ($q) => $q->whereKeyNot($domain->id))->exists()) { throw new \DomainException('competing_holding'); }
        // Canonical syntax permits surrounding ASCII spaces and one trailing dot; include both candidate spellings.
        $peers = Service::whereKeyNot($service->id)
            ->whereHas('properties', fn ($q) => $q->where('key', 'domain')->whereRaw('lower(trim(value)) in (?, ?)', [$target->name, $target->name.'.']))->orderBy('id')->limit(101)->get();
        if ($peers->count() > 100) { throw new \DomainException('competing_holding'); }
        $peerStamps = [];
        foreach ($peers as $peer) {
            $peerNames = $peer->properties()->where('key', 'domain')->orderBy('id')->limit(101)->get();
            if ($peerNames->count() > 100 || !$peerNames->contains(function ($property) use ($target): bool {
                try { return CanonicalName::normalize($property->value) === $target->name; } catch (\Throwable) { return false; }
            })) { throw new \DomainException('competing_holding'); }
            $p = $peer->product; $server = $p?->server;
            $departed = $departedServices[$peer->id] ?? null;
            if ($departed && ((int) $peer->user_id !== (int) $departed->user_id || $peer->status !== 'cancelled'
                || Domain::where('service_id', $peer->id)->whereKeyNot($departed->id)->exists())) { throw new \DomainException('competing_holding'); }
            if (!$departed && (!$p || $p->settings()->whereIn('key', ['domains_catalogue', 'domains_tld_id', 'domains_action', 'domains_registrar'])->exists()
                || $p->server_id !== null)) {
                throw new \DomainException('competing_holding');
            }
            $peerStamps[] = self::stamp([$peer->getRawOriginal(), $p?->getRawOriginal(), $server?->getRawOriginal(), $peerNames->map(fn ($n) => $n->getRawOriginal())->all()]);
        }
        $ops = Operation::where(fn ($q) => $q->where('service_id', $service->id)->when($domain, fn ($q) => $q->orWhere('domain_id', $domain->id)))->orderBy('id')->limit(101)->when($lock, fn ($q) => $q->lockForUpdate())->get();
        $items = $lock ? $l['items']->where('reference_type', $service->getMorphClass())->where('reference_id', $service->id)->values() : $service->invoiceItems()->orderBy('id')->limit(101)->get();
        $invoices = $lock ? $l['invoices']->whereIn('id', $items->pluck('invoice_id'))->values() : Invoice::whereIn('id', $items->pluck('invoice_id'))->orderBy('id')->get();
        if ($ops->count() > 100 || $items->count() > 100 || $ops->contains(fn ($op) => !$domain || !OperationTerminalProof::safe($op, $domain))
            || $invoices->count() !== $items->pluck('invoice_id')->unique()->count()
            || $invoices->contains(fn ($i) => (int) $i->user_id !== $target->customerId || !in_array($i->status, ['paid', 'cancelled'], true))) {
            throw new \DomainException('unresolved_debt');
        }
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
                $retail=new \Paymenter\Extensions\Servers\Domains\Data\RenewalPrice($retail->id,$retail->revision,$retail->retail,$retail->currency,true,'below_cost');
            }
            $gross = NativeDomainGuard::gross($retail->retail, $l['tax']);
        } catch (\Throwable) { throw new \DomainException('price_unconfirmed'); }
        $settings = $extension['settings'] ?? \App\Models\Server::findOrFail($binding->serverId)->settings()->orderBy('id')->get();
        $calendarRows = $settings->whereIn('key', ['domains_issue_days', 'domains_due_days']);
        try {
            if ($calendarRows->groupBy('key')->contains(fn ($r) => $r->count() !== 1)) { throw new \DomainException; }
            $timing = BillingCalendar::timing($settings);
        } catch (\Throwable) { throw new \DomainException('price_unconfirmed'); }
        $history = $items->sort(fn ($a, $b) => [(int) $a->invoice_id, (int) $a->id] <=> [(int) $b->invoice_id, (int) $b->id])->unique(fn ($i) => $i->invoice_id.':'.$i->id)->values()->map(fn ($item) => ['invoice_id' => (int) $item->invoice_id, 'invoice_item_id' => (int) $item->id])->all();
        $native = ['user_id' => $target->customerId, 'service_id' => $service->id, 'order_id' => $order->id,
            'product_id' => $l['product']->id, 'annual_plan_id' => $annual->id, 'server_id' => $binding->serverId, 'route_action' => $mapping['action'], 'catalogue_slug' => $l['product']->slug,
            'domain_property_id' => $properties->first()->id, 'domain_property' => $target->name];
        // Raw model attributes are hashed locally; encrypted setting values and native PII never enter evidence.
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
        $stamps['role'] = self::stamp($l['staff']?->role?->getRawOriginal());
        $stamps['owner_properties'] = self::stamp($l['user']->properties->map(fn ($p) => $p->getRawOriginal())->all());
        foreach (['account' => $account, 'tld' => $tld, 'domain' => $domain, 'price' => $lock ? $extension['prices']->firstWhere('id', $retail->id) : \Paymenter\Extensions\Servers\Domains\Models\Price::find($retail->id),
            'server' => $extension['server'] ?? \App\Models\Server::find($binding->serverId)] as $key => $model) { $stamps[$key] = self::stamp($model?->getRawOriginal()); }
        foreach (['settings' => $settings, 'operations' => $ops, 'items' => $items, 'invoices' => $invoices] as $key => $rows) {
            $stamps[$key] = self::stamp($rows->map(fn ($r) => $r->getRawOriginal())->all());
        }
        $stamps['peer_sources'] = self::stamp($peerStamps);
        $stamps['departed_history'] = self::stamp($departureStamps);
        $stamps['site'] = self::stamp(config('app.url'));
        return ['binding' => $binding, 'domain_id' => $domain?->id, 'native_identity' => $native, 'suffix' => $tld->tld,
            'existing_do_not_renew' => $l['cancel']->contains('service_id', $service->id) || (bool) ($domain?->renewal_policy['renewals_stopped'] ?? false), 'expected_provider_id' => $domain?->provider_domain_id,
            'expected_expiry' => $sourceExpiry, 'stamps' => $stamps,
            'prior_generation' => $domain?->authority_generation ?? 0, 'prior_revision' => $domain?->confirmed_revision ?? 0,
            'retail' => ['price_id' => $retail->id, 'revision' => $retail->revision, 'annual_net' => $retail->retail, 'annual_gross' => $gross, 'currency' => 'USD', 'tax_basis' => 'native_exclusive_once', 'tax_digest' => $stamps['tax'], 'retained' => $retail->retained, 'staff_alert' => $retail->staffAlert],
            'calendar_timing' => $timing, 'history_link_ids' => $history,
            'history_review' => $invoices->map(fn ($i) => ['invoice_id' => (int) $i->id, 'status' => $i->status])->all()];
    }
    /** Isolation relies on the saved departure, never the former owner's invoices, credit or returns.
     * Only operation identity and terminal state are read; late receipt bookkeeping cannot revoke this proof. */
    private static function departed(Domain $domain, Target $target, ?HoldingIdentityLock $lock): string
    {
        if (!DepartureProof::verified($domain) || (int) $domain->service_id === $target->serviceId) { throw new \DomainException('competing_holding'); }
        $ops = Operation::where(fn ($q) => $q->where('domain_id', $domain->id)->orWhere('service_id', $domain->service_id))
            ->orderBy('id')->limit(101)->when($lock, fn ($q) => $q->lockForUpdate())->get(['id', 'domain_id', 'service_id', 'server_id',
                'registrar_key', 'account_fingerprint', 'authority_generation', 'action', 'state', 'completed_at', 'lease_expires_at']);
        if ($ops->count() > 100 || $ops->contains(fn ($op) => (int) $op->domain_id !== (int) $domain->id || (int) $op->service_id !== (int) $domain->service_id
            || (int) $op->server_id !== (int) $domain->server_id || $op->registrar_key !== $domain->registrar_key
            || $op->account_fingerprint !== $domain->account_fingerprint || $op->authority_generation < 1
            || $op->authority_generation > $domain->authority_generation || $op->lease_expires_at !== null
            || !in_array($op->state, ['succeeded', 'rejected', 'disposed', 'cancelled'], true)
            || ($op->state === 'succeeded' && $op->completed_at === null))) { throw new \DomainException('competing_holding'); }
        return self::stamp([$domain->renewal_policy['departure'], $ops->map(fn ($op) => $op->getRawOriginal())->all()]);
    }
    public static function stamp(mixed $value): string { return hash('sha256', json_encode($value, JSON_THROW_ON_ERROR)); }
}
