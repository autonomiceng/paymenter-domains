<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Data;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SettingsInventory;

use App\Models\Server;
use Illuminate\Support\Collection;
use Paymenter\Extensions\Servers\Domains\Catalogue\Cost;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\PriceSource;
use Paymenter\Extensions\Servers\Domains\Services\StorefrontCatalogueCache;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview;

/** One per-account age policy for bulk observations; metadata and order quotes keep independent ages. */
final readonly class CatalogueFreshness
{
    public const KEY = SettingsInventory::PRICE_FRESHNESS;
    public function __construct(public int $hours = SettingsInventory::SERVER[self::KEY]['default'])
    { if ($hours < 24 || $hours > 168) { throw new \InvalidArgumentException('Enter 24 to 168 hours.'); } }
    public function maxAge(): int { return $this->hours * 3600; }
    public static function forAccount(int $server): self
    {
        return self::forAccounts([$server])[$server];
    }
    public static function readableForAccount(int $server): ?self
    {
        return self::forAccounts([$server], omitInvalid: true)[$server] ?? null;
    }
    /** A review may omit invalid accounts to refuse just the rows that use them. */
    public static function forAccounts(array $servers, bool $lock = false, bool $omitInvalid = false): array
    {
        $rows = \App\Models\Setting::where('settingable_type', (new Server)->getMorphClass())
            ->whereIn('settingable_id', $servers)->where('key', self::KEY)
            ->when($lock, static fn ($q) => $q->orderBy('id')->lockForUpdate())->get()->groupBy('settingable_id');
        $out = [];
        foreach ($servers as $server) {
            try { $out[$server] = self::fromRows($rows[$server] ?? collect()); }
            catch (\DomainException|\InvalidArgumentException $error) {
                if (!$omitInvalid) { throw $error; }
            }
        }
        return $out;
    }
    private static function fromRows(Collection $rows): self
    {
        if ($rows->isEmpty()) { return new self; }
        if ($rows->count() > 1) { throw new \DomainException('Duplicate price freshness setting.'); }
        $setting = $rows->first();
        // The native integer cast can turn a malformed saved value into an apparently valid age.
        $value = $setting->encrypted ? $setting->value : $setting->getRawOriginal('value');
        $hours = filter_var($value, FILTER_VALIDATE_INT);
        if ($hours === false) { throw new \DomainException('Invalid price freshness setting.'); }
        return new self($hours);
    }
    /** Re-evaluate the saved observation with today's staff policy without redating its source. */
    public function cost(Cost $cost): Cost
    {
        if (!PriceSource::tryFrom($cost->source)?->usesFeedAge()) { return $cost; }
        return new Cost($cost->action, $cost->term, $cost->enabled, $cost->total, $cost->sourceUnit, $cost->source,
            $cost->observedAt, $cost->observedAt->modify('+'.$this->maxAge().' seconds'), $cost->currency, normalized: true);
    }
    /** Saves the hours and returns whether they changed. Only a change ages saved costs differently, so only a change
     * makes the account's offers republish. */
    public static function save(StaffSettingsReview $review, array $data): bool
    {
        $changed = false;
        $review->local(static function () use ($review, $data, &$changed): void {
            if ($review->action !== 'price_freshness' || $review->tldId !== null) { throw new \DomainException('Account freshness review required.'); }
            $hours = filter_var($data['hours'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 24, 'max_range' => 168]]);
            if ($hours === false) { throw new \DomainException('Enter 24 to 168 hours.'); }
            $server = Server::whereKey($review->serverId)->lockForUpdate()->firstOrFail();
            $row = $server->settings()->where('key', self::KEY)->lockForUpdate()->first() ?? $server->settings()->make(['key' => self::KEY]);
            // A saved value that can't be read is replaced, and counts as a change.
            try { $changed = self::forAccounts([$review->serverId], true)[$review->serverId]->hours !== $hours; }
            catch (\DomainException|\InvalidArgumentException) { $changed = true; }
            $row->value = (string) $hours; $row->type = 'integer'; $row->encrypted = false; $row->save();
            if (!$changed) { return; }
            \Paymenter\Extensions\Servers\Domains\Models\Tld::where('server_id', $review->serverId)
                ->increment('catalogue_revision');
            StorefrontCatalogueCache::invalidateAfterCommit();
        });
        return $changed;
    }
}
