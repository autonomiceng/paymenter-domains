<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Holdings;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Collection;
use Paymenter\Extensions\Servers\Domains\Admin\Actions\DomainEditActions;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Facts;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{ContactCheck, ObservationRecords};
use Paymenter\Extensions\Servers\Domains\Holding\Retention\DepartureChecks;
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain};
use Paymenter\Extensions\Servers\Domains\Presentation\{DomainPage, DomainStatus, Reader, StaffTime};
/** Why a domain has its status and what it needs, for staff: a short line for lists and full sentences for a page. The Domains list,
 * the domain page and a host's service pages (Contracts\Reads) all take it from here, so they say the same. */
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
            // The short note shows one clause. A general reason like “Order cancelled” would hide the open review.
            $noted=in_array($status['alert']??null,['departure_review','acquisition_late_money'],true)?[...$status,'reason'=>null]:$status;
            return [$d->id=>['account'=>$account,'status'=>$status,'sync'=>$sync,'read'=>$read,'note'=>DomainDecisions::note($noted,$sync,$account===null,$d,$read)]];
        })->all();
    }
    /** The note as one short line: the owner's step first, then the staff task. A list may add when the next check runs. @param array $note DomainDecisions::note() */
    public static function short(Domain $d, array $note): ?string
    {
        return match (self::suspected($d)) {
            null=>DomainDecisions::UNREADABLE, true=>DomainStatus::STATES['departure_suspected'][1],
            false=>implode(' · ',array_filter([...$note['owner'],$note['task']]))?:null,
        };
    }
    /** Whether the domain may have left the registrar account, or null when its saved registrar data can't be read: one such row must not close a list. */
    public static function suspected(Domain $d): ?bool
    { try { return DepartureChecks::suspected($d); } catch (DecryptException) { return null; } }
    /** The owner's contact step for staff to pass on, in full. contacts: new contact details settle it. @return ?array{text:string,contacts:bool,due:?string} */
    public static function owner(Domain $d, array $status): ?array
    {
        // A registrar suspension can have no cause we know, and still say whom to ask.
        $check=in_array($status['key'],['action_required','suspended'],true)?ObservationRecords::verification($d):[]; $owner=$status['owner']??null;
        $text=DomainPage::verification($check,Reader::Staff)??($owner===null?null:StaffDomainStatus::sentence($owner));
        return $text===null?null:['text'=>$text,
            'contacts'=>ContactCheck::of($check)===ContactCheck::UpdateContacts||$owner===DomainStatus::STATES['contacts_incomplete'][1],
            'due'=>StaffTime::day($check['due']??null)];
    }
    /** What a page about the domain says under its head while someone has to act, with the one link that settles it. Null while nobody has to.
     * @return ?array{text:string,link:?array{label:string,url:string}} */
    public static function full(Domain $d): ?array
    {
        $inputs=StaffDomainInputs::for([$d]); ['status'=>$status,'note'=>$note]=self::rows(collect([$d]),$inputs)[$d->id];
        if (($suspected=self::suspected($d))!==false) { return ['text'=>$suspected===null?DomainDecisions::UNREADABLE:self::DEPARTURE,'link'=>null]; }
        $owner=self::owner($d,$status); $notice=DomainNotices::notice($d);
        // A stopped sync has its own notice on the domain page. Elsewhere the note already says it and where to go.
        // The link of a missing renewal invoice opens the service, whose page shows this.
        if (($notice['resume']??false)||($notice['tone']??null)==='info') { $notice=null; }
        if ($notice===null&&!$note['act']&&!in_array($status['tone'],['warning','danger'],true)) { return null; }
        [$step,$link]=$notice!==null?[implode(' ',array_filter([$notice['title'],$notice['body']??null])),$notice['title']===DomainNotices::NEAR_DUE?null:$notice['action']??$notice['link']??null]:self::step($d,$status,$note['step']);
        if (!$link&&($owner['contacts']??false)) { $link=['label'=>'Edit contacts','url'=>self::contactsUrl($d)]; }
        $text=implode(' ',array_filter([$owner['text']??null,isset($owner['due'])?DomainPage::VERIFY_BY.' '.$owner['due'].'.':null,$step===null?null:StaffDomainStatus::sentence($step)]));
        return $text===''?null:['text'=>$text,'link'=>($link['url']??null)===null?null:$link];
    }
    /** The staff step, with the request it ends in as its link. Past expiry an invoice the customer can pay is the way to renew, so nobody is sent to the registrar. @return array{0:?string,1:?array} */
    private static function step(Domain $d, array $status, ?string $step): array
    {
        if (in_array($step,StaffDomainStatus::OWN,true)&&(DomainDecisions::for($d)['Open invoice']['action']??null)==='pay') { return [null,null]; }
        $label='Check request #'.$status['request']; $url=DomainNotices::requestUrl($status);
        return $step!==null&&$url&&str_ends_with($step,$label.'.')?[rtrim(substr($step,0,-strlen($label.'.')))?:null,compact('label','url')]:[$step,null];
    }
    /** The staff form for the domain's contacts, while this reader can change them. */
    public static function contactsUrl(Domain $d): ?string
    { return empty(DomainEditActions::for($d)['rows']['Contacts'])?null:Facts::url(fn()=>DomainResource::getUrl('settings',['record'=>$d,'kind'=>'contacts'])); }
}
