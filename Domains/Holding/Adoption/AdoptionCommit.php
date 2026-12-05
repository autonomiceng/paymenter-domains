<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Adoption;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\{Admin\Support\Staff, Renewal\BillingCalendar};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\Environment;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\CanonicalName;
use Paymenter\Extensions\Servers\Domains\Data\Adoption\{RefusalCode, StaffContext, Target};
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Tld};
use Paymenter\Extensions\Servers\Domains\Services\{AccountBindings, ComplimentaryAccounts, HoldingIdentityLock, NativeCancellation, NativeDomainGuard, OperationClaims};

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
        return $code === 'ready' && $environment === 'live' && ($replay || ($observed !== null && $observed <= $now && $now < $observed + 120))
            ? null : RefusalCode::VerificationChanged;
    }

    public function confirm(string $ticket, User $actor): Domain
    {
        OperationClaims::outside();
        try { $e = decrypt($ticket); } catch (\Throwable) { throw new AdoptionRefused(RefusalCode::RequestChanged); }
        if (($e['actor_id'] ?? null) !== (int) $actor->id) { throw new AdoptionRefused(RefusalCode::RequestChanged); }
        $n = $e['native_identity']; $digest = AdoptionReader::digest($e);
        $target = new Target($e['canonical_name'], $n['service_id'], $n['user_id'], $n['server_id'], Environment::from($e['environment']));
        $context = new StaffContext((int) $actor->id, $e['reason'], $e['requested_do_not_renew']);
        $seed = Domain::where('service_id', $target->serviceId)->where('provenance', 'adopted')->first();
        $observed = strtotime($e['read_started_at']); $code = $e['refusal'] ?? 'ready';
        if ($why = self::admission(User::find($actor->id), $code, $e['environment'], $observed, $this->clock->now()->getTimestamp(), $seed !== null)) { throw new AdoptionRefused($why); }
        $fresh = $seed ? null : (new AdoptionReader($this->bindings, $this->mapping, $this->clock))->preview($target, $context);
        $name = CanonicalName::parse($target->name, Tld::where('server_id', $target->serverId)->pluck('tld')->all());
        $result = DB::transaction(function () use ($e, $digest, $fresh, $target, $context, $name, $observed, $code, $actor): Domain {
            $lock = HoldingIdentityLock::lockForAdoption($e['native_identity']['order_id'], $target->serviceId, (int) $actor->id);
            $rows = $lock->nativeRows($target->customerId);
            if ($why = self::admission($rows['staff'], $code, $e['environment'], $observed, $this->clock->now()->getTimestamp(), true)) { throw new AdoptionRefused($why); }
            // Native cancellation creation precedes extension and holding ledger locks.
            $verified = $fresh?->code === 'ready' && hash_equals($digest, AdoptionReader::digest($fresh->evidence));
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
            $now = $this->clock->now(); $comparable = $capture; unset($comparable['binding']);
            if ($why = self::admission($rows['staff'], $code, $e['environment'], $observed, $now->getTimestamp())) { throw new AdoptionRefused($why); }
            if (!$verified || !hash_equals($e['capture_digest'], AdoptionMapping::stamp($comparable))
                || new \DateTimeImmutable($e['read_ended_at']) > $now || new \DateTimeImmutable($e['expiry']['value']) <= $now) { throw new AdoptionRefused(RefusalCode::VerificationChanged); }
            $d = $capture['domain_id'] === null ? $this->reserve($lock, $capture, $target, $name) : Domain::findOrFail($capture['domain_id']);
            if ($d->reservation_name === null) {
                // Sole reviewed reservation acquisition for an existing pending holding.
                Domain::whereKey($d->id)->update(['reservation_name' => $target->name]); $d->refresh();
            }
            if ($d->reservation_name !== $target->name || !($d->price_mode==='standard'||($d->price_mode==='complimentary'&&ComplimentaryAccounts::authorization($target->customerId,true)))) { throw new AdoptionRefused(RefusalCode::HoldingReview); }
            $d->attachAdoption($lock, $e, $digest, $cancellation);
            NativeDomainGuard::adopt($lock, $d, $e);
            $insideIssueWindow = BillingCalendar::reached($e['calendar']['issue'], $now);
            if ($insideIssueWindow || $e['retail']['staff_alert'] !== null) {
                $d->update(['observation' => [...($d->observation ?? []), 'adoption_review' => ['inside_issue_window' => $insideIssueWindow, 'near_due' => BillingCalendar::reached($e['calendar']['due'], $now), 'price' => $e['retail']['staff_alert']]]]);
            }
            return $d->fresh();
        }); // Every duplicate/deadlock/timeout aborts the complete transaction; never catch and continue.
        // Adoption is durable before enrollment; its committed state repairs a lost schedule.
        try { app(AdoptionEnrollment::class, ['clock' => $this->clock])->repair((int) $result->id); }
        catch (\Throwable $e) {
            try { logger()->warning('Adoption enrollment deferred.', ['domain_id' => $result->id, 'exception_class' => $e::class]); }
            catch (\Throwable) { /* Logging cannot change the committed adoption outcome. */ }
        }
        return $result;
    }

    private function reserve(HoldingIdentityLock $lock, array $capture, Target $target, array $name): Domain
    {
        $lock->owners($target->customerId);
        // A narrowly scoped insert of our own pending table row. No native order/service/invoice is created.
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
