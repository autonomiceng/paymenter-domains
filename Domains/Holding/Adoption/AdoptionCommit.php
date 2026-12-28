<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Adoption;

use App\Models\User;
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Support\FreshTransaction;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\{Staff\Access\Staff, Renewal\BillingCalendar};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\Environment;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\CanonicalName;
use Paymenter\Extensions\Servers\Domains\Data\Adoption\{RefusalCode, StaffContext, Target};
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Tld};
use Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryAccounts;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\{NativeCancellation, NativeDomainGuard};
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingIdentityLock;

/** Local adoption only. No checkout, funding or provider mutation. */
final class AdoptionCommit
{
    /** Every import needs these. */
    public const PERMISSIONS = [Staff::VIEW, Staff::ADOPT_PREVIEW, Staff::ADOPT, 'admin.domains.manage', 'admin.services.update'];
    public function __construct(private readonly AdoptionMapping $mapping, private readonly AccountBindings $bindings,
        private readonly Clock $clock) {}

    public static function admission(?User $staff, ?string $code, ?string $environment, ?int $observed, int $now, bool $replay = false): ?RefusalCode
    {
        if (config('domains.adoption.enabled', false) !== true) { return RefusalCode::Disabled; }
        foreach (self::PERMISSIONS as $permission) { if (!$staff?->hasPermission($permission)) { return RefusalCode::Permission; } }
        return $code === 'ready' && AdoptionSite::allows($environment) && ($replay || ($observed !== null && $observed <= $now && $now < $observed + 120))
            ? null : RefusalCode::VerificationChanged;
    }

    public function confirm(string $ticket, User $actor, bool $standardPrice = false): Domain
    {
        OperationClaims::outside();
        try { $e = decrypt($ticket); } catch (\Throwable) { throw new AdoptionRefused(RefusalCode::RequestChanged); }
        if (($e['actor_id'] ?? null) !== (int) $actor->id) { throw new AdoptionRefused(RefusalCode::RequestChanged); }
        $n = $e['native_identity']; $digest = AdoptionReader::digest($e);
        $target = new Target($e['canonical_name'], $n['service_id'], $n['user_id'], $n['server_id'], Environment::from($e['environment']));
        $context = new StaffContext((int) $actor->id, $e['reason'], $e['requested_do_not_renew'], $e['original_order_date'] ?? null);
        $draft = $target->serviceId === null;
        $seed = Domain::where('provenance', 'adopted')->where($draft ? ['reservation_name' => $target->name] : ['service_id' => $target->serviceId])->first();
        if ($draft && $seed && ($seed->snapshot['holding']['draft_digest'] ?? null) !== $digest) { throw new AdoptionRefused(RefusalCode::ResultReview); }
        $observed = strtotime($e['read_started_at']); $code = $e['refusal'] ?? 'ready';
        if ($why = self::admission(User::find($actor->id), $code, $e['environment'], $observed, $this->clock->now()->getTimestamp(), $seed !== null)) { throw new AdoptionRefused($why); }
        if ($draft && !$seed && !AdoptionDraft::allowed(User::find($actor->id))) { throw new AdoptionRefused(RefusalCode::Permission); }
        $fresh = $seed ? null : (new AdoptionReader($this->bindings, $this->mapping, $this->clock))->preview($target, $context);
        $name = CanonicalName::parse($target->name, Tld::where('server_id', $target->serverId)->pluck('tld')->all());
        $result = DB::transaction(function () use ($e, $digest, $fresh, $target, $context, $name, $observed, $code, $actor, $standardPrice, $draft, $seed): Domain {
            $verified = $fresh?->code === 'ready' && hash_equals($digest, AdoptionReader::digest($fresh->evidence));
            if ($draft && !$seed && !$verified) { throw new AdoptionRefused(RefusalCode::VerificationChanged); }
            $identity = $seed && $draft ? $seed->snapshot['holding']['native_identity'] : $e['native_identity'];
            $insert = null;
            if ($draft && !$seed) {
                $date = $context->originalOrderDate;
                $orderedAt = $date === null ? null : AdoptionDraft::orderTime($date, $this->clock->now())
                    ?? throw new AdoptionRefused(RefusalCode::VerificationChanged);
                $insert = new AdoptionDraft($identity, $e['retail']['annual_gross'], $orderedAt);
            }
            $lock = HoldingIdentityLock::lockForAdoption($identity['order_id'], $identity['service_id'], (int) $actor->id, $insert);
            $rows = $lock->nativeRows($target->customerId);
            if ($why = self::admission($rows['staff'], $code, $e['environment'], $observed, $this->clock->now()->getTimestamp(), true)) { throw new AdoptionRefused($why); }
            if ($draft) {
                $service = $rows['service'];
                $target = new Target($target->name, $service->id, $target->customerId, $target->serverId, $target->environment);
                $e['draft_digest'] = $digest;
                $e['native_identity'] = array_replace($e['native_identity'], ['service_id' => $service->id, 'order_id' => $service->order_id,
                    'domain_property_id' => $rows['properties']->where('key', 'domain')->sole()->id]);
                $digest = AdoptionReader::digest($e);
            }
            // Native cancellation creation precedes extension and holding ledger locks.
            $cancellation = $verified ? NativeCancellation::forAdoption($lock, $e) : null;
            $identitySeed = new Domain(['user_id' => $target->customerId, 'service_id' => $target->serviceId,
                'server_id' => $target->serverId, 'domain' => $target->name, 'tld' => $name['tld'],
                'registrar_key' => $e['registrar_key'], 'account_fingerprint' => $e['account_proof_digest']]);
            if ($lock->nativeIdentity($identitySeed) !== $e['native_identity']) { throw new AdoptionRefused(RefusalCode::VerificationChanged); }
            $extension = $lock->extensionRows();
            $this->bindings->requireReadableLocked($extension['server'], $extension['account']);
            $current = Domain::where('service_id', $target->serviceId)->where('provenance', 'adopted')->lockForUpdate()->first();
            if ($why = self::admission($rows['staff'], $code, $e['environment'], $observed, $this->clock->now()->getTimestamp(), $current !== null)) { throw new AdoptionRefused($why); }
            if ($current) {
                if (($current->snapshot['holding']['reviewed_digest'] ?? null) !== $digest
                    || $current->snapshot['holding']['native_identity'] !== $e['native_identity'] || $current->domain !== $target->name
                    || (int) $current->user_id !== $target->customerId || (int) $current->server_id !== $target->serverId
                    || $current->registrar_key !== $e['registrar_key'] || $current->account_fingerprint !== $e['account_proof_digest']) { throw new AdoptionRefused(RefusalCode::ResultReview); }
                return $current;
            }
            $this->bindings->requireAdoptionSource($extension['account']->registrar_key);
            if ($e['provider_domain_id'] !== null && Domain::where('server_id', $target->serverId)->where('provider_domain_id', $e['provider_domain_id'])
                ->where('domain', '!=', $target->name)->lockForUpdate()->exists()) { throw new AdoptionRefused(RefusalCode::IdentityReview); }
            $capture = $this->mapping->capture($target, $context, $lock);
            $now = $this->clock->now(); $comparable = $draft ? AdoptionDraft::comparable($capture) : $capture; unset($comparable['binding']);
            if ($why = self::admission($rows['staff'], $code, $e['environment'], $observed, $now->getTimestamp())) { throw new AdoptionRefused($why); }
            if (!$verified || !hash_equals($e['capture_digest'], AdoptionMapping::stamp($comparable))
                || new \DateTimeImmutable($e['read_ended_at']) > $now || new \DateTimeImmutable($e['expiry']['value']) <= $now) { throw new AdoptionRefused(RefusalCode::VerificationChanged); }
            $d = $capture['domain_id'] === null ? $this->reserve($lock, $capture, $target, $name) : Domain::findOrFail($capture['domain_id']);
            if ($d->reservation_name === null) {
                // Sole reviewed reservation acquisition for an existing pending holding.
                Domain::whereKey($d->id)->update(['reservation_name' => $target->name]); $d->refresh();
            }
            if ($d->reservation_name !== $target->name || $d->price_mode !== ($capture['complimentary'] ? 'complimentary' : 'standard')) { throw new AdoptionRefused(RefusalCode::HoldingReview); }
            $d->attachAdoption($lock, $e, $digest, $cancellation);
            NativeDomainGuard::adopt($lock, $d, $e);
            if ($standardPrice) { self::recordPrice($d, $rows['staff'], $now->getTimestamp()); }
            $near = BillingCalendar::scheduled($e['calendar'], $e['registrar_key'], $now, $e['complimentary']) === null;
            $insideIssueWindow = !$near && BillingCalendar::reached($e['calendar']['issue'], $now);
            $price = $e['retail']['staff_alert'] === 'below_cost' ? 'below_cost' : null;
            if ($near || $insideIssueWindow || $price !== null) {
                $d->update(['observation' => [...($d->observation ?? []), 'adoption_review' => [
                    'inside_issue_window' => $insideIssueWindow, 'near_due' => $near, 'price' => $price,
                ]]]);
            }
            DB::afterCommit(fn () => ImportInventory::imported($d));
            return $d->fresh();
        }); // Every duplicate/deadlock/timeout aborts the complete transaction; never catch and continue.
        return $result;
    }

    public function confirmPrice(Domain $seed, User $actor, string $scope): void
    {
        FreshTransaction::run(function () use ($seed, $actor, $scope): void {
            $l = HoldingLocks::take($seed, (int)$actor->id);
            $staff = $l['staff']; $d = $l['domain'];
            foreach (self::PERMISSIONS as $permission) {
                if (!$staff?->hasPermission($permission)) { throw new AdoptionRefused(RefusalCode::Permission); }
            }
            if ($scope !== AdoptionMapping::stamp(AdoptionRenewalEligibility::scope($d))) { throw new AdoptionRefused(RefusalCode::VerificationChanged); }
            self::recordPrice($d, $staff, $this->clock->now()->getTimestamp());
        });
    }
    /** The caller holds the domain and staff locks, either at import or on the staff page. */
    private static function recordPrice(Domain $d, User $staff, int $at): void
    {
        if (!AdoptionRenewalEligibility::unproven($d)) { return; }
        $proof = ['scope'=>AdoptionRenewalEligibility::scope($d), 'actor_id'=>(int)$staff->id, 'name'=>$staff->name, 'at'=>$at];
        if (!$d->update(['renewal_policy'=>[...$d->renewal_policy, 'standard_price'=>$proof]])) {
            throw new AdoptionRefused(RefusalCode::ResultReview);
        }
        ObligationAlerts::resolveDomain($d->id, ['imported_renewal_unproven'], $at);
    }

    private function reserve(HoldingIdentityLock $lock, array $capture, Target $target, array $name): Domain
    {
        $lock->owners($target->customerId);
        $row = new Domain([...$name, 'reservation_name' => $target->name, 'service_id' => $target->serviceId,
            'user_id' => $target->customerId, 'server_id' => $target->serverId, 'registrar_key' => $capture['binding']->registrarKey,
            'account_fingerprint' => $capture['binding']->fingerprint, 'status' => 'adoption_pending', 'provenance' => 'adoption_pending',
            'authority_generation' => 0, 'confirmed_revision' => 0, 'billing_managed' => false,
            'price_mode'=>ComplimentaryAccounts::authorization($target->customerId,true)?'complimentary':'standard']);
        $row->updateTimestamps();
        $id = DB::table($row->getTable())->insertGetId($row->getAttributes());
        return Domain::findOrFail($id);
    }
}
