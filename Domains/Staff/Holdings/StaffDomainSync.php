<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Holdings;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{HoldingReadRetry, ObservationWork, ReadProjection, ReadState, ReadStates};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain};
use Paymenter\Extensions\Servers\Domains\{Presentation\Missing, Presentation\StaffTime};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingObservationWork;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;
use Paymenter\Extensions\Servers\Domains\Support\DemoData;
/** Whether a domain's registrar reads run, are paused or stopped, and the words and control staff use for a stopped
 * or held read. The page and the Domains list read the same answer. */
final class StaffDomainSync
{
    public static function recordHold(Domain $d): ?string { return self::hold($d)['text']??null; }
    public static function hold(Domain $d, ?array $read=null): ?array
    {
        Staff::requireView();
        try {
            $read??=ReadProjection::failure($d,HoldingReadRetry::status($d));
            if (!ObservationRecords::stopped($d)) {
                if (($read['primary']??false)||!ObservationRecords::held($d)||HoldingReadRetry::retryableHold($d)||($next=HoldingObservationWork::nextRead($d))===null) { return null; }
                return ['text'=>ucfirst(ReadProjection::family($read['failed_family']??'dns')).' held '.self::untilRead($next).'.','stopped'=>false];
            }
            $reason=$read['hold_reason'];
            $text=match($reason) {
                'child_host_limit'=>ObservationRecords::limitNotice($d),
                'ownership_drift'=>'Sync stopped: domain is not in the registrar account.',
                'caa_unsupported'=>"Sync stopped: this domain has CAA records, which can't be read from Enom here. Other domain facts were saved. Manage this domain's DNS at Enom.",
                default=>null,
            };
            return ['text'=>$text??$read['read_cause'],'directed'=>$text!==null,'stopped'=>true];
        } catch (\Throwable $error) { return ['text'=>DomainDecisions::unreadable($error,(int)$d->id),'stopped'=>true]; }
    }
    /** When a held family is read again, in the staff time zone. A due time that has passed means the read runs as soon as the worker gets to it. */
    private static function untilRead(array $next): string
    {
        $now=app(Clock::class)->now();
        $at=$next['due']>$now->getTimestamp()?StaffTime::at($next['due']):null;
        return match($next['wait']) { 'first'=>'while the first registrar check runs',
            'retry'=>'until the registrar check retries'.($at===null?'':' at '.$at),
            default=>'until the next registrar check'.($at===null?' runs':' at '.$at) };
    }
    /** 'paused' (demo registrar off under Enom Test mode), 'failed' (stopped after a failed check) or null. Shared by the page and the list. Nothing syncs on an ended domain, so it has neither.
     * The list passes the account and stopped state it loaded for the whole page; the page reads the same rule for one domain. $accountLoaded includes a missing account.
     * While a registration is unconfirmed its request owns recovery (DomainNotices::notice), so no stopped sync is shown on the page or the list. */
    public static function sync(Domain $d, ?Account $account=null, ?bool $stopped=null, bool $accountLoaded=false): ?string
    {
        // A confirmed departure never reads again (ObservationEligibility), so an earlier stopped read is not staff work.
        if (DomainDecisions::ended($d)||$d->status==='departed') { return null; }
        if(!$accountLoaded){$account??=DomainDecisions::account($d);}
        if ($account&&DemoData::syncPaused($d,$account)) { return 'paused'; }
        return !DomainDecisions::unconfirmedRegistration($d)&&($stopped??ReadStates::read($d)->stopped)?'failed':null;
    }
    /** A value the last registrar read left out. The staff domain page says it once, above the sheet, when the read is late. */
    public const NOT_RETURNED='Registrar did not return it. '.StaffDomainStatus::NO_EXPIRY;
    /** Until the first read. The staff domain page says once when that is: on its Next read line, else under Last sync. */
    public static function firstRead(): string { return Missing::fills('within a day'); }
    /** Why a value read from the registrar is Missing: after a stopped sync, what failed while it reads again daily, else the step. */
    public static function unread(Domain $d, ?string $sync, ReadState $read): string
    {
        return $d->adoptionPending()?Missing::fills('after import'):match($sync) {'paused'=>Missing::fills('when sync resumes'),'failed'=>$read->nextCheck!==null?$read->reason:'Sync stopped. '.self::stoppedStep($d),
            default=>$d->last_synced_at?self::NOT_RETURNED:self::firstRead()};
    }
    private const ASK_RESUME='Ask staff who can resume sync.';
    /** The Last sync value while a stopped read retries daily. The page drops it under the read notice, as it drops Read stopped. */
    public const COULDNT_READ="Couldn't read";
    /** The step for a stopped sync off the page notice, chosen as restart() does: Sync now when the page shows it, else Resume sync, else who can. A suspected departure leads instead. Lists call this per row, so it reads nothing. */
    public static function stoppedStep(?Domain $d, string $where=''): string
    { return $d!==null&&DomainNote::suspected($d)===true?DomainNote::DEPARTURE_STEP:($d!==null&&self::syncNow($d)?'Use Sync now'.$where.'.':(self::canResume()?'Use Resume sync'.$where.'.':self::ASK_RESUME)); }
    /** The control that clears a record hold. Resume sync needs a job row. Sync now can set a hold with no row, and its own complete read clears it. */
    public static function restart(Domain $d, bool $available=true): string
    {
        if ($reason=ObservationWork::resumeBlocked($d)) { return $reason; }
        if (self::syncNow($d)) { return 'Use Sync now.'; }
        if (ObservationWork::currentId($d)!==null) { return $available&&self::canResume()?'Use Resume sync below.':self::ASK_RESUME; }
        return 'Ask staff who can sync this domain.';
    }
    private static function canResume(): bool { return Staff::can(StaffOperationReview::permission('resume_observation')); }
    /** Whether a row may tell staff to use Sync now. Under a suspected departure the page's notice leads. */
    public static function syncNow(Domain $d): bool
    { return Staff::can('admin.domains.manage')&&$d->status==='active'&&DomainNote::suspected($d)!==true; }
}
