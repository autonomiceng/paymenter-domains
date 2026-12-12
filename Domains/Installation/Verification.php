<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Installation;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SettingsInventory;

use App\Models\Setting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Migrations\Migrator;

/** Full table verification and its derived record, which lets order paths skip a repeat check of unchanged schema. */
final class Verification
{
    public const KEY = SettingsInventory::SCHEMA_VERIFIED;
    public const PAUSED = 'Ordering is paused for maintenance. Please try again in a few minutes.';
    public const PAUSED_STAFF = 'Orders are paused because a Domains database step is not recorded. Upload the Domains package again to finish the upgrade; if that refuses, restore the backup taken before it.';

    /** Package identity and repaired physical shape from the last complete check in this process, before its migration was recorded. */
    private static ?array $checked = null;

    public static function run(): void
    {
        self::check();
        self::finish();
    }

    /**
     * Check and repair every table of the current shape, or of the shape the recorded $history leaves, without
     * recording success. The baseline migration and the installer's upgrade call this before Laravel records more.
     */
    public static function check(?string $version = null, ?array $history = null): void
    {
        // Invalidate first: a failed explicit check must not leave an older success usable.
        self::$checked = null; self::record()->delete();
        // Read before the check, or keep the identity a schema-only retry already checked: a later swap then fails current().
        $version ??= Registry::version();
        $shape = $history === null ? Registry::current() : Registry::shape($history);
        if (Registry::tables() !== array_keys($shape)) {
            throw new \RuntimeException('Retained Domains table inventory differs from the installed schema.');
        }
        SchemaVerifier::batch(static function () use ($shape): void { foreach ($shape as $table => $schema) { $schema::verifyTable($table); } });
        // Only a check of the current shape can stand for the record finish() writes.
        if ($shape === Registry::current()) { self::$checked = ['version'=>$version, 'schema'=>SchemaVerifier::fingerprint()]; }
    }

    /** Record exactly what the full check saw; an unchecked or changed shape takes the full check first. */
    public static function finish(): void
    {
        $live = self::live();
        if (self::$checked !== null && self::$checked['version'] !== $live['version']) {
            // Schema classes loaded before a package swap cannot check the new package; leave no record so a fresh request does.
            self::$checked = null;
            throw new \RuntimeException('The Domains package changed during verification. Verify the installation again.');
        }
        if (self::$checked === null || self::$checked['schema'] !== $live['schema']) { self::check(self::$checked['version'] ?? null); }
        $checked = self::$checked; self::$checked = null; self::record()->delete();
        self::record()->create(['key'=>self::KEY,'settingable_type'=>null,'settingable_id'=>null,
            'type'=>'string','encrypted'=>false,'value'=>self::state($checked)]);
    }

    /** True only while the single record matches this package, migration history and physical schema. */
    public static function current(): bool
    {
        $records = self::record()->get();
        if ($records->count() !== 1) { return false; }
        try { return $records->sole()->value === self::state(self::live()); }
        catch (\RuntimeException) { return false; } // A failed metadata read or missing migration takes the full refusal path.
    }

    public static function forOrders(): void
    {
        if (!self::current()) { self::run(); }
    }

    /** True once every migration of this package is recorded. One read and no schema work, so order admission can call it. */
    public static function recorded(): bool
    { return self::domains(app(Migrator::class)->getRepository()->getRan()) === array_keys(Registry::migrations()); }

    /** @return list<string> */
    private static function domains(array $ran): array
    { sort($ran); return array_values(array_filter($ran, static fn ($name) => str_contains(strtolower($name), 'domains'))); }

    private static function record(): Builder
    { return Setting::whereNull('settingable_type')->whereNull('settingable_id')->where('key', self::KEY); }

    /** @return array{version: string, schema: string} */
    private static function live(): array
    { return ['version'=>Registry::version(), 'schema'=>SchemaVerifier::fingerprint()]; }

    /** @param array{version: string, schema: string} $checked */
    private static function state(array $checked): string
    {
        $ran = app(Migrator::class)->getRepository()->getRan(); sort($ran);
        if (self::domains($ran) !== array_keys(Registry::migrations())) {
            throw new \RuntimeException('Retained Domains migration history is incomplete.');
        }
        return json_encode(['version'=>$checked['version'],'migrations'=>$ran,'schema'=>$checked['schema']], JSON_THROW_ON_ERROR);
    }
}
