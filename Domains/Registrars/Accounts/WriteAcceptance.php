<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Accounts;
use Illuminate\Support\Facades\Cache;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Capability, Query, Support};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\CanonicalName;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Profiles;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\WriteHeld;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\RegistrationProfiles;
/** Trusted provider acceptance, separate from catalogue, identity and live spending authority.
 * Default refuses. The local profileProofCheck must inspect durable fresh proof bound to the
 * exact frozen owner/account/payload digest, with NO provider I/O (it runs under financial locks).
 * Contact profile setup performs contactAdd + non-default readback outside locks and persists that proof.
 * Account inventory alone is never sufficient.
 */
final readonly class WriteAcceptance
{
    public function __construct(private AccountBinding $binding, private bool $usdBalance = false,
        private bool $batchRoute = false, private int $intervalSeconds = 0,
        private RegistrationProfiles|\Closure|null $profileProofCheck = null,
        private ?\Closure $protocolAcceptanceCheck = null,
        private ?\Paymenter\Extensions\Servers\Domains\Catalogue\Capabilities $catalogue = null) {}
    public function usesProfiles(RegistrationProfiles $profiles): bool { return $this->profileProofCheck === $profiles; }
    public function requireCurrent(AccountBinding $binding, Query $query, Operation $op, bool $lock = false, bool $profile = true): Capability
    {
        $this->binding->requireMatch($binding);
        if (!$this->usdBalance || !$this->batchRoute || $this->intervalSeconds < 25 || $this->intervalSeconds > 86400) {
            throw new WriteHeld('write_acceptance_required');
        }
        if ($this->protocolAcceptanceCheck && ($this->protocolAcceptanceCheck)($binding,$lock,$query)!==true) { throw new WriteHeld('write_acceptance_required'); }
        if ($caps = $this->catalogue ?? ($lock ? \Paymenter\Extensions\Servers\Domains\Catalogue\CallerRouting::afterPrefix(\Paymenter\Extensions\Servers\Domains\Catalogue\Capabilities::class) : \Paymenter\Extensions\Servers\Domains\Catalogue\Capabilities::routed())) {
            try {
                $t = $lock ? ($op->catalogueTld ?? throw new \DomainException('Locked capability snapshot required.')) : null;
                $name = $t?->tld ?? $op->domain->tld;
                CanonicalName::parse($query->name, [$name]);
                $terms = $caps->requireOrder($binding, $name, $query->action->value, $query->years, $t, $op->payload['nameservers'] ?? []);
            } catch (WriteHeld|\PDOException $error) { throw $error; }
            catch (\Throwable) { throw new WriteHeld('order_not_supported'); }
        } else {
            throw new WriteHeld('order_not_supported');
        }
        if ($profile && Profiles::of($binding->registrarKey)?->profileFirst && !($this->profileProofCheck instanceof RegistrationProfiles
            ? $this->profileProofCheck->hasProof($op) : ($this->profileProofCheck && ($this->profileProofCheck)($op) === true))) {
            throw new WriteHeld('contact_profile_proof_required');
        }
        return new Capability(Support::Supported, $terms);
    }
    /** Reserve a local account slot without waiting or holding a database lock over I/O. */
    public function reserve(AccountBinding $binding): void
    {
        $this->binding->requireMatch($binding);
        if (!$this->usdBalance || !$this->batchRoute || $this->intervalSeconds < 25 || $this->intervalSeconds > 86400) { throw new WriteHeld('write_acceptance_required'); }
        if ($this->protocolAcceptanceCheck && ($this->protocolAcceptanceCheck)($binding,false)!==true) { throw new WriteHeld('write_acceptance_required'); }
        if (!self::slot($binding->fingerprint, $this->intervalSeconds)) {
            throw new WriteHeld('write_rate_limited');
        }
    }
    /** Take the account's write slot until the time it gives back, or null when another write has it. A job that meets it can come back then. */
    public static function slot(string $fingerprint, int $seconds): ?int
    { $until = now()->getTimestamp() + $seconds; return Cache::add('domains-write-slot:'.$fingerprint, $until, $seconds) ? $until : null; }
    /** Give the slot back early. A free change is answered in about three seconds, so with under ten left the slot runs out by itself and a stalled worker cannot delete the slot of a later write. */
    public static function free(string $fingerprint, int $until): void
    { if ((int) Cache::get($key = 'domains-write-slot:'.$fingerprint) === $until && $until - now()->getTimestamp() >= 10) { Cache::forget($key); } }
    public function __debugInfo(): array { return []; }
    public function __serialize(): never { throw new \LogicException('Write acceptance is server-only.'); }
}
