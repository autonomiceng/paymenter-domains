<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Support;
use Illuminate\Support\HtmlString;
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Staff\Access\AccountPageReads;
/** Decides whether a record is seeded demo data. Demo records keep their real status, Missing values and actions;
 * they only gain the Demo tag after their name. Markers are the ones the offline demo seed writes. */
final class DemoData
{
    public const TOOLTIP = 'Demo data. Seeded for testing. Nothing is sent to a registrar and no money moves.';
    /** Shared by domains of every request type and by test registrar accounts, so it names no operation. Registrar test mode is not a billing safeguard: its domains are priced and invoiced like any other. */
    public const TEST_TOOLTIP = 'Registrar test environment. Nothing is real at the registrar, but invoices are still real, and paying one charges you.';
    /** The same tag while the site's Test mode tag says payments are test payments, in that tag's words. */
    public const TEST_PAYMENTS_TOOLTIP = 'Registrar test environment. Nothing is real at the registrar. Payments are test payments and nothing real is charged.';
    public const BANNER = 'Test system. Records tagged Demo are seeded examples.';
    public const ACCOUNTS = ['enom' => 'demo-enom', 'namesilo' => 'demo-namesilo'];
    // Exact prior identities remain readable; new seeds use ACCOUNTS.
    private const LEGACY_ACCOUNT_DIGESTS = [
        'enom' => '2ae8d6b65218901fdcaec38a725a9a79412852e9c96b5183f583a7d6858db828',
        'namesilo' => 'b0dce7e4120b7a3e71c57aa7c3d8870af8129535efd0961c5deb28291b507465',
    ];
    private const MARKER = 'offline_demo';
    public static function is(mixed $model): bool
    {
        if ($model instanceof Domain) {
            try { return ($model->snapshot[self::MARKER] ?? null) === true; }
            catch (\Illuminate\Contracts\Encryption\DecryptException) { return false; }
        }
        return match (true) {
            $model instanceof Operation => ($model->policy[self::MARKER] ?? null) === true || $model->funding_basis === self::MARKER,
            $model instanceof Account => self::account($model),
            default => false,
        };
    }
    private static function account(Account $account): bool
    {
        try {
            $key=$account->registrar_key;$identity=$account->stable_identity;
            return isset(self::ACCOUNTS[$key]) && ($identity === self::ACCOUNTS[$key]
                || (is_string($identity) && hash('sha256',$identity) === self::LEGACY_ACCOUNT_DIGESTS[$key]));
        }
        catch(\Throwable){return false;}
    }
    /** True while a seeded demo registrar account exists. Accounts are few, so each is checked directly. */
    public static function present(): bool
    {
        return Account::query()->whereIn('registrar_key', array_keys(self::ACCOUNTS))->get()->contains(static fn (Account $a): bool => self::is($a));
    }
    /** A domain on a paused demo registrar account: nothing syncs, so its synced values are Missing. Pass the account when it is loaded. */
    public static function syncPaused(Domain $domain, ?Account $account = null): bool
    {
        if (!self::is($domain)) { return false; }
        $account ??= AccountPageReads::get(__METHOD__, $domain->server_id.'|'.$domain->registrar_key.'|'.$domain->account_fingerprint, static fn () => Account::where('server_id', $domain->server_id)
            ->where('registrar_key', $domain->registrar_key)->where('account_fingerprint', $domain->account_fingerprint)->first());
        return $account !== null && self::paused($account);
    }
    /** The one demo-paused rule, for client and staff pages: the demo runtime skips the demo Enom account while Enom runs
     * in Test mode or real Enom writes are on. */
    public static function paused(Account $account): bool
    {
        return self::is($account) && $account->registrar_key === 'enom' && (config('domains.enom_identity.environment') === 'test'
            || config('domains.enom_writes.registration') === true || config('domains.enom_writes.renewal') === true);
    }
    /** The Test tag's words. Invoices read as real unless the site says its payments are test payments, so the tag never
     * says nothing is charged where a real charge can happen. A site with its own Test mode tag sets domains.test_payments
     * to true or to a callable returning true, as it sets domains.support_url; Domains reads only that setting. */
    public static function testTooltip(): string
    {
        return self::testPayments() ? self::TEST_PAYMENTS_TOOLTIP : self::TEST_TOOLTIP;
    }
    public static function testPayments(): bool
    {
        $test = config('domains.test_payments');
        try { $test = is_callable($test) ? $test() : $test; } catch (\Throwable) { $test = false; }
        return $test === true;
    }
    /** A theme with its own store-wide Test tag can supply the customer item view. Without that view
     * the registrar catalogue still decides which tags and banner to show, even with test payments. */
    public static function tagView(): ?string
    {
        $view = config('domains.demo_tag_view');
        return is_string($view) && view()->exists($view) ? $view : null;
    }
    /** $store: the store's Test mode (Storefront::testMode). The default partial shows a Test tag only where the item
     * differs from it (Storefront::differs); a host tag view applies its own store rule. */
    public static function tag(bool $inline = false, bool $test = false, bool|string $store = false): HtmlString
    {
        return new HtmlString(view('domains::partials.demo-tag', ['inline' => $inline, 'test' => $test, 'store' => $store])->render());
    }
    /** Tag after a customer domain name: Demo for seeded data, else Test for a registrar test-mode registration, else nothing. */
    public static function label(bool $demo, bool $test, bool $inline = false, bool|string $store = false): HtmlString
    {
        return $demo || $test ? self::tag($inline, !$demo, $store) : new HtmlString('');
    }
}
