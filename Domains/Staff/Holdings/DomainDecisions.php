<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Holdings;
use Paymenter\Extensions\Servers\Domains\Holding\Adoption\AdoptionRenewalEligibility;
use Paymenter\Extensions\Servers\Domains\Data\PrivacyMode;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Profiles;
use Paymenter\Extensions\Servers\Domains\Storefront\AfterExpiry;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{
    HoldingReadRetry, ObservationProjection, ObservationWork, ReadProjection, ReadState, ReadStates,
};
use Paymenter\Extensions\Servers\Domains\Holding\Customer\{DomainStateInputs, DomainStates, OwnedDomains};
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\RegistrarFacts;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{Accounts,RegistrarRegistry};
use Paymenter\Extensions\Servers\Domains\Registration\Execution\RegistrationDns;
use Paymenter\Extensions\Servers\Domains\Admin\Support\{Facts,RequestRows};
use Paymenter\Extensions\Servers\Domains\Staff\Access\{AccountPageReads, Staff};
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\{DB,Log};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain,Operation};
use Paymenter\Extensions\Servers\Domains\{Money\MoneyDisplay, Presentation\DomainPage, Presentation\DomainSheet, Presentation\DomainStatus, Presentation\Missing, Presentation\RecordFamilies, Presentation\RequestStatus, Presentation\StaffTime, Presentation\State, Renewal\BillingCalendar};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{RequestFacts,StaffOperationReview};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingObservationWork;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalOwnership;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalStop;
use Paymenter\Extensions\Servers\Domains\Management\Records\OwnerRecords;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;
use Paymenter\Extensions\Servers\Domains\Support\{DemoData, UnexpectedError};
/** Staff domain page rows and the status, sync and alert decisions behind them. Request-local allowlisted projection. Never cache across actors, call providers or serialize models.
 * Each fact is ['value'=>string|list<string>|null,'sub'=>?string,'url'=>?string,'tone'=>?string,'help'=>?string,'demo'=>bool], and 'at' (a timestamp) on a time the page shows in the viewer's zone.
 * A null value is Missing; a row that does not apply is absent. */
final class DomainDecisions
{
    /** The page's sections and their rows, in order. */
    public const SECTIONS=['DNS'=>['Nameservers','DNS records','Forwarding','DS records','Glue records'],
        'Registration'=>['Expires','Renewal','Renewal price','Restore fee','Next invoice','Open invoice','Auto Pay','Contacts','Domain settings','Transfer lock','WHOIS privacy','Email auth code',
            'Registrar','In registrar account','Registrar auto-renew','Last sync','Customer','Service','Invoice to check','Open alerts']];
    /** Rows that open another page, and what their link says. */
    public const LINKS=['Registrar'=>'Open registrar','Open invoice'=>'Open invoice','Customer'=>'Open customer','Service'=>'Open service','Invoice to check'=>'Open invoice'];
    public static function help(): array
    {
        $company = \Paymenter\Extensions\Servers\Domains\Dns\CompanyLabels::company();
        return ['Transfer lock'=>'Registrar lock that blocks transfers to another registrar.',
            'Registrar auto-renew'=>"The registrar's own auto-renew. Keep it off: ".($company !== '' ? $company.' renews' : 'we renew').' after the customer pays.',
            'Renewal'=>($company !== '' ? $company.' sends' : 'We send').' a renewal invoice before this domain expires. Auto Pay is a separate setting.'];
    }
    /** Why the registrar's own auto-renew reads Off. With the account's renewals off nobody renews it, so it says that. */
    private static function registrarRenewOff(Domain $d): ?string
    {
        if (self::accountRenewalsOff($d)) { return self::REGISTRAR_RENEW_HELD; }
        if ($d->price_mode==='complimentary') { return null; }
        $company = \Paymenter\Extensions\Servers\Domains\Dns\CompanyLabels::company();
        if (\Paymenter\Extensions\Servers\Domains\Holding\Retention\DepartureChecks::suspected($d)) { return ($company !== '' ? $company.' renews' : 'We renew').' after the invoice is paid, not while under review.'; }
        return ($company !== '' ? $company.' renews' : 'We renew').' after payment.';
    }
    /** Open alerts by kind: the row each concerns and its tone. ObligationAlerts::LABELS has the words. The row keeps its value; with no value it is Missing.
     * Payment activity after the order closed shows in the status and the page head instead. */
    public const ALERTS=[
        'unknown_expiry'=>['Expires','danger'],
        'operation_review'=>['Registrar','warning'],
        'funds_wait_review'=>['Registrar','warning'],
        'renewal_funds'=>['Registrar','warning'],
        'unknown_payment_time'=>['Registrar','danger'],
        'observation_review'=>['Last sync','warning'],
        'departure_review'=>['Renewal','warning'],
        'native_identity_missing'=>['Service','danger'],
        'acquisition_retirement_review'=>['Service','warning'],
        'refund_repair'=>['Service','warning'],
        'dispute_recovery'=>['Service','warning'],
        'unknown_price'=>['Renewal price','danger'],
        'unknown_cost'=>['Renewal price','danger'],
        'below_cost'=>['Renewal price','danger'],
        'renewal_unpaid'=>['Renewal','warning'],
        'held_obligation'=>['Renewal','warning'],
        'invalid_invoice'=>['Renewal','warning'],
        'credit_notice_overdue'=>['Renewal','warning'],
        'delivery_uncertain'=>['Renewal','warning'],
        'template_failed'=>['Renewal','warning'],
        'reminder_failed'=>['Renewal','warning'],
        'missing_obligation'=>['Next invoice','danger'],
        'missing_execution'=>['Next invoice','danger'],
        'imported_renewal_unproven'=>['Renewal','danger'],
    ];
    private const OWNER_OFF='Turned off by customer';
    public const NO_ACCOUNT='Registrar account not found. Check Registrars.';
    public const CHECK_KEY='Ask your site admin to check the encryption key.', LATER='Try again later.';
    public const UNREADABLE="Can't read saved data. ".self::CHECK_KEY;
    public const READ_FAILED='Couldn’t load the details. '.self::LATER;
    /** Why saved data shows nothing. Only data that won't decrypt blames the key. Any other failure is logged with its cause. */
    public static function unreadable(\Throwable $error,int|string $record,string $failed=self::READ_FAILED): string
    {
        if($error instanceof DecryptException||$error->getPrevious() instanceof DecryptException){return self::UNREADABLE;}
        Log::warning('Domains saved data read failed.',['record'=>$record,...UnexpectedError::cause($error)]);
        return $failed;
    }
    /** The next step alone, for a row whose state already says "Couldn't read". Null for any other sentence. */
    public static function nextStep(?string $said): ?string
    { return match($said){self::UNREADABLE=>self::CHECK_KEY,self::READ_FAILED=>self::LATER,default=>null}; }
    /** Statuses where the registration exists, so its dates and registrar settings apply. */
    private const REGISTERED=['active','expired','grace','redemption'];
    public static function registered(Domain $d): bool { return $d->adoptionPending()||in_array($d->status,self::REGISTERED,true); }
    /** Nothing renews on these, so renewal facts do not apply. A cancellation's saved intent stays as a guard and is not shown. */
    public static function ended(Domain $d): bool { return in_array($d->status,['cancelled','registration_rejected','transfer_rejected'],true); }
    /** $notice is the page's notice (notice()) when the page already read it, false when not. $edits is the page's DomainEditActions::for(), whose Auto Pay answer and reader are used again. */
    public static function for(Domain $d, array|false|null $notice=false, ?array $families=null, ?string $shownAlert=null, array $edits=[]): array
    {
        Staff::requireView();
        $pending=$d->adoptionPending(); $registered=self::registered($d);
        $account=self::account($d); $read=ReadStates::read($d); $sync=self::sync($d,$account,$read->stopped,accountLoaded:true); $paused=$sync==='paused'; $f=[];
        try { $observation=$d->observation??[]; $policy=$d->renewal_policy??[]; } catch (\Throwable) { $observation=$policy=null; }
        if ($registered) {
            $expiry=$d->provider_expires_at?->format('Y-m-d');
            if ($pending) { $expiry??=is_string($policy['source_expiry']??null)?$policy['source_expiry']:null; }
            $f['Expires']=Facts::row($expiry?StaffTime::day($expiry):null,sub:$pending&&$expiry?'From the old record. Not synced yet.':($expiry?null:self::unread($d,$sync,$read)));
        }
        $registrar=Accounts::displayName($d->registrar_key);
        $f['Registrar']=$account&&$registrar ? Facts::row(\App\Models\Server::whereKey($d->server_id)->value('name')??$registrar,
            sub:implode(', ',array_filter([$registrar,['test'=>'Test','live'=>'Live'][$account->environment]??null,
                self::ended($d)?null:(!$account->processing_enabled?self::ORDERS_OFF:(($policy['automatic_spend_paused']??false)?self::ORDERS_PAUSED:null))])),
            url:Facts::url(fn()=>RegistrarFacts::accountUrl((int)$d->server_id)),
            demo:DemoData::is($account)) : Facts::row(null,sub:$account?'Unknown registrar. Check Registrars.':self::NO_ACCOUNT);
        if ($registered && $observation!==null) {
            $facts=$observation['facts']??null;
            $facts=is_array($facts)&&ObservationProjection::matches($d,$facts)?$facts:[];
            $unread=self::unread($d,$sync,$read);
            // A current not-found read or ownership hold outranks older ownership facts; other read failures leave them as they were.
            // A strictly newer ownership read of the same identity answers membership, while the hold keeps its own notice until records are read again.
            // Retained renewal proof also checks the provider reference, unlike generic observation facts.
            $drift=ObservationRecords::held($d)&&($observation['record_hold']['reason']??null)==='ownership_drift';
            $absent=RenewalOwnership::blocked($d)||HoldingReadRetry::absent($d)
                ||$drift&&!HoldingReadRetry::ownedAfter($d,$observation['record_hold']['at']??null);
            $f['In registrar account']=Facts::row($absent?'No':Facts::flag($facts['owned']??null,'Yes','No'),sub:$absent||isset($facts['owned'])?null:$unread);
            // Before the first registrar read, the customer page says Checking (RecordFamilies initial_read_pending); the staff row waits too.
            try { $first=!$pending&&!$d->last_synced_at&&(($families??RecordFamilies::read($d,app(Clock::class)->now()))['initial_read_pending']??false); }
            catch (\Throwable) { $first=false; }
            try { $contact=OwnedDomains::owner(OwnedDomains::contacts($d)); $none=$pending?$unread:($first?Missing::fills('after the first registrar read'):(Staff::can('admin.domains.manage')?self::ADD_CONTACTS:'Ask the customer to add them on the domain page')); }
            catch (\Throwable $error) { $contact=null; $none=self::nextStep(self::unreadable($error,(int)$d->id)); }
            $f['Contacts']=Facts::row($contact['name']??null,sub:$contact['email']??$none);
            $nameservers=OwnedDomains::storedNameservers($d);
            $f['Nameservers']=Facts::row($nameservers,sub:$nameservers?null:$unread,demo:$nameservers&&$account&&DemoData::is($account));
            try { $sections=ObservationProjection::sections($d); $records=OwnerRecords::forDomain($d,$sections); }
            catch (\Illuminate\Contracts\Encryption\DecryptException) { $sections=$records=[]; }
            $profile=Profiles::of($d->registrar_key);
            if (isset($records['dns'])) {
                $count=count($records['dns'])+count($records['dns_fixed']??[]);
                $srv=$profile?->separateSrv?count($records['srv']??[]):0;
                $partial=RecordFamilies::srvUnread($d->registrar_key,$records['srv']??null);$services=$srv?$srv.' SRV '.($srv===1?'record':'records').'.':null;$saved=RegistrationDns::registrarDns($d)===false?$count+$srv:null;
                $f['DNS records']=[...Facts::row($partial?Missing::NOT_READ:($saved!==null?DomainSheet::saved($saved,Accounts::displayName($d->registrar_key)):$count.' '.($count===1?'record':'records')),sub:$saved!==null?'Not in use.':$services),'asOf'=>$sections['dns']['at']??null,'saved'=>$saved];
            } elseif ($profile?->separateSrv) {
                $limit=ObservationRecords::limitNotice($d);
                $f['DNS records']=Facts::row($limit===null?Missing::NOT_READ:null,sub:$limit??(empty($families['initial_read_pending'])&&Staff::can('admin.domains.manage')?'Use Sync now to read them.':null));
            }
            $p=\Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementProgress::for($d)['forwarding']??[];
            $forward=OwnerRecords::forwarding($d,$records,$p['stopped']??false);
            if (isset($records['dns']) && ($forward['blocked']??false)) { $f['DNS records']=Facts::row($count.' saved',sub:'The customer must stop forwarding first.'); }
            if ($forward['show']??false) {
                $value=($p['unknown']??false) && $forward['state']!==true?'Status unknown':$forward['value'];
                $f['Forwarding']=Facts::row(($p['pending']??false)&&empty($p['unknown'])?'Last confirmed · '.$value:$value,
                    sub:($p['refused']??false)?'The registrar refused the change.':(empty($p['settled'])&&empty($p['unknown'])?($p['text']??null):null));
            }
            $glue=$records['glue']??[];
            if ($glue) {
                $at=\Paymenter\Extensions\Servers\Domains\Management\Records\GlueRecords::asOf($d,$sections);
                $f['Glue records']=[...Facts::row(array_map(fn($row)=>$row['host'].' '.$row['ip'],$glue),help:'Needed when nameservers are named under this domain.'),'asOf'=>$at?:null];
            }
            $locked=OwnedDomains::storedFlag($d,'lock','locked');
            $f['Transfer lock']=Facts::row(Facts::flag($locked),sub:$locked!==null?null:$unread,help:self::help()['Transfer lock']);
            // Enom's privacy is not sold, so its row shows only on a domain that already has it. Other registrars keep theirs.
            $privacy=OwnedDomains::storedFlag($d,'privacy','privacy');
            if ($profile?->privacy!==PrivacyMode::Paid||$privacy===true) { $f['WHOIS privacy']=Facts::row(Facts::flag($privacy),sub:$privacy!==null?null:$unread); }
            $renews=$facts['auto_renew']??null;
            $f['Registrar auto-renew']=Facts::row(Facts::flag($renews),sub:match($renews) {null=>$unread,false=>self::registrarRenewOff($d),default=>self::help()['Registrar auto-renew']});
        }
        $job=($id=ObservationWork::currentId($d))===null?null:DB::table('domains_observation_work')->find($id);
        // An ended domain won't sync again, so it keeps its last read and shows no row without one.
        if (!self::unconfirmedRegistration($d)&&($registered||$job||$d->last_synced_at)&&(!self::ended($d)||$d->last_synced_at)) { $f['Last sync']=match(true) {
            $paused=>Facts::row('Paused',sub:'Demo registrar is off while Enom Test mode is on',tone:'warning'),
            $sync==='failed'=>Facts::row($read->nextCheck!==null?self::COULDNT_READ:'Read stopped',tone:'danger'),
            default=>['at'=>$d->last_synced_at?->getTimestamp(),...Facts::row($d->last_synced_at ? StaffTime::at($d->last_synced_at->getTimestamp()) : null,
                sub:$job&&HoldingObservationWork::reading($job,app(Clock::class)->now()->getTimestamp())
                    ?($d->last_synced_at?'Syncing now':Missing::fills('when this sync finishes'))
                    :($d->last_synced_at?null:Missing::fills('within a day')))],
        }; }
        $user=$d->user;
        $f['Customer']=$user?Facts::row(trim($user->first_name.' '.$user->last_name)?:$user->email,sub:$user->email,
            url:Facts::url(fn()=>\App\Admin\Resources\UserResource::getUrl('edit',['record'=>$user->id]))):Facts::row(null,sub:'Customer account not found. Check the Users page.');
        $service=\App\Models\Service::find($d->service_id);
        $f['Service']=$service?Facts::row($d->domain.' registration',sub:'Service #'.$service->id,
            url:Facts::url(fn()=>\App\Admin\Resources\ServiceResource::getUrl('edit',['record'=>$service->id]))):Facts::row(null,sub:'Service #'.$d->service_id.' not found. Check the Services page.');
        // The customer's page prints the same renewal invoice, due day and Auto Pay answer; staff get their own link. An open, paid or returned renewal stays the invoice shown; any other gives way to another open one. A pending order has no renewal yet.
        $now=app(Clock::class)->now();$state=str_ends_with($d->status,'_pending')?null:DomainStates::project($d,$edits['reads']??DomainStateInputs::one($d),$now);$shared=$state?->invoiceLink;$open=$shared['open']??false;
        $other=isset($shared['status'])&&($open||$shared['paid'])?null:DB::table('domains_operations as o')->join('invoices as i','i.id','=','o.invoice_id')->where('o.domain_id',$d->id)
            ->where('o.service_id',$d->service_id)->where('i.status','pending')->where(fn($q)=>$q->where('o.action','!=','renew')->when($pending,fn($q)=>$q->orWhereNotIn('o.state',RequestStatus::FINISHED)))->max('i.id');
        $invoice=$other===null?(isset($shared['status'])?$shared:null):['id'=>(int)$other,'status'=>'pending','action'=>'open'];
        if ($policy!==null&&!self::ended($d)) {
            $unread=self::CHECK_KEY; try { $renewal=RenewalStop::read($d); } catch (\Throwable $error) { $renewal=null; $unread=self::nextStep(self::unreadable($error,(int)$d->id)); }
            $cancel=$renewal&&$renewal['cancel']->contains('service_id',$d->service_id);
            $off=match(true) {$renewal===null=>null,RenewalStop::adopted($renewal)=>'Set at import',$pending=>'Until import',
                RenewalStop::blocksExisting($renewal)=>'Service cancellation pending',$cancel=>'Cancels at period end',
                (bool)($policy['renewals_stopped']??false)=>'Stopped by staff',RenewalStop::ownerOff($renewal)=>self::OWNER_OFF,
                self::accountRenewalsOff($d)=>self::ACCOUNT_RENEWALS_OFF,
                AdoptionRenewalEligibility::unproven($d)=>AdoptionRenewalEligibility::STAFF,default=>null};
            $f['Renewal']=$renewal===null?Facts::row(null,sub:$unread,help:self::help()['Renewal']):Facts::row($off?'Off':'On',sub:$off,help:self::help()['Renewal']);
            $f['Renewal price']=self::price($d,$service,$observation);
            if ($renewal !== null) {
                $autoPay = \Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalAutoPay::ready($service);
                // Off: the line gives the reason. On: the customer's words.
                $f['Renewal']['sub'] = $off ?: (\Paymenter\Extensions\Servers\Domains\Presentation\RenewalPayment::setting(DomainStates::invoicesScheduled($d), $d->price_mode === 'complimentary', $autoPay ? (string) $service->billingAgreement->name : null) ?: null);
                $f['Renewal']['help'] = null;
            }
            $expired=BillingCalendar::reached($d->provider_expires_at?->format('Y-m-d'), app(Clock::class)->now()->setTimezone(new \DateTimeZone('UTC')));
            $fenced=RenewalOwnership::blocked($d);
            $f['Renewal']['ownerOff']=!$fenced&&$off===self::OWNER_OFF;
            if ($fenced) { $f['Renewal']['sub']=ObligationAlerts::LABELS[RenewalOwnership::REVIEW]; $f['Renewal']['help']=null; }
            // An ownership fence pauses collection too; existing debt stays accessible in Open invoice.
            if ($fenced&&$open&&\Paymenter\Extensions\Servers\Domains\Holding\Retention\DepartureChecks::suspected($d)) {
                $owed=\App\Models\Invoice::findOrFail($shared['id']);
                $name=Facts::invoiceName((int)$owed->id);$name=ctype_digit($name)?'Invoice #'.$name:$name;
                $rest=($shared['status']==='processing'?' ('.DomainPage::invoiceWord('processing').')':'').', '.MoneyDisplay::charge((string)$owed->total, $owed->currency_code).($owed->due_at?', due '.StaffTime::day($owed->due_at):'').'.';
                // This line names the open renewal invoice and links it, so Billing does not list it again. The link
                // becomes the row's Open invoice action; the name stays in the sentence.
                $url=Facts::invoiceUrl((int)$owed->id);
                $f['Next invoice']=[...Facts::row('Paused'),'sub'=>$url?new \Illuminate\Support\HtmlString(e($name.$rest).' <a class="fi-link domains-link" href="'.e($url).'">Open invoice</a>'):$name.$rest];
                $invoice=null;
            }
            elseif (!$fenced&&($shared['due']??null)!==null) { $f['Next invoice']=['due'=>$shared['due'],...Facts::row(StaffTime::due($shared['due'],StaffTime::pastDue($shared['due'],$now)))]; }
            // An invoice whose day passed was not issued.
            elseif (!$fenced&&!$off&&!$expired&&$state?->renewal==='On'&&$state->cycle===null&&BillingCalendar::passed($state->calendar['issue']??null,$now->setTimezone(new \DateTimeZone('UTC')))) { $f['Next invoice']=Facts::row(null,sub:'Not issued. Check Renewals on the registrar account.'); }
            // The customer's page shows the same: a restore fee instead of the renewal rows in redemption.
            if (DomainStates::managed($d,null,BillingCalendar::daysLeft($d->provider_expires_at?->format('Y-m-d'),app(Clock::class)->now()))[0]==='redemption') {
                unset($f['Renewal'],$f['Renewal price'],$f['Next invoice']);
                if (($fee=AfterExpiry::fee($d))!==null) { $f['Restore fee']=Facts::row($fee); }
            }
        }
        if ($invoice) {
            $covers=match(true) {$invoice!==$shared=>null,array_key_exists('autoPay',$edits)=>$edits['autoPay'],default=>DomainStates::autoPay($d,$state,app(Clock::class))};
            $f['Open invoice']=[...Facts::row(Facts::invoiceName($invoice['id']),sub:DomainPage::invoiceWord($invoice['status']),url:Facts::invoiceUrl($invoice['id'])),'action'=>$invoice['action'],'state'=>$invoice['status'],'covers'=>$covers];
            if ($covers!==null) { $f['Auto Pay']=Facts::row(DomainPage::autoPayWord($covers)); }
        }
        if ($registered && ($families['read_failed']??($sync==='failed'))) {
            foreach (['Expires','In registrar account','Transfer lock','WHOIS privacy','Registrar auto-renew'] as $label) {
                if (isset($f[$label])&&$f[$label]['value']===null) { $f[$label]['sub']=null; }
            }
        }
        return self::alerts($d,$f,$notice,$shownAlert);
    }
    public const REGISTRAR_RENEW_HELD="The registrar's auto-renew stays off while renewals are off for this registrar account. No renewal invoice goes out.";
    public const ACCOUNT_RENEWALS_OFF='Renewals are off for this registrar account. No renewal invoice goes out.';
    /** The account's Renewals switch is off for a billed domain: the same rule as the account's Managed domains waiting row. */
    public static function accountRenewalsOff(Domain $d, ?Account $account=null): bool
    {
        if (!$d->billing_managed||!$d->server_id) { return false; }
        try {
            $account??=Account::where('server_id',$d->server_id)->where('registrar_key',$d->registrar_key)->first();
            return $account!==null&&!RegistrarRegistry::settings(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding($account))->renewalsOn();
        } catch (\Exception) { return false; }
    }
    /** Safe cause text shared by the domain page and the list. Unknown saved kinds still need review. With the domain, a stopped sync names the control these staff have. */
    public static function alertCause(string $code, ?Domain $d=null): string
    { if($code==='departure_review'&&$d){$a=\Paymenter\Extensions\Servers\Domains\Holding\Retention\DepartureChecks::attention($d,app(Clock::class)->now()->getTimestamp());return ($a['state']==='delayed'?'Delayed. ':'').'Check the departure. Not in our registrar account. Expires '.(\Paymenter\Extensions\Servers\Domains\Presentation\Fact::day($a['expiry'])?->text??'unknown').'.';} return $code==='observation_review'?'Sync stopped. '.self::stoppedStep($d):(ObligationAlerts::LABELS[$code]??'Domain alert needs review.'); }
    /** One domain's staff inputs, read once while its page is drawn. */
    private static function inputs(Domain $d): array
    { return AccountPageReads::get(__METHOD__,(int)$d->id,fn()=>StaffDomainInputs::for([$d])[$d->id]); }
    /** Puts each cause under its row, collecting causes without a row on the Open alerts row. */
    private static function alerts(Domain $d, array $f, array|false|null $notice, ?string $shownAlert): array
    {
        // The head names a held order, or the top alert when no notice takes its place, so a review alert on a row would only repeat them.
        $inputs=self::inputs($d); $status=self::status($d,$inputs);
        if ($notice===false) { $notice=DomainNotices::notice($d); } $resumeNotice=$notice['resume']??false;
        $op=$d->latestAcquisition; $named=$op&&in_array($op->state,['held','uncertain'],true)&&in_array($d->status,StaffDomainStatus::ACQUIRING,true)?(int)$op->id:(in_array($status['alert'],['operation_review','held_obligation'],true)&&($notice===null||($notice['resume']??false))?$status['request']:null);
        // One link at a time: another held request stays in the rail, and the head names it once this one clears.
        $rows=array_filter($inputs['alerts'],fn(array $a)=>!(in_array($a['code'],['operation_review','held_obligation'],true)&&$named!==null&&($a['request']===$named||$named===$status['request'])));
        foreach (array_unique(array_column($rows,'code')) as $code) {
            // A request beside a stopped read and a late payment each have their own notice.
            if ($code===$shownAlert||$code==='acquisition_late_money'||$code==='observation_review'&&self::unconfirmedRegistration($d)) { continue; }
            [$row,$tone]=self::ALERTS[$code]??[null,'warning']; $cause=self::alertCause($code,$d);
            // The row sends staff to the same place the head would.
            $request=in_array($code,['operation_review','held_obligation'],true)?array_values(array_filter($rows,fn(array $a)=>$a['code']===$code&&$a['request']!==null))[0]['request']??null:null;
            if ($request!==null) {
                $cause=str_replace('Check the request','Check request #'.$request,$cause);
                // A rejected request that is not closed failed; the row says so instead of asking staff to check it.
                $failed=Operation::whereKey($request)->where('domain_id',$d->id)->where('state','rejected')->first();
                if ($code==='operation_review'&&$failed&&!RequestStatus::closed($failed->state,$failed->safe_code)) { $cause='Request failed. Check request #'.$request.'.'; }
            }
            if (!isset($f[$row])) {
                $notice=$f['Open alerts']??Facts::row([],tone:$tone);
                $notice['value']=array_values(array_unique([...$notice['value'],$cause]));
                $notice['tone']=$notice['tone']==='danger'?'danger':$tone;
                $f['Open alerts']=$notice;
                continue;
            }
            $fact=$f[$row];
            if ($code==='observation_review'&&(str_ends_with((string)$fact['sub'],'Stopped until resumed.')||($resumeNotice&&in_array($fact['value'],['Read stopped',self::COULDNT_READ],true)))) { continue; }
            if ($fact['sub']!==null&&$fact['sub']!==$cause) { $fact['plain']??=StaffDomainStatus::sentence($fact['sub']); }
            $fact['sub']=$fact['sub']===null||$fact['sub']===$cause?$cause:StaffDomainStatus::sentence($fact['sub']).' '.$cause;
            $fact['tone']=$fact['tone']==='danger'?'danger':$tone; $fact['alert']=true;
            if ($request!==null) { $fact['request']=$request; }
            $f[$row]=$fact;
        }
        return $f;
    }
    /** The customer's status words and the staff next step (StaffDomainStatus). $inputs (StaffDomainInputs) are passed by the list and the filter, which batch them. */
    public static function status(Domain $d, ?array $inputs=null): array
    {
        $inputs??=self::inputs($d); $op=$d->latestAcquisition;
        // Staff read the same clock as the customer pages, so both agree on the expiry day.
        // Saved request data that can't be read must not break the list.
        // The customer reads an unpaid cancel as plain Cancelled. Staff still check the closed order until it is retired,
        // so staff drop the unpaid mark and skip its payment read.
        try { $order=OwnedDomains::order($d,$op,$inputs['invoice'],$inputs['closed'],[],$inputs['order_money']); } catch (\Throwable) { $order=[]; }
        unset($order['unpaid']);
        [$state,$reason]=OwnedDomains::orderStatus(DomainStates::managed($d,$op,BillingCalendar::daysLeft($d->provider_expires_at?->format('Y-m-d'),app(Clock::class)->now())),$d,$order);
        $shared=['key'=>DomainStatus::key($state),...DomainStatus::for($state,$reason)];
        if ($inputs['late']) { return StaffDomainStatus::late($shared); }
        return StaffDomainStatus::for($shared,$state,$d,$op,$inputs['alerts'],$inputs['renewal'],$inputs['waiting'],$inputs['orders_off']??false,$inputs['accounts']??null,$inputs['release']??null);
    }
    /** The domain's own state word, the same in the list's Status column and the domain page head (P-STA-11, P-JOB-1).
     * A sync problem or a missing account is a job: the Note and the page notice say it, never the state. */
    public static function state(array $status): State
    { return State::forKey((string)($status['key']??''))??State::UnderReview; }
    /** The status reason, then the staff step, as sentences. */
    public static function statusLine(array $status): ?string
    { return implode(' ',array_map(StaffDomainStatus::sentence(...),array_filter([$status['reason'],$status['step']])))?:null; }
    /** The Note in the Domains list: the status line, or what a sync problem needs. $act: staff have a job here, so the note is amber.
     * 'next': when the automatic check this note waits on runs (a failed read's daily retry, or the request's registrar check), a time the list shows after it.
     * The Registrar column is hidden by default, so a missing registrar account leads the note. $read: the domain's read state, else read here.
     * @return array{text:?string,act:bool,next:?int} */
    public static function note(array $status, ?string $sync, bool $noAccount=false, ?Domain $d=null, ?ReadState $read=null): array
    {
        $line=self::statusLine($status); $retry=self::retry($sync,$noAccount,$d,$read);
        $act=self::acts($status,$sync,$noAccount,$retry!==null);
        // A daily retry needs nothing from staff, so the row's own step stays first.
        $text=match(true) { $line!==null=>$sync==='failed'&&!str_contains($line,'Sync ')&&$retry===null?'Sync stopped. '.$line:$line,
            $retry!==null=>$retry->reason,$sync==='failed'=>'Sync stopped. '.self::stoppedStep($d,' on the domain'),
            $sync==='paused'=>'Sync paused.',default=>null };
        return ['text'=>$noAccount?trim(self::NO_ACCOUNT.' '.$text):$text,'act'=>$act,'next'=>$line===null?$retry?->nextCheck:$status['next']??null];
    }
    /** Whether the Note asks staff to act (note()'s act), without its words: the Needs attention filter and count read only this. */
    public static function act(array $status, ?string $sync, bool $noAccount=false, ?Domain $d=null, ?ReadState $read=null): bool
    { return self::acts($status,$sync,$noAccount,self::retry($sync,$noAccount,$d,$read)!==null); }
    /** $retries: a stopped sync retries daily, which needs nothing from staff. */
    private static function acts(array $status, ?string $sync, bool $noAccount, bool $retries): bool
    {
        if ($noAccount) { return true; }
        $line=self::statusLine($status);
        return match(true) { $line!==null=>$sync==='failed'&&!str_contains($line,'Sync ')&&!$retries||$status['act'], $retries=>false, default=>$sync==='failed' };
    }
    /** The read state of a stopped sync that reads again daily by itself. With no account nothing reads again, so a missing account adds no row query. */
    private static function retry(?string $sync, bool $noAccount, ?Domain $d, ?ReadState $read): ?ReadState
    {
        if ($noAccount||$sync!=='failed'||$d===null) { return null; }
        $read??=ReadStates::read($d); return $read->nextCheck===null?null:$read;
    }
    public const ADD_CONTACTS='Add them with Edit';
    /** Keep the existing contact details. Hide the Edit hint unless there is a specific prerequisite. */
    public static function whileHeld(array $facts, ?string $first): array
    {
        if (($facts['Contacts']['sub']??null)===self::ADD_CONTACTS) {
            $facts['Contacts']['sub']=$first===null?null:$first.', then add them with Edit.';
        }
        return $facts;
    }
    /** The account's Orders switch is off, or this one domain's renewals are paused. */
    private const ORDERS_OFF='Orders off';
    private const ORDERS_PAUSED='orders paused';
    /** Words a head uses for each (RequestFacts, DomainEditActions, Labels). */
    private const ORDERS_WORDS=[self::ORDERS_OFF=>['orders are off','turn orders on','orders off'],self::ORDERS_PAUSED=>[self::ORDERS_PAUSED]];
    /** What the head already says about orders, the Registrar row leaves out. $said: the head's plain text. */
    public static function besideHead(array $facts, ?string $said): array
    {
        $said=strtolower((string)$said);
        foreach (self::ORDERS_WORDS as $row=>$words) {
            if (!array_filter($words,fn(string $w)=>str_contains($said,$w))) { continue; }
            // An alert's tone starts after the plain words (ViewDomain::words), so both drop the same text.
            foreach (['sub','plain'] as $key) { if (isset($facts['Registrar'][$key])) { $facts['Registrar'][$key]=str_replace(', '.$row,'',$facts['Registrar'][$key]); } }
        }
        return $facts;
    }
    /** The acquisition request owns recovery until this registration has been confirmed. */
    public static function unconfirmedRegistration(Domain $d): bool
    { return $d->status==='registration_pending'&&$d->latestAcquisition?->action==='register'&&in_array($d->latestAcquisition->state,['pending','uncertain'],true); }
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
        } catch (\Throwable $error) { return ['text'=>self::unreadable($error,(int)$d->id),'stopped'=>true]; }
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
        if (self::ended($d)||$d->status==='departed') { return null; }
        if(!$accountLoaded){$account??=self::account($d);}
        if ($account&&DemoData::syncPaused($d,$account)) { return 'paused'; }
        return !self::unconfirmedRegistration($d)&&($stopped??ReadStates::read($d)->stopped)?'failed':null;
    }
    /** A value the last registrar read left out. The staff domain page says it once, above the sheet, when the read is late. */
    public const NOT_RETURNED='Registrar did not return it. Check the domain at the registrar.';
    /** Why a value read from the registrar is Missing: after a stopped sync, what failed while it reads again daily, else the step. */
    public static function unread(Domain $d, ?string $sync, ReadState $read): string
    {
        return $d->adoptionPending()?Missing::fills('after import'):match($sync) {'paused'=>Missing::fills('when sync resumes'),'failed'=>$read->nextCheck!==null?$read->reason:'Sync stopped. '.self::stoppedStep($d),
            default=>$d->last_synced_at?self::NOT_RETURNED:Missing::fills('within a day')};
    }
    private const ASK_RESUME='Ask staff who can resume sync.';
    /** The Last sync value while a stopped read retries daily. The page drops it under the read notice, as it drops Read stopped. */
    public const COULDNT_READ="Couldn't read";
    /** The step for a stopped sync off the page notice, chosen as restart() does: Sync now when the page shows it, else Resume sync, else who can. */
    private static function stoppedStep(?Domain $d, string $where=''): string
    { return $d!==null&&self::syncNow($d)?'Use Sync now'.$where.'.':(self::canResume()?'Use Resume sync'.$where.'.':self::ASK_RESUME); }
    /** The control that clears a record hold. Resume sync needs a job row. Sync now can set a hold with no row, and its own complete read clears it. */
    public static function restart(Domain $d, bool $available=true): string
    {
        if ($reason=ObservationWork::resumeBlocked($d)) { return $reason; }
        if (self::syncNow($d)) { return 'Use Sync now.'; }
        if (ObservationWork::currentId($d)!==null) { return $available&&self::canResume()?'Use Resume sync below.':self::ASK_RESUME; }
        return 'Ask staff who can sync this domain.';
    }
    private static function canResume(): bool { return Staff::can(StaffOperationReview::permission('resume_observation')); }
    /** The domain sits on a registrar's test account. */
    public static function test(Domain $d): bool { return self::account($d)?->environment==='test'; }
    /** Whether the page shows Sync now, so a row may tell staff to use it. */
    public static function syncNow(Domain $d): bool { return Staff::can('admin.domains.manage')&&$d->status==='active'; }
    public static function account(Domain $d): ?Account
    {
        return Account::where('server_id',$d->server_id)->where('registrar_key',$d->registrar_key)->where('account_fingerprint',$d->account_fingerprint)->first();
    }
    /** The annual price row and the amount of one scheduled payment. */
    private static function price(Domain $d, ?\App\Models\Service $service, ?array $observation): array
    {
        if (!$service) { return Facts::row(null,sub:'Needs the linked service. Check the Services page.'); }
        if (!in_array($d->price_mode,['standard','complimentary'],true)) { return Facts::row(null,sub:'No renewal price set. Check the linked service.'); }
        $code=$observation['adoption_review']['price']??null;
        if ($code==='retained_renewal') { $code=null; }
        $company=\Paymenter\Extensions\Servers\Domains\Dns\CompanyLabels::company();
        $amount=null;
        if ($d->price_mode==='complimentary') {
            $amount=MoneyDisplay::charge((string)$service->price,$service->currency_code ?: 'USD');
        } elseif ($service->currency_code==='USD') {
            try { $amount=MoneyDisplay::charge(\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\HolderPricing::shown($d,$service,app(Clock::class)->now())); } catch (\Throwable) {}
        }
        $annual=MoneyDisplay::perYear($amount);
        return Facts::row($d->price_mode==='complimentary'?\Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryAccounts::LABEL:$annual,
            sub:match(true) {$code==='below_cost'=>'Below cost',$code!==null=>'Cost missing',$d->price_mode==='complimentary'=>'Standard renewal price '.$annual.'. '.($company!==''?$company.' covers':'We cover').' registrar costs.',$amount===null=>'No renewal price set. Check the linked service.',default=>null},
            tone:$code===null?null:'danger');
    }
    /** The rows a change runs on, each with its setting. */
    public const CHANGES=['Contacts'=>'contacts','Nameservers'=>'nameservers','Transfer lock'=>'lock','WHOIS privacy'=>'privacy','DNS records'=>'dns','Email auth code'=>'auth_code_email'];
    /** Progress takes its own line under a row's words, so Contacts keeps its email; a Missing cause gives way to it. A settled or replaced result says nothing.
     * A stopped change reads its request's line, never the sentence written for the customer. It names its request only when that is $named, the one the head names (headRequest),
     * so the page sends staff to one request, and to none when none needs them. */
    public static function withProgress(array $facts, array $progress, ?int $named=null): array
    {
        foreach (self::CHANGES as $label=>$section) {
            $line=self::progress($progress,$section,$named);
            if (!isset($facts[$label])||$line===null) { continue; }
            if ($facts[$label]['value']===null) { $facts[$label]['sub']=$line['text']; $facts[$label]['stopped']=in_array($line['tone'],['danger','warning'],true); continue; }
            $facts[$label]['progress']=$line;
        }
        return $facts;
    }
    /** @return ?array{text:string,request:?int,waiting:bool,tone:?string,state?:State} A section's newest change, or null when its row shows none. DNS and SRV records share one row. */
    public static function progress(array $progress, string $section, ?int $named=null): ?array
    {
        $row=$progress[\Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementProgress::setting($section)]??null;
        if ($row===null||($row['settled']??false)||($row['replaced']??false)) { return null; }
        if (isset($row['queued'])) {
            return AccountPageReads::get(__METHOD__,$row['id'],static function()use($row){
                $op=Operation::findOrFail($row['id']);
                $status=RequestFacts::status($op);
                $state=RequestRows::state($status,$op);
                $count=$row['queued'];
                $text=$state===State::Queued?'Request #'.$row['id'].' · '.$count.($count===1?' change':' changes').' pending':($status['reason']??$state->label());
                return ['text'=>$text,'request'=>null,'waiting'=>true,'tone'=>null,'state'=>$state];
            });
        }
        $stopped=isset($row['outcome']); $request=$stopped&&$row['id']===$named?$row['id']:null;
        $text=$stopped?StaffDomainStatus::sentence($row['outcome']).($request===null?'':' Check request #'.$request.'.'):str_replace(\Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementProgress::ENTER_CODE,'',$row['text']);
        // A stopped change failed, or needs a check when the registrar never confirmed it; it never reads as done.
        $tone=$row['tone']??null; if ($stopped&&!in_array($tone,['danger','warning'],true)) { $tone=$row['outcome']===RequestStatus::UNCONFIRMED?'warning':'danger'; }
        return ['text'=>$text,'request'=>$request,'waiting'=>(bool)($row['pending']??false),'tone'=>$tone,...(($row['slow']??false)?['delayed'=>true]:[])];
    }
    /** A count above the glue detail: "1 of 2 differs." */
    public static function differs(int $count, int $of): string
    { return $count.' of '.max($count,$of).' '.($count===1?'differs':'differ').'.'; }
}
