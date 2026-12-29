<?php
// Adapted from Enom d2c55e2 Models/Domain.php; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

namespace Paymenter\Extensions\Servers\Domains\Models;

use App\Models\Service;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Holding\HoldingWriter;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingIdentityLock;

class Domain extends Model
{
    use HasAccountBinding, DecodesStoredValuesOnce;

    /** Registered and kept here. Expired and redemption are read from the expiry date and the registrar's reply, never saved as a status. */
    public const REGISTERED = ['active'];
    /** Ordered, not yet confirmed at the registrar. */
    public const PENDING = ['registration_pending', 'transfer_pending'];

    /** Whether this is the registrar account the domain was registered with, and not another one on its server. */
    public function registeredWith(?Account $account): bool
    {
        return $account !== null && (int) $account->server_id === (int) $this->server_id
            && $account->registrar_key === $this->registrar_key && $account->account_fingerprint === $this->account_fingerprint;
    }

    private bool $attachingAdoption = false;
    private bool $savingAdoption = false;

    protected $table = 'domains_domains';
    protected $guarded = [];
    protected $hidden = ['account_fingerprint', 'snapshot', 'renewal_policy', 'observation', 'provider_domain_id', 'reservation_name'];
    protected $attributes = ['billing_managed' => true, 'price_mode' => 'standard'];

    protected $casts = ['provider_expires_at' => 'immutable_date', 'snapshot' => 'encrypted:array', 'last_synced_at' => 'immutable_datetime',
        'billing_managed' => 'boolean', 'renewal_policy' => 'encrypted:array', 'observation' => 'encrypted:array',
        'authority_generation' => 'integer', 'confirmed_revision' => 'integer'];

    protected static function booted(): void
    {
        static::saving(static function (self $domain): void {
            foreach (array_keys($domain->getAttributes()) as $key) {
                if ($key !== strtolower($key)) { throw new \DomainException('Domain attributes require canonical names.'); }
            }
        });
        static::creating(static function (self $domain): void {
            if ($domain->provenance === 'adopted' || isset($domain->snapshot['holding'])) { throw new \DomainException('Adoption requires locked attachment.'); }
            if ($domain->provenance !== null && !in_array($domain->provenance, ['purchased', 'adopted', 'adoption_pending'], true)) { throw new \InvalidArgumentException('Unknown holding provenance.'); }
            if ($domain->adoptionPending()) { throw new \DomainException('Pending holdings require reviewed conversion.'); }
            $name = \Paymenter\Extensions\Servers\Domains\Registrars\Contract\CanonicalName::parse($domain->domain, [$domain->tld]);
            if ($domain->sld !== $name['sld']) { throw new \InvalidArgumentException('Domain label mismatch.'); }
            $domain->domain = $name['domain'];
            $domain->reservation_name = $name['domain'];
            $domain->authority_generation ??= 1;
            if ($domain->authority_generation < 1) { throw new \InvalidArgumentException('New holdings require a positive generation.'); }
        });
        static::deleting(static function (): void { throw new \DomainException('Domain ledger rows are retained.'); });
        static::updating(static function (self $domain): void {
            // A stale model must not erase proof attached by another committed writer.
            $current = self::whereKey($domain->getRawOriginal('id'))->lockForUpdate()->firstOrFail();
            if (!$domain->attachingAdoption && $domain->isDirty('snapshot')
                && (($domain->snapshot['holding'] ?? null) !== ($current->snapshot['holding'] ?? null)
                    || ($current->snapshot['checkout'] ?? null) !== ($domain->snapshot['checkout'] ?? null))) {
                throw new \DomainException('Current holding identity is frozen.');
            }
            if (!$domain->attachingAdoption && ($domain->snapshot['holding'] ?? null) !== (($domain->getOriginal('snapshot') ?? [])['holding'] ?? null)) { throw new \DomainException('Original holding adoption is frozen.'); }
            if (!$domain->attachingAdoption && ($domain->isDirty('provenance') || (($domain->adoptionPending() || $domain->getRawOriginal('status') === 'adoption_pending' || $domain->getRawOriginal('provenance') === 'adoption_pending') && $domain->isDirty(['status', 'billing_managed', 'provider_expires_at', 'confirmed_revision', 'renewal_policy'])))) { throw new \DomainException('Holding provenance requires verified adoption.'); }
            // Departure is terminal; its record is written once, together with the status, and a stale save cannot erase it.
            $departure = fn ($policy) => is_array($policy) ? ($policy['departure'] ?? null) : null;
            if ($current->status === 'departed' && ($domain->status !== 'departed' || $departure($domain->renewal_policy) !== $departure($current->renewal_policy))) { throw new \DomainException('Departed holdings are retained.'); }
            if ($current->status !== 'departed' && ($domain->status === 'departed') !== ($departure($domain->renewal_policy) !== null)) { throw new \DomainException('Departure requires its confirmation record.'); }
            if ($domain->getRawOriginal('provenance') === 'adopted' && isset($domain->snapshot['checkout'])) { throw new \DomainException('Adoption is not checkout evidence.'); }
            $checkout = ($domain->getOriginal('snapshot') ?? [])['checkout'] ?? null;
            if ($checkout !== null && ($domain->snapshot['checkout'] ?? null) !== $checkout) { throw new \DomainException('Domain checkout evidence is frozen.'); }
            if (!$domain->attachingAdoption && $domain->isDirty('authority_generation')) { throw new \DomainException('Domain generation requires verified adoption.'); }
            if ($domain->isDirty(['id', 'domain', 'sld', 'tld', 'reservation_name', 'server_id', 'registrar_key', 'account_fingerprint', 'service_id', 'user_id'])) {
                throw new \DomainException('Domain identity and reservation require the reservation service.');
            }
        });
    }

    public function save(array $options = [])
    {
        if (!$this->exists) {
            return DB::transaction(function () use ($options) {
                $saved = parent::save($options);
                if ($saved) {
                    $created = self::findOrFail($this->getKey());
                    if ($created->provenance === 'adopted' || isset($created->snapshot['holding']) || $created->adoptionPending()) {
                        throw new \DomainException('Adoption requires locked attachment.');
                    }
                }
                return $saved;
            });
        }
        if ($this->savingAdoption) { throw new \LogicException('Nested adoption write refused.'); }
        // The savepoint includes late public callbacks, even when a caller catches refusal.
        return DB::transaction(function () use ($options) {
            $before = self::whereKey($this->getRawOriginal('id'))->lockForUpdate()->firstOrFail();
            $fields = ['id', 'domain', 'sld', 'tld', 'reservation_name', 'server_id', 'registrar_key',
                'account_fingerprint', 'service_id', 'user_id', 'authority_generation', 'provenance'];
            $expected = [];
            foreach ($fields as $field) { $expected[$field] = $this->attachingAdoption ? $this->$field : $before->$field; }
            $proof = $this->attachingAdoption ? $this->snapshot : $before->snapshot;
            $projection = $this->attachingAdoption ? ['status' => $this->status, 'billing_managed' => $this->billing_managed, 'price_mode' => $before->price_mode,
                'confirmed_revision' => $this->confirmed_revision, 'provider_domain_id' => $this->provider_domain_id,
                'expiry' => $this->provider_expires_at?->format('Y-m-d'), 'renewal_policy' => $this->renewal_policy] : null;
            $this->savingAdoption = $this->attachingAdoption;
            try {
                $saved = parent::save($options); $after = $before->fresh();
                foreach ($expected as $field => $value) {
                    if ($after->$field !== $value) { throw new \DomainException('Retained holding identity changed during save.'); }
                }
                foreach (['holding', 'checkout'] as $key) {
                    if (($after->snapshot[$key] ?? null) !== ($proof[$key] ?? null)) { throw new \DomainException('Retained holding proof changed during save.'); }
                }
                if ($projection !== null && $projection !== ['status' => $after->status, 'billing_managed' => $after->billing_managed, 'price_mode' => $after->price_mode,
                    'confirmed_revision' => $after->confirmed_revision, 'provider_domain_id' => $after->provider_domain_id,
                    'expiry' => $after->provider_expires_at?->format('Y-m-d'), 'renewal_policy' => $after->renewal_policy]) {
                    throw new \DomainException('Adoption projection changed during save.');
                }
                return $saved;
            } finally { $this->savingAdoption = false; }
        });
    }

    protected function incrementOrDecrement($column, $amount, $extra, $method): never
    { throw new \DomainException('Domain changes require an explicit save.'); }

    /** Internal A3 storage boundary. The caller owns fresh proof, permission and confirmation. */
    public function attachAdoption(HoldingIdentityLock $lock, array $e, string $digest, ?int $cancellation): self
    {
        $owners = $lock->owners((int) $this->user_id);
        $native = $lock->nativeIdentity($this);
        $d = self::whereKey($this->getRawOriginal('id'))->lockForUpdate()->firstOrFail();
        if (!$d->adoptionPending() || $d->provenance === 'adopted' || isset($d->snapshot['checkout']) || isset($d->snapshot['holding'])
            || $d->authority_generation < 0 || ($e['domain_id'] !== null && $e['domain_id'] !== $d->id)
            || (int) $d->user_id !== $native['user_id'] || (int) $d->service_id !== $native['service_id'] || (int) $d->server_id !== $native['server_id']
            || ($e['registrar_key'] ?? null) !== $d->registrar_key
            || !is_bool($e['do_not_renew'] ?? null) || ($e['do_not_renew'] ? !$cancellation : $cancellation !== null)
            || ($e['version'] ?? null) !== 1 || ($e['canonical_name'] ?? null) !== $d->domain
            || ($e['native_identity'] ?? null) !== $native || $native['route_action'] !== 'register'
            || $owners['order_id'] !== $native['order_id'] || ($e['prior_generation'] ?? null) !== $d->authority_generation || ($e['resulting_generation'] ?? null) !== $d->authority_generation + 1
            || !is_int($e['resulting_revision'] ?? null) || $e['resulting_revision'] < 1
            || ($e['prior_revision'] ?? null) !== $d->confirmed_revision || $e['resulting_revision'] !== $d->confirmed_revision + 1
            || ($e['account_proof_digest'] ?? null) !== $d->account_fingerprint
            || !hash_equals($digest, \Paymenter\Extensions\Servers\Domains\Holding\Adoption\AdoptionReader::digest($e))
            || ($e['auto_renew'] ?? null) !== false || ($e['ordinary'] ?? null) !== true
            || ($e['hold'] ?? null) !== false || ($e['redemption'] ?? null) !== false || !array_key_exists('refusal', $e) || $e['refusal'] !== null
            || !is_string($e['expiry']['value'] ?? null)) { throw new \DomainException('Committed adoption does not match this holding.'); }
        $expiry = substr($e['expiry']['value'], 0, 10);
        new \Paymenter\Extensions\Servers\Domains\Data\DateEvidence($expiry, \Paymenter\Extensions\Servers\Domains\Data\ExpiryPrecision::Date, 'adoption');
        $holding = ['version' => 1, 'reviewed_digest' => $digest, 'draft_digest' => $e['draft_digest'] ?? null, 'do_not_renew' => $e['do_not_renew'], 'cancellation_id' => $cancellation,
            'actor_id' => $e['actor_id'], 'reason' => $e['reason'], 'prior_operations_stamp' => $e['revisions']['operations'], 'settings' => $e['settings'],
            'name' => $d->domain, 'native_identity' => $native, 'registrar_key' => $d->registrar_key,
            'environment' => $e['environment'], 'account_fingerprint' => $d->account_fingerprint,
            'generation' => $e['resulting_generation'], 'confirmed_revision' => $e['resulting_revision'],
            'expiry' => $expiry, 'provider_domain_id' => $e['provider_domain_id'] ?? null];
        $d->attachingAdoption = true;
        try {
            // The writer's next confirmed revision is the reviewed resulting revision checked above.
            HoldingWriter::confirm($d, $expiry, null, ['authority_generation' => $e['resulting_generation'], 'provenance' => 'adopted',
                'billing_managed' => true, 'snapshot' => [...($d->snapshot ?? []), 'holding' => $holding], 'provider_domain_id' => $holding['provider_domain_id']]);
        } finally { $d->attachingAdoption = false; }
        return $this->refresh();
    }

    /** Read-only observation for the native write guard; the grant stays private. */
    public function attachingAdoption(): bool { return $this->attachingAdoption; }

    public function adoptionPending(): bool { return $this->status === 'adoption_pending' || $this->provenance === 'adoption_pending'; }

    public function user() { return $this->belongsTo(\App\Models\User::class); }
    public function server() { return $this->belongsTo(\App\Models\Server::class); }
    /** Latest current acquisition, including resolved outcomes so older holds cannot resurface. */
    public function latestAcquisition()
    {
        // One index lookup per action skips even a long history of changes on the same domain.
        // Compare just those two ids. A grouped join can make MariaDB scan every request.
        $last = static fn (string $action) => DB::table('domains_operations as candidate')->select('candidate.id')
            ->whereColumn('candidate.domain_id', 'current_domain.id')
            ->whereColumn('candidate.authority_generation', 'current_domain.authority_generation')
            ->whereColumn('candidate.account_fingerprint', 'current_domain.account_fingerprint')
            ->where('candidate.action', $action)->latest('candidate.id')->limit(1);
        $latest = DB::query()->selectSub($last('register'), 'id')
            ->unionAll(DB::query()->selectSub($last('transfer'), 'id'))->latest('id')->limit(1);
        return $this->hasOne(Operation::class)->select('domains_operations.*')
            ->join('domains_domains as current_domain', 'current_domain.id', '=', 'domains_operations.domain_id')
            ->where('domains_operations.id', $latest);
    }

    public function service() { return $this->belongsTo(Service::class); }
    /** Live owner: the native service and its order both name the user. The holding's user_id is its original owner. */
    public function scopeNativeOwner($query, int $user) { return $query->whereHas('service', fn ($q) => $q->where('user_id', $user)->whereHas('order', fn ($q) => $q->where('user_id', $user))); }
    public function operations() { return $this->hasMany(Operation::class); }
}
