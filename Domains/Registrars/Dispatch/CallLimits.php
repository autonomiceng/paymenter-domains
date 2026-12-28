<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Dispatch;

use App\Models\{Server, Setting};
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Environment};
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\{SettingsInventory, StaffSettingsReview};

/** The call limits staff set for an account: search's share of the day for every registrar, and the day's and the minute's
 * calls where RegistrarProfile::$editableCallLimits says so. The other shares are fixed (CallConsumer). */
final class CallLimits
{
    /** Percent of the day's calls at which search stops, until staff save another. */
    public const SEARCH = 40;
    /** Anyone can search, so its share stays below a signed-in customer's cart. Checkout, renewals and paid orders keep the rest. */
    public const SEARCH_MAX = 70;
    private const KEY = SettingsInventory::SEARCH_SHARE;

    /** A saved value that is not a share reads as the default. */
    public static function search(int $server): int
    {
        $saved = Setting::where(['settingable_type' => (new Server)->getMorphClass(), 'settingable_id' => $server, 'key' => self::KEY])->first()?->value;
        return self::share($saved) ?? self::SEARCH;
    }

    /** For a call that knows only its login. One that no account holds yet has nothing saved. */
    public static function loginSearch(string $registrar, #[\SensitiveParameter] string $identity, Environment $environment): int
    {
        $server = Account::where('identity_fingerprint', Account::identity($registrar, $environment->value, AccountBinding::canonicalIdentity($registrar, $identity)))->value('server_id');
        return $server === null ? self::SEARCH : self::search((int) $server);
    }

    /** The calls of the day at which search stops. $share is one that is not saved yet. */
    public static function searchStops(int $daily, int $server, ?int $share = null): int
    { return CallConsumer::Storefront->limit($daily, static fn (): int => $share ?? self::search($server)); }

    public static function share(mixed $value): ?int
    {
        $share = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => self::SEARCH_MAX]]);
        return $share === false ? null : $share;
    }

    /** Search's share stays out of the account's call_limits: the version before it refuses a key it doesn't know there and stops every call. */
    public static function save(StaffSettingsReview $review, array $data): void
    {
        $review->local(static function () use ($review, $data): void {
            if ($review->action !== 'call_limits' || $review->tldId !== null) { throw new \DomainException('Account call limit review required.'); }
            $account = Account::where('server_id', $review->serverId)->sole();
            $search = self::saveSearch($review->serverId, $data);
            if (!RegistrarRegistry::saveCallLimits($account, $data) && !$search) { throw new \DomainException('Call limits unchanged.'); }
        });
    }

    private static function saveSearch(int $server, array $data): bool
    {
        if (!array_key_exists('search', $data)) { return false; }
        $share = self::share($data['search']) ?? throw new \DomainException('Enter a whole number from 1 to '.self::SEARCH_MAX.' for domain search.');
        if ($share === self::search($server)) { return false; }
        $settings = Server::whereKey($server)->lockForUpdate()->firstOrFail()->settings();
        if ($share === self::SEARCH) { $settings->where('key', self::KEY)->delete(); }
        else { $settings->updateOrCreate(['key' => self::KEY], ['value' => (string) $share, 'type' => 'string', 'encrypted' => false]); }
        return true;
    }
}
