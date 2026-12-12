<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Identity;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SettingsInventory;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\CanonicalName;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Services\{HoldingNativeMarkersUnavailable, NativeCatalogue};

/** One structural identity from the already locked native prefix. Never acquisition proof. */
final class HoldingNativeIdentity
{
    public const AUTHORITY_CHANGED='Holding native authority changed.';
    public const MARKERS_CHANGED='Holding product markers changed.';
    public static function capture(Domain $d, array $n, \Paymenter\Extensions\Servers\Domains\Models\Tld $tld): array
    {
        $s = $n['service']; $p = $n['product']; $plan = $n['plan'];
        $order = $n['orders']->firstWhere('id', $s->order_id);
        $props = $n['properties']->where('key', 'domain'); $m = $n['markers'];
        foreach (SettingsInventory::MARKERS as $key) {
            if ($m->where('key', $key)->count() !== 1) { throw new HoldingNativeMarkersUnavailable(self::MARKERS_CHANGED); }
        }
        $action = $m->where('key', SettingsInventory::ACTION)->first()->value;
        $tldId = $m->where('key', SettingsInventory::TLD_ID)->first()->value;
        $name = CanonicalName::parse($d->domain, [$d->tld]);
        if (!$order || (int) $order->user_id !== (int) $d->user_id || (int) $s->user_id !== (int) $d->user_id
            || (int) $n['user']->id !== (int) $d->user_id || (int) $s->id !== (int) $d->service_id
            || $s->currency_code !== 'USD' || (string) $s->quantity !== '1' || $s->expires_at !== null
            || (int) $p->server_id !== (int) $d->server_id || $name['domain'] !== $d->domain
            || $plan->priceable_type !== $p->getMorphClass() || (int) $plan->priceable_id !== (int) $p->id
            || $plan->type !== 'recurring' || $plan->billing_unit !== 'year' || (int) $plan->billing_period !== 1
            || !$p->hidden || $p->allow_quantity !== 'separated' || !in_array($action, ['register', 'transfer'], true)
            || $tldId !== (string) $tld->id || (int) $tld->server_id !== (int) $d->server_id
            || $tld->tld !== $d->tld || $tld->registrar_key !== $d->registrar_key || $tld->account_fingerprint !== $d->account_fingerprint
            || $p->slug !== NativeCatalogue::slug($tld, $action)
            || $n['configs']->isNotEmpty() || $n['upgrades']->isNotEmpty() || $n['links']->isNotEmpty()
            || $props->count() !== 1 || $props->first()->value !== $d->domain) { throw new \DomainException(self::AUTHORITY_CHANGED); }
        foreach ([SettingsInventory::CATALOGUE => '1', SettingsInventory::TLD_ID => $tldId, SettingsInventory::ACTION => $action, SettingsInventory::REGISTRAR => $d->registrar_key] as $key => $value) {
            $rows = $m->where('key', $key);
            if ($rows->count() !== 1 || $rows->first()->value !== $value || $rows->first()->encrypted || $rows->first()->type !== 'string') {
                throw new \DomainException(self::MARKERS_CHANGED);
            }
        }
        return ['user_id' => (int) $s->user_id, 'service_id' => (int) $s->id, 'order_id' => (int) $s->order_id,
            'product_id' => (int) $p->id, 'annual_plan_id' => (int) $plan->id, 'server_id' => (int) $d->server_id,
            'route_action' => $action, 'catalogue_slug' => $p->slug, 'domain_property_id' => (int) $props->first()->id,
            'domain_property' => $d->domain];
    }
}
