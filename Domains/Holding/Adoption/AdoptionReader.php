<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Adoption;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\{Staff\Access\Staff, Catalogue\TermSupport, Renewal\BillingCalendar};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\Adoption\{Review, StaffContext, Target};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;

/** Preview-only consumer of retained evidence. No holding, invoice or operation mutation. */
final class AdoptionReader
{
    public function __construct(private readonly AccountBindings $bindings, private readonly AdoptionMapping $mapping,
        private readonly Clock $clock) {}
    public function preview(Target $target, StaffContext $staff): Review
    {
        if (DB::transactionLevel() !== 0) { throw new \LogicException('Adoption preview reads require no outer transaction.'); }
        if (!Staff::allows(User::find($staff->actorId), Staff::ADOPT_PREVIEW)) { return new Review('permission_denied'); }
        $date = $staff->originalOrderDate;
        if ($date !== null && ($target->serviceId !== null || !AdoptionDraft::orderTime($date, $this->clock->now()))) {
            return new Review(Review::MAPPING_UNCONFIRMED);
        }
        $order = $date === null ? [] : ['original_order_date' => $date];
        try { $before = $this->mapping->capture($target, $staff); }
        catch (\Throwable $e) { return self::refusal($e, 'mapping_unconfirmed'); }
        try { $reader = $this->bindings->adoptionReader($before['binding'], $this->clock); }
        catch (\Throwable $e) { return self::refusal($e, 'account_unconfirmed'); }
        $doNotRenew = $staff->doNotRenew || $before['existing_do_not_renew'];
        $captureDigest = AdoptionMapping::stamp($this->comparable($before));
        $intentDigest = AdoptionMapping::stamp(['capture_digest' => $captureDigest, 'actor_id' => $staff->actorId, 'reason' => $staff->reason,
            'requested_do_not_renew' => $staff->doNotRenew, 'do_not_renew' => $doNotRenew, 'environment' => $target->environment->value] + $order);
        $observed = $this->clock->now();
        try { $read = $reader->read($target->name, $before['suffix']); }
        catch (\Throwable $e) { return self::refusal($e, 'read_failed'); }
        try {
            // The registrar read takes time, so the rights are read again rather than from this request's copy.
            $actor = User::find($staff->actorId);
            if (!$actor?->hasPermission(Staff::VIEW) || !$actor->hasPermission(Staff::ADOPT_PREVIEW)) { return new Review('changed'); }
            $after = $this->mapping->capture($target, $staff);
            if ($captureDigest !== AdoptionMapping::stamp($this->comparable($after))) { return new Review('changed'); }
            // Reapply current site/credential/environment guard after the unlocked read.
            $this->bindings->adoptionReader($before['binding'], $this->clock);
        } catch (\Throwable $e) { self::diagnostic($e); return new Review('changed'); }
        $facts = $read->facts(); $code = $facts['refusal'] ?? 'ready';
        if (!$before['binding']->matches($read->binding) || ($code === 'ready' && $facts['name'] !== $target->name)) { $code = 'identity_unconfirmed'; }
        if ($code === 'ready' && $facts['auto_renew'] !== false) { $code = $facts['auto_renew'] === true ? 'auto_renew_on' : 'auto_renew_unknown'; }
        if ($code === 'ready' && ($facts['ordinary'] !== true || $facts['registrar_hold'] !== false || $facts['redemption'] !== false)) { $code = 'state_unconfirmed'; }
        if ($code === 'ready' && $facts['provider_id'] !== null && \Paymenter\Extensions\Servers\Domains\Models\Domain::where('server_id', $target->serverId)
            ->where('provider_domain_id', $facts['provider_id'])->where('domain', '!=', $target->name)->exists()) { $code = 'identity_unconfirmed'; }
        if ($code === 'ready' && $before['expected_provider_id'] !== null && (string) $before['expected_provider_id'] !== $facts['provider_id']) { $code = 'identity_unconfirmed'; }
        $expiry = $facts['expiry'] ?? null;
        if ($code === 'ready' && $expiry->precision === \Paymenter\Extensions\Servers\Domains\Data\ExpiryPrecision::Local) { $code = 'expiry_unconfirmed'; }
        if ($code === 'ready' && new \DateTimeImmutable($expiry->value) <= $this->clock->now()) { $code = 'expired'; }
        if ($code === 'ready' && TermSupport::beyondHorizon(new \DateTimeImmutable($expiry->value), $observed)) { $code = 'state_unconfirmed'; }
        if ($code === 'ready' && $expiry && $before['expected_expiry'] !== null && substr($expiry->value, 0, 10) !== $before['expected_expiry']) { $code = 'expiry_disagrees'; }
        if ($this->clock->now() >= $observed->modify('+90 seconds')) { $code = 'read_failed'; }
        $calendar = $expiry ? BillingCalendar::dates(new \DateTimeImmutable($expiry->value), $before['calendar_timing']['issue'], $before['calendar_timing']['due']) : null;
        $environment = $before['binding']->environment->value;
        $renewalEligibility = AdoptionRenewalEligibility::forRegistrar($before['binding']->registrarKey);
        $evidence = ['version' => 1, 'canonical_name' => $target->name, 'native_identity' => $before['native_identity'],
            'registrar_key' => $before['binding']->registrarKey, 'environment' => $environment, 'account_proof_digest' => $before['binding']->fingerprint,
            'provider_domain_id' => $code === 'ready' ? $facts['provider_id'] : null,
            'source_expiry' => $before['expected_expiry'], 'expiry' => $expiry ? ['value' => $expiry->value, 'precision' => $expiry->precision->value, 'timezone' => $expiry->timezone, 'source' => $expiry->source] : null,
            'auto_renew' => $facts['auto_renew'] ?? null, 'ordinary' => $facts['ordinary'] ?? null, 'hold' => $facts['registrar_hold'] ?? null,
            'redemption' => $facts['redemption'] ?? null, 'settings' => $facts['settings'] ?? null, 'read_started_at' => $observed->format(DATE_ATOM), 'read_ended_at' => $this->clock->now()->format(DATE_ATOM),
            'capture_digest' => $captureDigest, 'intent_digest' => $intentDigest,
            'permission_snapshot' => [Staff::VIEW => true, Staff::ADOPT_PREVIEW => true],
            'quantity' => $before['quantity'], 'complimentary' => $before['complimentary'],
            'command_set_version' => $facts['command_set_version'] ?? null, 'credential_revision' => $before['stamps']['settings'], 'revisions' => $before['stamps'],
            'retail' => $before['retail'], 'calendar' => $calendar, 'renewal_eligibility' => $renewalEligibility, 'existing_do_not_renew' => $before['existing_do_not_renew'], 'prior_generation' => $before['prior_generation'], 'prior_revision' => $before['prior_revision'],
            'domain_id' => $before['domain_id'], 'resulting_generation' => $before['prior_generation'] + 1, 'resulting_revision' => $before['prior_revision'] + 1,
            'actor_id' => $staff->actorId, 'reason' => $staff->reason, 'requested_do_not_renew' => $staff->doNotRenew, 'do_not_renew' => $doNotRenew, 'refusal' => $code === 'ready' ? null : $code] + $order;
        if ($environment === 'test') { $evidence['test_import_allowed'] = AdoptionSite::allows($environment); }
        if ($calendar) { $calendar = BillingCalendar::scheduled($calendar, $before['binding']->registrarKey, $this->clock->now(), $before['complimentary']); }
        return new Review($code, ['name' => $target->name, 'customer_id' => $target->customerId, 'service_id' => $target->serviceId,
            'environment' => $environment, 'test_only' => $environment === 'test', 'expiry' => $expiry?->value,
            'complimentary' => $before['complimentary'], 'calendar' => $calendar, 'gross' => $before['retail']['annual_gross'],
            'renewal_due' => $renewalEligibility['eligible'] ? ($calendar['due'] ?? null) : null, 'source_expiry' => $before['expected_expiry'],
            'price_notice' => $before['retail']['staff_alert'], 'existing_do_not_renew' => $before['existing_do_not_renew'],
            'annual_charge' => $renewalEligibility['eligible'] ? ($before['complimentary'] ? '0.00' : $before['retail']['annual_gross']) : null, 'renewal_eligibility' => $renewalEligibility, 'currency' => 'USD', 'history' => $before['history_review'], 'requested_do_not_renew' => $staff->doNotRenew, 'do_not_renew' => $doNotRenew,
            'test_import_allowed' => $evidence['test_import_allowed'] ?? false] + $order, $evidence);
    }
    public static function digest(array $evidence): string
    {
        unset($evidence['read_started_at'], $evidence['read_ended_at']);
        return AdoptionMapping::stamp($evidence);
    }
    private function comparable(array $capture): array { unset($capture['binding']); return $capture['native_identity']['service_id'] === null ? AdoptionDraft::comparable($capture) : $capture; }
    private static function refusal(\Throwable $error, string $fallback): Review
    {
        self::diagnostic($error);
        return new Review(array_key_exists($error->getMessage(), Review::LABELS) ? $error->getMessage() : $fallback);
    }
    private static function diagnostic(\Throwable $error): void
    {
        if (!$error instanceof \DomainException) {
            try { \Illuminate\Support\Facades\Log::warning('Domains adoption preview failed.', ['exception_class' => $error::class]); }
            catch (\Throwable) { /* Diagnostics must preserve the safe refusal. */ }
        }
    }
}
