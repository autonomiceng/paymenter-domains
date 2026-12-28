<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Holdings;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Collection;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Holding\Retention\DepartureChecks;
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain};
use Paymenter\Extensions\Servers\Domains\Presentation\{DomainStatus, State};
/** What a domain needs, for staff, as one short line under its status. The Domains list and a host's service lists (Contracts\Reads)
 * both take it from here, so they read the same. Pages have the full sentences from PageNotice. */
final class DomainNote
{
    /** A domain the registrar no longer lists, until staff settle its Departure check. */
    public const DEPARTURE='Not in our registrar account. Check the departure.';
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
            // The short note shows one clause. A general reason like “Order cancelled” or “Expiry missing” would hide the open review or the request to check.
            $noted=in_array($status['alert']??null,['departure_review','acquisition_late_money'],true)||$status['request']&&$status['reason']===DomainStatus::STATES['active_no_expiry'][1]?[...$status,'reason'=>null]:$status;
            return [$d->id=>['account'=>$account,'status'=>$status,'sync'=>$sync,'read'=>$read,'note'=>DomainDecisions::note($noted,$sync,$account===null,$d,$read)]];
        })->all();
    }
    /** The note as one short line: the owner's step first, then the staff task. A list may add when the next check runs. @param array $note DomainDecisions::note() */
    public static function short(Domain $d, array $note): ?string
    {
        return match (self::suspected($d)) {
            null=>DomainDecisions::UNREADABLE, true=>(DepartureChecks::attention($d,app(Clock::class)->now()->getTimestamp())['state']==='delayed'?State::Delayed->label().'. ':'').rtrim(self::DEPARTURE,'.'),
            false=>implode(' · ',array_filter([...$note['owner'],$note['task']]))?:null,
        };
    }
    /** Whether the domain may have left the registrar account, or null when its saved registrar data can't be read: one such row must not close a list. */
    public static function suspected(Domain $d): ?bool
    { try { return DepartureChecks::suspected($d); } catch (DecryptException) { return null; } }
}
