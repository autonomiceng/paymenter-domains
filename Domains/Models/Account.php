<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class Account extends Model
{
    use InvalidatesStorefront;

    private static int $bindingWriteDepth = 0;

    protected $table = 'domains_accounts';
    protected $guarded = [];
    public const AUTHORITY_COLUMNS = ['id', 'server_id', 'registrar_key', 'account_fingerprint', 'identity_fingerprint',
        'environment', 'stable_identity', 'profile_index_key', 'live_site', 'processing_enabled', 'created_at', 'updated_at',
        'catalogue_defaults', 'balance_observation'];
    private const CHECKPOINT = ['offer_work', 'offer_claim', 'offer_lease', 'offer_feed_tried_at', 'offer_feed_succeeded_at',
        'offer_feed_failed_at', 'offer_feed_failure'];
    protected $hidden = ['profile_index_key', 'account_fingerprint', 'stable_identity', 'identity_fingerprint', 'live_site', 'catalogue_defaults', 'balance_observation', ...self::CHECKPOINT];
    protected $casts = ['profile_index_key' => 'encrypted', 'stable_identity' => 'encrypted', 'processing_enabled' => 'boolean', 'balance_observation' => 'array'];

    /** Repair rotation metadata from retained membership, without admitting reads. */
    public static function enrollObservationTurns(?int $server = null): void
    {
        $queue = DB::table('domains_observation_queues');
        $missing = DB::table('domains_accounts')->whereNotIn('server_id', (clone $queue)->select('server_id'));
        if ($server !== null) { $missing->where('server_id', $server); }
        $rows = $missing->orderBy('server_id')->limit(8)->get(['server_id', 'account_fingerprint']);
        $queue->insertOrIgnore($rows->map(static fn ($row): array => (array) $row)->all());
    }

    public function authorityStampAttributes(): array
    { return array_diff_key($this->getRawOriginal(), array_fill_keys([...self::CHECKPOINT, 'balance_observation', 'updated_at'], true)); }

    /** @internal AccountBindings only, after provider verification, explicit OTE enrollment or site/processing guards.
     * This narrow synchronous scope is not exposed through native forms or mass assignment.
     */
    public static function withVerifiedBindingWrite(#[\SensitiveParameter] \Closure $write): mixed
    {
        self::$bindingWriteDepth++;
        try { return $write(); }
        finally { self::$bindingWriteDepth--; }
    }

    protected static function booted(): void
    {
        static::creating(static function (self $account): void {
            if (self::$bindingWriteDepth === 0) { throw new \DomainException('Account creation requires verified binding service.'); }
            $server = \App\Models\Server::find($account->server_id);
            if (!$server || $server->extension !== 'Domains' || !$server->enabled) {
                throw new \DomainException('Account requires an enabled native Domains server.');
            }
            if(\Paymenter\Extensions\Servers\Domains\Services\NameSiloSandbox::enrolled($account)
                &&($account->registrar_key!=='namesilo'||$account->environment!=='test')){throw new \DomainException('Sandbox enrollment cannot leave OTE.');}
            $account->profile_index_key = bin2hex(random_bytes(32));
            $account->stable_identity = \Paymenter\Extensions\Servers\Domains\Data\AccountBinding::canonicalIdentity($account->registrar_key, $account->stable_identity);
            $binding = new \Paymenter\Extensions\Servers\Domains\Data\AccountBinding($account->registrar_key,
                (int) $account->server_id, \Paymenter\Extensions\Servers\Domains\Data\Environment::from($account->environment), $account->stable_identity);
            $account->account_fingerprint = $binding->fingerprint;
            $account->identity_fingerprint = hash('sha256', json_encode([$account->registrar_key, $account->environment, $account->stable_identity], JSON_THROW_ON_ERROR));
            if ($account->processing_enabled || $account->live_site !== null) { throw new \DomainException('New account processing and live site must start disabled.'); }
        });
        static::updating(static function (self $account): void {
            if (self::$bindingWriteDepth === 0 && $account->isDirty(['live_site', 'processing_enabled'])) {
                throw new \DomainException('Account site and processing require the binding service.');
            }
            if ($account->isDirty(['id', 'server_id', 'registrar_key', 'environment', 'stable_identity', 'account_fingerprint', 'identity_fingerprint', 'profile_index_key'])
                || ($account->getOriginal('live_site') !== null && $account->isDirty('live_site'))) {
                throw new \DomainException('Registrar account and live site binding are immutable.');
            }
        });
        static::deleting(static function (): never { throw new \DomainException('Registrar account bindings are retained.'); });
    }
}
