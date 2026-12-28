<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Adoption;

use Illuminate\Support\Facades\Cache;
use App\Models\{Server, Service};
use Paymenter\Extensions\Servers\Domains\Holding\Retention\DepartureProof;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\CanonicalName;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SettingsInventory;
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock, InventorySource};
use Paymenter\Extensions\Servers\Domains\Data\{DateEvidence, ExpiryPrecision, RequestBudget, RequestContext, RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain, Tld};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, AccountReadBudget};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer;

/** One complete account or no list. Inventory dates only order the queue. */
final readonly class ImportInventory
{
    public function __construct(private AccountBindings $bindings, private Clock $clock) {}

    public function accounts(): array
    {
        $accounts = Account::orderBy('server_id')->get();
        $names = Server::whereIn('id', $accounts->pluck('server_id'))->pluck('name', 'id');
        return $accounts->mapWithKeys(fn ($a) => [$a->server_id => [
            'label' => ($names[$a->server_id] ?? 'Account #'.$a->server_id).($a->environment === 'test' ? ' (Test)' : ''),
            'environment' => $a->environment,
        ]])->all();
    }

    /** Last complete inventory, for staff only. A local service can be checked even when it was absent from the list. */
    public static function lastCheck(Account $account): ?array
    { return rescue(fn () => Cache::get(self::key($account))); }

    private static function key(Account $account): string
    { return 'domains.import.'.$account->server_id.'.'.$account->account_fingerprint; }

    public function remember(int $server, array $group, array $rows): void
    {
        $listed = []; $blocked = 0;
        foreach ($rows as $name => $row) {
            if (!$row['day']) { continue; }
            if ($row['problem']) { ++$blocked; continue; }
            $listed[hash('sha256', $name)] = true;
        }
        $check = ['count' => isset($group['error']) ? null : count($listed), 'at' => $group['checked'],
            'blocked' => $blocked, 'listed' => $listed];
        rescue(fn () => Cache::forever(self::key(Account::where('server_id', $server)->sole()), $check));
    }

    /** A local confirmation does not make the registrar read any newer. */
    public static function imported(Domain $domain): void
    {
        rescue(function () use ($domain) {
            $account = Account::where('server_id', $domain->server_id)->sole();
            $check = self::lastCheck($account);
            $name = hash('sha256', $domain->domain);
            if (isset($check['listed'][$name])) {
                unset($check['listed'][$name]);
                $check['count'] = count($check['listed']);
                Cache::forever(self::key($account), $check);
            }
        });
    }

    public function scan(int $server): array
    {
        $binding = AccountBindings::binding(Account::where('server_id', $server)->sole());
        try { $this->bindings->requireAdoptionSource($binding->registrarKey); }
        catch (\DomainException|\InvalidArgumentException) { throw new \BadMethodCallException; }
        $budget = new AccountReadBudget($this->clock, AccountReadBudget::SEARCH_AND_BACKGROUND_LIMIT);
        $context = new RequestContext($binding, CallConsumer::Discovery, RequestOrigin::Background, $this->clock->now()->modify('+90 seconds'),
            new RequestBudget(100), $this->clock, $budget, stopOnReadFailure: true);
        $reader = $this->bindings->adoptionReader($binding, $this->clock);
        if (!$reader instanceof InventorySource) { throw new \BadMethodCallException; }
        $names = self::collect($reader, $context);
        $this->bindings->adoptionReader($binding, $this->clock);
        if ($this->clock->now() >= $context->deadline) { throw new \DomainException('Domain list timed out.'); }
        return $names;
    }

    public static function collect(InventorySource $reader, RequestContext $context): array
    {
        $names = []; $total = null; $page = 1;
        do {
            [$count, $rows] = $reader->inventoryPage($page++, $context);
            $total ??= $count;
            if (!is_string($count) || !preg_match('/^(0|[1-9][0-9]{0,5})$/D', $count) || $total !== $count
                || count($rows) !== min(100, (int) $total - count($names))) { throw new \DomainException('Incomplete domain list.'); }
            foreach ($rows as $row) {
                if (!is_string($row['domain'] ?? null) || !is_string($row['expires'] ?? null)) {
                    throw new \DomainException('Missing domain or expiry.');
                }
                $name = strtolower(trim($row['domain']));
                if (str_ends_with($name, '.')) { $name = substr($name, 0, -1); }
                if (!str_contains($name, '.') || !filter_var($name, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || isset($names[$name])) {
                    throw new \DomainException('Invalid or repeated domain.');
                }
                $names[$name] = (new DateEvidence($row['expires'], ExpiryPrecision::Date, 'inventory'))->value;
            }
        } while (count($names) < (int) $total);
        asort($names);
        return $names;
    }

    /** Compare all accounts together. A local service remains reachable when its registrar list fails. */
    public function unmatched(array $accounts): array
    {
        $claims = $held = $services = $ended = $prices = [];
        foreach ($accounts as $server => $group) {
            foreach ($group['names'] ?? [] as $name => $day) { $claims[$group['environment']][$name][] = $server; }
        }
        foreach (Tld::whereIn('server_id', array_keys($accounts))->select(['server_id', 'tld', 'catalogue_retained_annual_retail'])->cursor() as $tld) {
            $prices[$tld->server_id][$tld->tld] = (float) $tld->catalogue_retained_annual_retail > 0;
        }
        foreach (Domain::select(['id', 'domain', 'status', 'provenance', 'reservation_name', 'service_id', 'server_id',
            'user_id', 'registrar_key', 'account_fingerprint', 'authority_generation', 'renewal_policy'])->cursor() as $domain) {
            if (DepartureProof::verified($domain)) { $ended[$domain->service_id] = true; continue; }
            $held[$domain->domain][] = [$domain->server_id, $domain->service_id, $domain->adoptionPending()];
        }
        $local = Service::select(['id', 'product_id', 'user_id', 'status'])->whereHas('product.settings', fn ($q) => $q->whereIn('key', SettingsInventory::MARKERS))
            ->whereHas('properties', fn ($q) => $q->where('key', 'domain'))
            ->with(['product:id,server_id', 'properties' => fn ($q) => $q->where('key', 'domain')]);
        foreach ($local->lazyById() as $service) {
            if (isset($ended[$service->id])) { continue; }
            $server = $service->product->server_id;
            $eligible = in_array($service->status, AdoptionMapping::SERVICE_STATUSES, true);
            foreach ($service->properties as $property) {
                try { $name = CanonicalName::normalize($property->value); } catch (\InvalidArgumentException) { continue; }
                $services[$name][] = [$server, $service->id, $service->user_id, $eligible];
                // All services compete, but only an unlisted name needs a local row.
                if ($eligible && isset($accounts[$server]) && !isset($claims[$accounts[$server]['environment']][$name])) {
                    $accounts[$server]['names'][$name] = null;
                }
            }
        }
        $rows = [];
        foreach ($accounts as $server => $group) {
            foreach ($group['names'] ?? [] as $name => $day) {
                $holdings = $held[$name] ?? []; $matches = $services[$name] ?? [];
                [$heldAt, $heldService, $pending] = $holdings[0] ?? [null, null, false];
                [$localServer, $service, $customer, $eligible] = $matches[0] ?? [null, null, null, false];
                if ($heldAt === $server && !$pending) { continue; }
                $suffix = explode('.', $name, 2)[1];
                $problem = match (true) {
                    count($claims[$group['environment']][$name] ?? []) > 1 => 'Two registrar accounts list this domain. Check which account holds it.',
                    count($matches) > 1, count($holdings) > 1, $heldAt && ($heldAt !== $server || $heldService !== $service),
                    $service && (!$eligible || $localServer !== $server) => 'Check the existing domain and service before importing this name.',
                    !isset($prices[$server][$suffix]) => 'Add the TLD under TLDs & pricing.',
                    !$prices[$server][$suffix] => 'Save an annual renewal price under TLDs & pricing.',
                    default => null,
                };
                try { CanonicalName::parse($name, [$suffix]); }
                catch (\InvalidArgumentException) { $problem = 'Not supported by this registrar.'; }
                $rows[$server][$name] = ['day' => $day, 'problem' => $problem, 'service' => $service, 'customer' => $customer];
            }
        }
        return $rows;
    }
}
