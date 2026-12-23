<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal\Cycle;
use Illuminate\Support\Facades\{DB, Schema};
use Paymenter\Extensions\Servers\Domains\Data\DomainSnapshot;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\{ObligationAlerts, StaffAlert};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{HoldingReadRetry, ReadNotices};
/** Collection fence only. A missing holding is not proof to retire debt or release its name. */
final class RenewalOwnership
{
    /** Shared holding review for billing protection and the later departure workflow. */
    public const REVIEW='departure_review';
    public static function blocked(Domain $d): bool
    {
        if (!in_array($d->status, ['active', 'expired', 'grace'], true)) { return false; }
        $proof=$d->observation['renewal_ownership']??null;
        if (is_array($proof)&&($proof['identity']??null)===ObservationRecords::identity($d)) { return ($proof['owned']??null)===false; }
        // Existing stopped observers already retain definite not-in-account evidence.
        return HoldingReadRetry::absent($d);
    }
    /** Caller holds the observation's identity/stamp locks. Unknown reads retain the last definite answer. */
    public static function observe(Domain $d, ?DomainSnapshot $facts, \DateTimeImmutable $now): void
    {
        $owned=$facts?->owned; $at=$now->format(DATE_ATOM);
        // A positive read of a different provider identity cannot lift retained absence.
        if ($owned===true&&$d->provider_domain_id!==null&&$facts->providerReference!==$d->provider_domain_id) {
            if (!self::blocked($d)) { return; }
            $owned=false; $at=$d->observation['renewal_ownership']['at']??$d->observation['record_failure']['at']??$at;
        }
        if ($owned===null||!in_array($d->status, ['active', 'expired', 'grace'], true)) { return; }
        self::save($d,$owned,$at,$now);
    }
    /** Caller holds observation locks. Preserve legacy absence before record/failure writers replace its diagnostic. */
    public static function retainAbsence(Domain $d, \DateTimeImmutable $now, bool $definite=false): void
    {
        if (!in_array($d->status,['active','expired','grace'],true)||(!$definite&&!self::blocked($d))) { return; }
        $proof=$d->observation['renewal_ownership']??[];
        $prior=($proof['identity']??null)===ObservationRecords::identity($d)?($proof['at']??null):($d->observation['record_failure']['at']??null);
        $at=(!$definite&&is_string($prior))?$prior:$now->format(DATE_ATOM);
        self::save($d,false,$at,$now);
    }
    private static function save(Domain $d, bool $owned, string $at, \DateTimeImmutable $now): void
    {
        $d->update(['observation'=>[...($d->observation??[]), 'renewal_ownership'=>[
            'identity'=>ObservationRecords::identity($d), 'owned'=>$owned, 'at'=>$at]]]);
        self::review($d,$now->getTimestamp());
    }
    /** Staff must verify departure; absence alone cannot safely settle existing money or release a name. */
    public static function review(Domain $d, int $now): ?string
    {
        if (!Schema::hasTable('domains_obligation_alerts')) { return null; }
        if (HoldingReadRetry::absent($d) && $d->status !== 'departed') {
            $open=DB::table('domains_obligation_alerts')->where('domain_id',$d->id)->where('code',self::REVIEW)->whereNull('resolved_at'); $since=$open->min('first_seen');
            $key=ObligationAlerts::record($d,self::REVIEW,$now); $id=(int)$d->id; $body=$d->domain.' is not in our registrar account.';
            // A review that opens again is a new one: its first sight names the notice.
            if ($since===null) { $since=$now; $open->update(['first_seen'=>$now]); }
            // Each staff member's receipt keeps a delivered notice silent, so every look at an open review sends only what failed before.
            StaffAlert::afterCommit(static fn()=>StaffAlert::send(ReadNotices::REVIEW,$body,'filament.admin.resources.domains.view',Staff::VIEW,'departure:'.$id.':'.$since,['record'=>$id]),['domain_id'=>$id]);
            return $key;
        }
        ObligationAlerts::resolveDomain((int)$d->id,[self::REVIEW],$now);
        ReadNotices::clear($d,ReadNotices::REVIEW);
        return null;
    }
}
