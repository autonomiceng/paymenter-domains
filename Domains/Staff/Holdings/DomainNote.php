<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Holdings;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Collection;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Holding\Retention\DepartureChecks;
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain};
use Paymenter\Extensions\Servers\Domains\Presentation\State;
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
     * @return array<int,array{account:?Account,status:array,sync:?string,read:\Paymenter\Extensions\Servers\Domains\Holding\Observation\ReadState,note:array}> by domain id */
    public static function rows(Collection $page, array $inputs): array
    {
        $accounts=Account::whereIn('server_id',$page->pluck('server_id')->unique()->values()->all())->get()->keyBy('server_id');
        return $page->mapWithKeys(function (Domain $d) use ($accounts,$inputs): array {
            $account=$accounts->get($d->server_id); $account=$d->registeredWith($account)?$account:null;
            $read=$inputs[$d->id]['reads']->of($d);
            $sync=StaffDomainSync::sync($d,$account,$read->stopped,accountLoaded:true);
            $status=DomainDecisions::status($d,$inputs[$d->id]);
            // The short note shows one clause. A general reason like “Order cancelled” would hide the open review.
            // Unpaid says itself that the invoice waits for the customer.
            $noted=match(true){in_array($status['alert']??null,['departure_review','acquisition_late_money'],true)=>[...$status,'reason'=>null],
                $status['key']==='awaiting_payment'=>[...$status,'reason'=>null,'step'=>$status['step']===StaffDomainStatus::UNPAID?null:$status['step']],default=>$status};
            return [$d->id=>['account'=>$account,'status'=>$status,'sync'=>$sync,'read'=>$read,'note'=>DomainDecisions::note($noted,$sync,$account===null,$d,$read)]];
        })->all();
    }
    /** The note as one short line: the owner's step first, then the staff task. A list may add when the next check runs. @param array $note DomainDecisions::note() */
    public static function short(Domain $d, array $note): ?string
    { return implode(' · ',self::parts($d,$note))?:null; }
    /** What short() joins, one thing each. $task: without it only the owner's steps. @return list<string> */
    public static function parts(Domain $d, array $note, bool $task=true): array
    {
        return match (self::suspected($d)) {
            null=>[DomainDecisions::UNREADABLE], true=>[(DepartureChecks::attention($d,app(Clock::class)->now()->getTimestamp())['state']==='delayed'?State::Delayed->label().'. ':'').rtrim(self::NOT_OURS,'.')],
            false=>array_values(array_filter([...$note['owner'],$task?preg_replace(array_keys(self::SHORT),array_values(self::SHORT),(string)$note['task']):null])),
        };
    }
    /** Whether the domain may have left the registrar account, or null when its saved registrar data can't be read: one such row must not close a list. */
    public static function suspected(Domain $d): ?bool
    { try { return DepartureChecks::suspected($d); } catch (DecryptException) { return null; } }
}
