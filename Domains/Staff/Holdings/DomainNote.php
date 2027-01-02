<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Holdings;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Collection;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ReadState;
use Paymenter\Extensions\Servers\Domains\Holding\Retention\DepartureChecks;
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain};
use Paymenter\Extensions\Servers\Domains\Presentation\{DomainPage, RequestStatus, State};
/** What a domain needs, for staff, as one short line under its status. The Domains list and a host's service lists (Contracts\Reads)
 * both take it from here, so they read the same. Pages have the full sentences from PageNotice. */
final class DomainNote
{
    /** A domain the registrar no longer lists, until staff settle its Departure check. */
    public const DEPARTURE=self::NOT_OURS.' '.self::DEPARTURE_STEP;
    public const DEPARTURE_STEP='Check whether it was transferred away.';
    private const NOT_OURS='Not in our registrar account.';
    /** A list has one line for the note. */
    private const SHORT=['/^Registrar refused the order: /'=>'Refused: ','/^Check with the registrar whether this domain can still be (renewed|restored)$/'=>'Check if it can still be $1'];
    /** Every fact a list row's note needs, for one page of domains. $inputs: StaffDomainInputs::for() of the same page.
     * @param Collection<int,Domain> $page
     * @return array<int,array{account:?Account,status:array,sync:?string,read:ReadState,note:array}> by domain id */
    public static function rows(Collection $page, array $inputs): array
    {
        $accounts=Account::whereIn('server_id',$page->pluck('server_id')->unique()->values()->all())->get()->keyBy('server_id');
        return $page->mapWithKeys(function (Domain $d) use ($accounts,$inputs): array {
            $account=$accounts->get($d->server_id); $account=$d->registeredWith($account)?$account:null;
            $read=$inputs[$d->id]['reads']->of($d);
            $sync=StaffDomainSync::sync($d,$account,$read->stopped,accountLoaded:true);
            $status=DomainDecisions::status($d,$inputs[$d->id]);
            return [$d->id=>['account'=>$account,'status'=>$status,'sync'=>$sync,'read'=>$read,'note'=>self::note($d,$account===null,$status,$sync,$read)]];
        })->all();
    }
    private static function note(Domain $d, bool $noAccount, array $status, ?string $sync, ReadState $read): array
    {
        // The short note shows one clause. A general reason like “Order cancelled” would hide the open review.
        // Unpaid and Payment processing say themselves what the order waits for.
        $noted=match(true){in_array($status['alert']??null,['departure_review','acquisition_late_money'],true)=>[...$status,'reason'=>null],
            in_array($status['key'],['awaiting_payment','payment_processing'],true)=>[...$status,'reason'=>null,'step'=>in_array($status['step'],[StaffDomainStatus::UNPAID,RequestStatus::PROCESSING],true)?null:$status['step']],default=>$status};
        return DomainDecisions::note($noted,$sync,$noAccount,$d,$read);
    }
    /** Alerts that say only that their request waits, which the request's own row says better. Every other alert is about something else, also when it names a request. */
    private const WAITS=['operation_review','held_obligation','renewal_funds'];
    /** Everything the domain needs, each once, beside the requests that have a row of their own ($told). 'owner': the owner's steps, which are no staff task.
     * @param array $facts its row of rows() @param array $inputs its row of StaffDomainInputs::for() @param \Closure(?int):bool $told
     * @return array{owner:list<string>,staff:list<string>} */
    public static function problems(Domain $d, array $facts, array $inputs, \Closure $told): array
    {
        $say=static fn(array $status,?string $sync=null,bool $noAccount=false):?string=>($note=self::note($d,$noAccount,$status,$sync,$facts['read']))['act']?self::task($note):null;
        $alerts=$inputs['alerts'];
        foreach (['renewal','waiting'] as $key) { if ($told($inputs[$key]?->id)) { $inputs[$key]=null; } }
        // The state alone: late money is one of the alerts.
        $state=DomainDecisions::status($d,[...$inputs,'alerts'=>[],'late'=>false]);
        $blank=[...$state,'reason'=>null,'step'=>null,'request'=>null,'act'=>false,'deadline_unknown'=>false];
        $own=$told($state['request'])?null:$say([...$state,'deadline_unknown'=>false]);
        $suspected=self::suspected($d); $known=$state['step']===StaffDomainStatus::NO_EXPIRY?['unknown_expiry']:[];
        // Its departure explains the alert and the stopped sync.
        if ($suspected) { $known=[...$known,'departure_review','observation_review']; }
        $staff=[$facts['account']===null?$say($blank,noAccount:true):null,...($suspected===false?[]:self::parts($d,$facts['note']))];
        $ended=$d->status==='departed'?'departed':'active';
        foreach ($alerts as $alert) {
            $waits=in_array($alert['code'],self::WAITS,true)&&!($alert['money']??false);
            if (in_array($alert['code'],$known,true)||$waits&&($told($alert['request'])||$own!==null&&$alert['request']!==null&&$alert['request']===$state['request'])) { continue; }
            $staff[]=$say(StaffDomainStatus::for($blank,$ended,$d,null,[$alert]));
        }
        if (!$suspected&&!in_array('observation_review',array_column($alerts,'code'),true)) { $staff[]=$say($blank,$facts['sync']); }
        $staff[]=$own;
        if ($state['deadline_unknown']??false) { $staff[]=DomainPage::UNKNOWN_DEADLINE; }
        return ['owner'=>$suspected===false?$facts['note']['owner']:[],'staff'=>array_values(array_unique(array_filter($staff)))];
    }
    /** The note as one short line: the owner's step first, then the staff task. A list may add when the next check runs. @param array $note DomainDecisions::note() */
    public static function short(Domain $d, array $note): ?string
    { return implode(' · ',self::parts($d,$note))?:null; }
    /** What short() joins, one thing each. @return list<string> */
    public static function parts(Domain $d, array $note): array
    {
        return match (self::suspected($d)) {
            null=>[DomainDecisions::UNREADABLE], true=>[(DepartureChecks::attention($d,app(Clock::class)->now()->getTimestamp())['state']==='delayed'?State::Delayed->label().'. ':'').rtrim(self::NOT_OURS,'.')],
            false=>array_values(array_filter([...$note['owner'],self::task($note)])),
        };
    }
    private static function task(array $note): ?string
    { return preg_replace(array_keys(self::SHORT),array_values(self::SHORT),(string)$note['task'])?:null; }
    /** Whether the domain may have left the registrar account, or null when its saved registrar data can't be read: one such row must not close a list. */
    public static function suspected(Domain $d): ?bool
    { try { return DepartureChecks::suspected($d); } catch (DecryptException) { return null; } }
}
