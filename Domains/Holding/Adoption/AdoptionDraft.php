<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Adoption;

use App\Models\{Order, Property, Service, User};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\NativeCatalogue;
use Paymenter\Extensions\Servers\Domains\Data\Adoption\{RefusalCode, Review, StaffContext, Target};
use Paymenter\Extensions\Servers\Domains\Models\Tld;
use Paymenter\Extensions\Servers\Domains\Presentation\StaffTime;
use Paymenter\Extensions\Servers\Domains\Money\Native\HoldingNativeLocks;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\CanonicalName;

/** The annual service before Paymenter assigns its three keys. */
final readonly class AdoptionDraft
{
    public function __construct(public array $identity, public string $gross, public ?\DateTimeImmutable $orderedAt = null) {}

    /** A date on the site's calendar. Midnight is never later than the time of import on that day. */
    public static function orderTime(string $date, \DateTimeImmutable $now): ?\DateTimeImmutable
    {
        $day = StaffTime::calendarDay($date, StaffTime::zone());
        if (!$day || $day->format('Y-m-d') !== $date || $day > $now || $day->getTimestamp() < 1) { return null; }
        return $day->setTimezone(now()->getTimezone());
    }

    public static function allowed(?User $actor): bool
    { return $actor?->hasPermission('admin.orders.create') && $actor->hasPermission('admin.services.create'); }

    public static function preview(Target $target, StaffContext $context, NativeCatalogue $catalogue): array
    {
        $staff = HoldingNativeLocks::viewer($context->actorId);
        $user = User::findOrFail($target->customerId);
        $user->setRelation('properties', $user->properties()->orderBy('id')->get());
        $tax = HoldingNativeLocks::tax($user);
        $name = CanonicalName::parse($target->name, [explode('.', $target->name, 2)[1]]);
        $tld = Tld::where(['server_id' => $target->serverId, 'tld' => $name['tld']])->sole();
        $product = $catalogue->product($tld, 'register') ?? throw new \DomainException(Review::MAPPING_UNCONFIRMED);
        $plan = $catalogue->annualPlan($product);
        $markers = $product->settings()->orderBy('id')->get();
        $order = new Order(['user_id' => $user->id, 'currency_code' => 'USD']);
        $service = new Service(['user_id' => $user->id, 'product_id' => $product->id, 'plan_id' => $plan->id,
            'quantity' => 1, 'currency_code' => 'USD', 'status' => 'pending']);
        $rows = compact('staff', 'user', 'tax', 'product', 'plan', 'markers') + [
            'orders' => collect([$order]), 'services' => collect([$service]), 'products' => collect([$product]), 'plans' => collect([$plan]),
            'properties' => collect([new Property(['key' => 'domain', 'value' => $target->name])]),
            'cancel' => collect(), 'configs' => collect(), 'links' => collect(), 'upgrades' => collect(),
        ];
        return compact('rows', 'service', 'order');
    }

    /** Called after user and invoice locks. No provisioning, order mail or billing agreement. */
    public function insert(?User $staff): int
    {
        if (!self::allowed($staff) || DB::transactionLevel() !== 1) { throw new AdoptionRefused(RefusalCode::Permission); }
        $n = $this->identity; $now = now();
        $timestamps = ['created_at' => $now, 'updated_at' => $now];
        $owner = ['user_id' => $n['user_id'], 'currency_code' => 'USD', 'created_at' => $this->orderedAt ?? $now, 'updated_at' => $now];
        $order = DB::table('orders')->insertGetId($owner);
        $service = DB::table('services')->insertGetId($owner + ['order_id' => $order, 'product_id' => $n['product_id'],
            'plan_id' => $n['annual_plan_id'], 'price' => $this->gross, 'quantity' => 1, 'label' => $n['domain_property'], 'status' => 'pending']);
        DB::table('properties')->insert($timestamps + ['model_type' => (new Service)->getMorphClass(), 'model_id' => $service,
            'key' => 'domain', 'value' => $n['domain_property']]);
        return $service;
    }

    /** Locked native validation has checked the new rows. Compare their parent keys and all pre-existing revisions. */
    public static function comparable(array $capture): array
    {
        foreach (['order_id', 'service_id', 'domain_property_id'] as $key) { $capture['native_identity'][$key] = null; }
        unset($capture['stamps']['orders'], $capture['stamps']['services'], $capture['stamps']['properties']);
        return $capture;
    }
}
