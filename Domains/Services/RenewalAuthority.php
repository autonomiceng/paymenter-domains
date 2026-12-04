<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Services;
use Paymenter\Extensions\Servers\Domains\{Operations\Reconciliation\OperationTerminalProof, Catalogue\TermSupport};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\{DateEvidence, ExpiryPrecision, Money, RenewalCode, RenewalRequest};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\CanonicalName;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAttempt;
/** Owns the renewal-specific ordered prefix. No general callback or write-authority scope is exposed. */
final readonly class RenewalAuthority
{
    public function __construct(private AccountBindings $bindings, private Clock $clock, private ?\Paymenter\Extensions\Servers\Domains\Catalogue\Capabilities $offers = null) {}
    public function capture(RenewalRequest $request): array { return $this->locked($request); }
    public function recheck(RenewalRequest $request, string $stamp, RenewalAcceptance $accepted, \DateTimeImmutable $until): void
    {
        $this->locked($request, $stamp, $accepted, $until);
    }
    private function locked(RenewalRequest $request, ?string $stamp = null, ?RenewalAcceptance $accepted = null, ?\DateTimeImmutable $until = null): array
    {
        OperationClaims::outside();
        try {
            $seed = Domain::findOrFail($request->domainId);
            return FreshTransaction::run(function () use ($seed, $request, $stamp, $accepted, $until): array {
                $l = HoldingLocks::take($seed,catalogue:$this->offers); $domain = $l['domain'];
                $binding = AccountBindings::binding($l['account']); $capabilityUntil = null;
                try {
                    $this->bindings->requireProcessingLocked($l['server'], $l['account']); $accepted?->requireCurrent($binding);
                    // HoldingLocks already locked all server settings before catalogue/domain rows.
                    if ($caps = $this->offers ?? \Paymenter\Extensions\Servers\Domains\Catalogue\CallerRouting::afterPrefix(\Paymenter\Extensions\Servers\Domains\Catalogue\Capabilities::class)) {
                        $capabilityUntil = $caps->requireRenewal($binding, $domain->tld, $l['tld'])->freshUntil;
                    } else {
                        throw new RenewalRefused(RenewalCode::Acceptance);
                    }
                }
                catch (\Throwable $error) { self::database($error); throw new RenewalRefused(RenewalCode::Acceptance); }
                // A named issued obligation keeps its original authority through a future-only stop.
                $issued=$l['operations']->contains(fn($op)=>self::expected($op,$request));
                if (!in_array($domain->status, ['active', 'expired', 'grace'], true) || $l['service']->status !== 'active'
                    || ($issued?RenewalStop::blocksRenewal($l):($request->manual?RenewalStop::blocked($l):RenewalStop::stopped($l)))) { throw new RenewalRefused(RenewalCode::Authority); }
                $all = $l['operations']; $prices = $l['prices'];
                if ($domain->authority_generation !== $request->generation || $domain->confirmed_revision !== $request->revision
                    || $domain->provider_expires_at?->format('Y-m-d') !== $request->expiry || $domain->provider_domain_id !== $request->providerId
                    || ($binding->registrarKey === 'enom' && !preg_match('/^[1-9][0-9]{0,19}$/D', $request->providerId ?? ''))) {
                    throw new RenewalRefused(RenewalCode::Anchor);
                }
                if ($domain->renewal_policy['automatic_spend_paused'] ?? false) { throw new RenewalRefused(RenewalCode::Paused); }
                try { $anchor = HoldingAnchor::resolve($l); }
                catch (RenewalRefused $error) { throw $error; }
                catch (\Throwable $error) { self::database($error); throw new RenewalRefused(RenewalCode::Prior); }
                $prior = $anchor->operation;
                if ($all->contains(fn ($op) => $op->id !== $prior?->id && self::blocksRenewal($op, $l) && !self::expected($op, $request))) {
                    throw new RenewalRefused(RenewalCode::Prior);
                }
                if ($prior) { self::requireCostAnchor($prior); }
                $current = $l['stamp'];
                if (($stamp !== null && $stamp !== $current) || ($until !== null && $until <= $this->clock->now())) {
                    throw new RenewalRefused(RenewalCode::Changed);
                }
                $annual = $prices->where('term', 1)->where('currency', 'USD')->where('account_fingerprint', $binding->fingerprint)->first();
                $value = isset($l['offer']) ? $l['offer']['retail']?->retail : ($annual?->retail === null ? null : PriceCatalogue::retail($annual->retail));
                $retail = $value === null ? null : PricingRule::total($value, $request->years);
                // Resolve original registration proof after the latest anchor advances to a renewal.
                $registration = $l['identity_source']['kind'] !== 'checkout' ? null : $all->first(fn ($op) => in_array($op->action, ['register', 'transfer'], true) && $op->state === 'succeeded' && self::resolved($op, $domain, $binding));
                $prior = $registration ?? $prior;
                $purchase = $prior?->acquisitionAttempt();
                $admission = $prior?->action === 'transfer' ? $purchase?->transferAdmission() : $purchase?->registrationAdmission();
                $nonpremium = false;
                try {
                    $nonpremium = $prior !== null && ($admission['premium'] ?? null) === false && ($admission['name'] ?? null) === $domain->domain
                        && ($admission['years'] ?? null) === (int) $prior->term
                        && ($admission['cost'] ?? null) === $purchase?->authorizedCost()
                        && ($admission['cost']['currency'] ?? null) === 'USD'
                        && WriteMoney::compare((new Money($prior->cost['actual']['amount'] ?? '', 'USD'))->amount,
                            (new Money($admission['cost']['amount'] ?? '', 'USD'))->amount) === 0;
                } catch (\InvalidArgumentException | \TypeError) {}
                // NS17: a longer term is admissible only through its named debt's frozen exact-term rule.
                $termRule = \Paymenter\Extensions\Servers\Domains\Catalogue\TermSupport::admits($binding->registrarKey, $request->years,
                    $all->first(fn ($op) => self::expected($op, $request))?->policy['renewal'] ?? null, environment: $binding->environment);
                return [$binding, $domain->domain, $current, $retail, $nonpremium, $capabilityUntil, $termRule];
            });
        } catch (RenewalRefused|RenewalBusy $error) { throw $error; }
        catch (\Throwable $error) { self::database($error); throw new RenewalRefused(RenewalCode::Authority); }
    }
    /** This read changes nothing, so contention is a named retryable error with nothing queued; callers already retry.
     * Any other database error is never a refusal either. */
    private static function database(\Throwable $error): void
    {
        if ($error instanceof RenewalBusy) { throw $error; }
        if (MoneyDecisions::contention($error)) { throw new RenewalBusy(MoneyDecisions::BUSY, 0, $error); }
        if ($error instanceof \PDOException) { throw $error; }
    }
    public static function requireCostAnchor(Operation $op): void
    {
        if ($op->action === 'renew' && WriteMoney::compare($op->cost['actual']['amount'] ?? '', RenewalAttempt::of($op)->authorizedCost()?->amount ?? '') !== 0) { throw new RenewalRefused(RenewalCode::Cost); }
    }
    /** Exactly the named virgin obligation may coexist with prospective admission. */
    private static function expected(Operation $op, RenewalRequest $r): bool
    {
        return $r->obligationKey !== null && $op->operation_key === $r->obligationKey && $op->action === 'renew'
            && in_array($op->state, ['awaiting_payment', 'queued'], true) && RenewalCycles::registrarVirgin($op) && $op->provider_order_id === null
            && $op->confirmed_expires_at === null && $op->authority_generation === $r->generation
            && $op->base_expires_at?->format('Y-m-d') === $r->expiry && (int) $op->term === $r->years;
    }
    /** Nonfinancial changes may stay unknown while renewal proceeds; management still requires their outcome. */
    public static function blocksRenewal(Operation $op, array $l): bool
    {
        if ($op->funding_basis === 'non_billable_management' && isset($op->policy['management'])
            && in_array($op->action, ['auth_code_email', 'nameservers', 'lock', 'privacy_enable', 'privacy_disable', 'contacts', 'contact_profile',
                'dns', 'srv', 'ds_add', 'ds_delete', 'glue_add', 'glue_update', 'glue_delete'], true)) { return false; }
        return !HoldingAnchor::resolved($op, $l);
    }
    public static function resolved(Operation $op, Domain $domain, \Paymenter\Extensions\Servers\Domains\Data\AccountBinding $binding): bool
    {
        if (RenewalRetries::resolved($op,$domain) || RenewalReplacements::reviewed($op,$domain) || ManagementEvidence::resolved($op, $domain) || OperationTerminalProof::safe($op, $domain)) { return true; }
        if (!$op->confirmed_expires_at || $op->confirmed_expires_at > $domain->provider_expires_at) { return false; }
        $historical = clone $domain; $historical->provider_expires_at = $op->confirmed_expires_at;
        return self::completed($op, $historical, $binding);
    }
    /** Retained completion proof only; reusable by invoice creation and grants no execution authority. */
    public static function completed(Operation $op, Domain $domain, \Paymenter\Extensions\Servers\Domains\Data\AccountBinding $binding): bool
    {
        if ($domain->adoptionPending()) { return false; }
        $renewal = $op->action === 'renew' ? RenewalAttempt::of($op) : null;
        // A renewal completes only on its settlement row; proof still held for charge review is not completion.
        $purchase = $op->acquisitionAttempt();
        $p = $renewal ? ($renewal->settlement()['evidence'] ?? []) : ($purchase?->reconciliation() ?? []);
        try { if ($op->action === 'transfer' && (($p['transfer_status'] ?? null) !== 'completed'
            || !is_numeric($op->term) || !($base = $purchase?->transferAdmission()['base_expiry'] ?? null) || ($p['base_expiry'] ?? null) !== $base
            || TermSupport::extend(\Carbon\CarbonImmutable::parse($base), (int) $op->term)->format('Y-m-d') !== ($p['expiry'] ?? null))) { return false; } } catch (\Throwable) { return false; }
        if ($op->state !== 'succeeded' || !in_array($op->action, ['register', 'renew', 'transfer'], true) || $op->service_id !== $domain->service_id
            || $op->server_id !== $domain->server_id || $op->registrar_key !== $domain->registrar_key
            || $op->account_fingerprint !== $binding->fingerprint || $op->authority_generation !== $domain->authority_generation
            || $op->confirmed_expires_at?->format('Y-m-d') !== $domain->provider_expires_at?->format('Y-m-d')
            || ($p['expiry'] ?? null) !== $domain->provider_expires_at?->format('Y-m-d')
            || ($p['provider_domain_id'] ?? null) !== $domain->provider_domain_id || ($p['fingerprint'] ?? null) !== $binding->fingerprint
            || ($p['generation'] ?? null) !== $domain->authority_generation || ($p['operation_key'] ?? null) !== $op->operation_key
            || ($p['charge'] ?? null) !== ($op->cost['actual'] ?? null) || ($p['charge']['currency'] ?? null) !== 'USD'
            || ($p['query'] ?? null) !== ['name' => $domain->domain, 'action' => $op->action, 'years' => (int) $op->term]
            || !in_array($p['source'] ?? null, ['captured_order', 'accepted_history', 'staff_answer'], true)) { return false; }
        // Reuse the original sealed-attempt/PersistedExecution reconstruction, never a state-label shortcut.
        try {
            // A history-discovered ID is completion proof, not a retroactive original response ID.
            $original = clone $op;
            $reference = $renewal ? $renewal->orderReference() : ($purchase?->decision()['evidence']['registration']['order_reference'] ?? $purchase?->reply()['evidence']['evidence']['registration']['orderReference'] ?? null);
            if ($p['source'] === 'accepted_history' && $reference === null) { $original->provider_order_id = null; }
            $attempt = ReconciliationEvidence::attempt($original, $domain, $binding);
            $precision = ExpiryPrecision::from($p['processed_precision'] ?? 'instant');
            if ($precision === ExpiryPrecision::Local && !in_array($p['source'],['captured_order','staff_answer'],true)) { return false; }
            $processed = new DateEvidence($p['processed_at'] ?? '', $precision, $p['processed_source'] ?? 'retained_order',
                $p['processed_timezone'] ?? ($precision === ExpiryPrecision::Instant ? (new \DateTimeImmutable($p['processed_at']))->getTimezone()->getName() : null));
            if (($p['window_start'] ?? null) !== $attempt->windowStart->format(DATE_ATOM)
                || ($p['window_end'] ?? null) !== $attempt->windowEnd->format(DATE_ATOM)
                || !ReconciliationEvidence::processedWithin($attempt, $processed, $p['order_reference'] ?? null)) { return false; }
            if (in_array($p['source'],['captured_order','staff_answer'],true)) {
                if(($p['source']==='staff_answer')!==($attempt->execution===\Paymenter\Extensions\Servers\Domains\Data\ExecutionRecord::StaffAnswer)){return false;}
                if (!$attempt->executionFacts) { return false; }
                $attempt->executionFacts->requireAttempt($attempt);
            }
            return ($p['order_reference'] ?? null) === $op->provider_order_id;
        } catch (\Throwable) { return false; }
    }
}
