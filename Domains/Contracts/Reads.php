<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Contracts;
use App\Models\{Service,User};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{Accounts,Profiles,RegistrarRegistry};
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\{AutoPayAuthorization, DomainBilling, RenewalCycles, RenewalStop};
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\{RenewalAttempt, RenewalRetries};
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\{DomainStates,OwnedDomains};
use Paymenter\Extensions\Servers\Domains\Holding\Identity\DomainReservations;
use Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryAccounts;
use Paymenter\Extensions\Servers\Domains\Presentation\DomainStatus;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\{DomainDecisions, DomainNote, PageNotice, StaffDomainInputs};
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\Labels;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\ReminderTemplates;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationEvent;

/** Published reads for native consumers: native keys in, plain values out. No tables, models or policy cross this line. */
final class Reads
{
    /** @return array{issue:int,due:int} Days before the end of the paid term. */
    public static function invoiceDays(): array
    { return \Paymenter\Extensions\Servers\Domains\Renewal\BillingCalendar::timing(); }

    /** Unissued customer bills for the current term, keyed by owned domain id. Days are estimates under today's settings.
     * @param list<int> $domainIds Up to 250 ids.
     * @return array<int,array{state:string,reason:?string,planned_issue:?string,planned_due:?string,planned_charge:?string,charge_state:string,
     *     credit_cover:?array{currency:string,balance_minor:int,invoice_minor:int,charge_without_credit:string}}> */
    public static function plannedRenewals(User $owner, array $domainIds): array
    { return app(DomainBilling::class)->plannedRenewals($owner, $domainIds); }

    /** Earliest grant deadline among accounts selling or retaining scheduled renewals. */
    public static function renewalAutoPayCutoff(string $expiry): ?int
    {
        $stops = [];
        foreach (Account::all() as $account) {
            $key = $account->registrar_key;
            if (isset($stops[$key]) || !Profiles::of($key)) { continue; }
            if (Accounts::salesStop($account) && !self::hasRenewals($account)) { continue; }
            $stops[$key] = RenewalRetries::autoPayUntil(RegistrarRegistry::renewalUntil($key, $expiry))->getTimestamp();
        }
        return $stops ? min($stops) : null;
    }

    private static function hasRenewals(Account $account): bool
    {
        $held = Domain::where('server_id',$account->server_id)->where('account_fingerprint',$account->account_fingerprint)
            ->where('billing_managed',true)->whereIn('status',Domain::REGISTERED)
            ->whereHas('service',fn($q)=>$q->where('status','active')->whereDoesntHave('cancellation'));
        foreach ($held->lazyById() as $domain) {
            if (!RenewalStop::stopped(['domain'=>$domain,'policy'=>RenewalStop::policy($domain),'cancel'=>collect()])) { return true; }
        }
        return false;
    }

    /** SQL for a native services row: the registrar expiry Domains holds, else the service's own. */
    public static function effectiveExpirySql(): string
    { return 'COALESCE((SELECT provider_expires_at FROM '.(new Domain)->getTable().' WHERE service_id = services.id), services.expires_at)'; }
    /** The same expiry for one service, as a Y-m-d day. */
    public static function effectiveExpiry(Service $service): ?string
    { return Domain::where('service_id',$service->id)->first(['provider_expires_at'])?->provider_expires_at?->format('Y-m-d') ?? $service->expires_at?->toDateString(); }
    /** An issued Domains request is bound to this invoice. */
    public static function ownsInvoice(int $invoiceId): bool { return Operation::where('invoice_id',$invoiceId)->exists(); }
    /** Open renewal only. last_payment and near describe the renewal deadline enforced by the invoice gate.
     * early_close_at is when this unpaid invoice can close sooner, in Unix seconds, or null. closing: that time has passed and it is about to be cancelled.
     * renews_later: the domain can still renew after that.
     * agreement_id is the saved method its service renews with. */
    public static function renewalPayment(int $invoiceId, int $ownerId): ?array
    {
        $op = Operation::where(['invoice_id'=>$invoiceId,'action'=>'renew','state'=>'waiting'])->first();
        if (!$op) { return null; }
        $domain = $op->domain()->nativeOwner($ownerId)->first();
        $now = app(Clock::class)->now();
        if (!$domain || (int)$op->invoice?->user_id !== $ownerId) { return null; }
        $deadline = DomainStates::requestPayment($op, $domain, $now);
        if (isset($deadline['why'])) { return null; }
        return ['domain'=>$domain->domain,...$deadline,'near'=>DomainStates::near($deadline['last_payment'],$now),'renews_later'=>DomainStates::renewsLater(RenewalStop::read($domain)),'agreement_id'=>$domain->service?->billing_agreement_id];
    }

    /** Cancellation times for one owner's invoice list. Omit invoices without an early_close_at.
     * @param list<int> $invoiceIds
     * @return array<int,int> Unix seconds keyed by invoice id. */
    public static function earlyRenewalClosures(array $invoiceIds, int $ownerId): array
    {
        if (!$invoiceIds) { return []; }
        $now = app(Clock::class)->now();
        $ops = Operation::whereIn('invoice_id', $invoiceIds)->where(['action'=>'renew', 'state'=>'waiting'])
            ->get()->filter(fn(Operation $op) => RenewalCycles::early($op, $now) !== null);
        $ops = $ops->load([
            'domain' => fn($q) => $q->nativeOwner($ownerId)->with('service'),
            'invoice' => fn($q) => $q->where('user_id', $ownerId)->with('items', 'transactions'),
        ])->filter(fn(Operation $op) => $op->domain && $op->invoice);
        $attempts = RenewalAttempt::loaded($ops);
        $times = [];
        foreach ($ops as $op) {
            if (!isset($attempts[$op->id])) { continue; }
            $dates = rescue(static fn() => DomainStates::requestPayment($op, $op->domain, $now, $attempts[$op->id]));
            if (isset($dates['early_close_at'])) { $times[(int) $op->invoice_id] = $dates['early_close_at']; }
        }
        return $times;
    }

    /** The unpaid renewal on this invoice that the owner ordered before its bill was due to come: its domain and the expiry it keeps
     * when the invoice is cancelled. A part payment leaves it unpaid. Null for a scheduled renewal and any other invoice. @return ?array{domain:string,expires:string} */
    public static function earlyRenewal(int $invoiceId): ?array
    {
        $op = Operation::where(['invoice_id'=>$invoiceId,'action'=>'renew','state'=>'waiting'])->with('domain','invoice')->first();
        if ($op?->invoice?->status !== 'pending' || RenewalCycles::early($op) === null) { return null; }
        return ['domain'=>$op->domain->domain,'expires'=>$op->base_expires_at->format('Y-m-d')];
    }

    /** Whether only a payment pause keeps Auto Pay from this renewal invoice, as the domain page says. False for a renewal it may not collect,
     * such as one the customer asked for. The whole permission check runs, so ask only while the gateway takes no payments. */
    public static function autoPayPaused(int $invoiceId): bool
    { return (new AutoPayAuthorization(app(Clock::class)))->answer($invoiceId)['paused']; }

    /** Any of these native services is a Domains holding, whatever its state. */
    public static function hasHoldingForServices(array $serviceIds): bool { return Domain::whereIn('service_id',$serviceIds)->exists(); }
    /** A live registrar account exists, enabled or not. */
    public static function hasLiveAccount(): bool { return Account::where('environment','live')->exists(); }
    /** 'pending' when the name waits on this user's unfinished order, 'reserved' for another account, null when it is free, freed by a returned payment, or registered. */
    public static function reservationStatus(string $name, ?User $user): ?string
    {
        $d=Domain::where('reservation_name',$name)->first(['id','status','provenance','provider_domain_id','provider_expires_at']);
        if($d===null||$d->status==='active'||str_starts_with((string)$d->status,'transfer_')||in_array('adoption_pending',[$d->status,$d->provenance],true)
            ||$d->provider_domain_id!==null||$d->provider_expires_at!==null||!DomainReservations::held($name)){return null;}
        return self::owner($d,$user)?'pending':'reserved';
    }
    /** 'mine' when this user's account holds the name here, 'other' when another account does, else null. Held is registered, in transfer or
     * in import through this site, so it cannot be transferred in; a name an unfinished registration keeps is reservationStatus's. */
    public static function heldHere(string $name, ?User $user): ?string
    {
        $d=Domain::where('reservation_name',$name)->first(['id','status','provenance','provider_domain_id','provider_expires_at']);
        if($d===null||!(in_array($d->status,['active','transfer_pending'],true)||$d->adoptionPending()
            ||$d->provider_domain_id!==null||$d->provider_expires_at!==null)){return null;}
        return self::owner($d,$user)?'mine':'other';
    }
    private static function owner(Domain $d, ?User $user): bool { return $user!==null&&Domain::whereKey($d->id)->nativeOwner($user->id)->exists(); }
    /** Active domain names in this account, lower case and sorted. */
    public static function activeNames(User $user): array
    {
        return Domain::nativeOwner($user->id)->where('status','active')->orderBy('domain')->pluck('domain')
            ->map(fn($name)=>rtrim(strtolower((string)$name),'.'))->filter()->unique()->values()->all();
    }
    /** Staff status of domain services, read under the current staff grant as the Domains list reads its rows: 200 at a time.
     * Services without a holding, or every service without view access, are left out. $notes: also the short note the Domains list shows
     * beside the status, null with nothing to say. It costs two more reads for every 200 services.
     * @param list<int> $serviceIds @return array<int,array{label:string,tone:string,tooltip:?string,note?:?string}> */
    public static function staffServiceStatuses(array $serviceIds, bool $notes=false): array
    {
        if (!self::staffCanView()) { return []; }
        $statuses=[];
        Domain::whereIntegerInRaw('service_id',$serviceIds)->with(['latestAcquisition'=>fn($q)=>$q->withAcquisitionStep()])->chunkById(200,function($page)use(&$statuses,$notes):void{
            $inputs=StaffDomainInputs::for($page); $rows=$notes?DomainNote::rows($page,$inputs):[];
            foreach($page as $d){$status=$rows[$d->id]['status']??DomainDecisions::status($d,$inputs[$d->id]);
                $statuses[(int)$d->service_id]=['label'=>$status['label'],'tone'=>$status['tone'],'tooltip'=>DomainDecisions::statusLine($status),...($notes?['note'=>DomainNote::short($d,$rows[$d->id]['note'])]:[])];}
        });
        return $statuses;
    }
    /** What a domain service needs now: the words of the domain page's own notice, with its link, for staff who can view domains. Null while nobody has to act.
     * @return ?array{text:string,link:?array{label:string,url:string}} */
    public static function staffServiceNotice(int $serviceId): ?array
    { return self::staffCanView()&&($d=Domain::where('service_id',$serviceId)->first())?PageNotice::said($d):null; }
    private static function staffCanView(): bool
    { try{Staff::requireView();return true;}catch(HttpException $error){if($error->getStatusCode()!==403){throw $error;}return false;} }
    /** Every word staffServiceStatuses can give, so a filter keeps a word no row shows today. @return list<string> */
    public static function staffServiceWords(): array { return array_column(DomainStatus::SET,0); }
    /** The user owns this holding by both the native service and order and the Domains record. */
    public static function ownsHolding(User $user, int $id): bool
    { try{app(OwnedDomains::class)->owned($user,$id);return true;}catch(ModelNotFoundException){return false;} }
    /** The account has a current complimentary grant. */
    public static function complimentary(User $user): bool { return ComplimentaryAccounts::authorization((int)$user->id)!==null; }
    /** The service's latest transfer request is still open and has no auth code, so Domains asks the customer for it. Never the code itself. */
    public static function transferAwaitsCode(Service $service): bool
    {
        $op=Operation::where('service_id',$service->id)->where('action','transfer')->latest('id')->first(['id','state','payload']);
        return $op!==null&&in_array($op->state,OperationEvent::UNSENT,true)&&!TransferInputs::validCode($op->payload['epp']??null);
    }
    /** Requests by id, for a host's own list of failed jobs. completed_at is when the registrar's work was confirmed, or null while it is not
     * confirmed or still needs a correction. A failure after that time belongs to a later check, not to the request itself.
     * @param list<int> $ids @return array<int,array{domain:?string,action:string,label:string,completed_at:?int}> */
    public static function requests(array $ids): array
    {
        return Operation::whereIntegerInRaw('id',$ids)->with('domain:id,domain')->get(['id','domain_id','action','state','safe_code','completed_at'])
            ->mapWithKeys(static fn(Operation $op)=>[(int)$op->id=>['domain'=>$op->domain?->domain,'action'=>$op->action,'label'=>Labels::action($op->action),
                'completed_at'=>$op->state==='succeeded'&&$op->safe_code!=='registration_correction_required'?$op->completed_at?->getTimestamp():null]])->all();
    }
    /** The stock notification templates Domains installs, as template key => field => default value. Needs no database.
     * @return array<string,array<string,mixed>> */
    public static function stockTemplates(): array { return ReminderTemplates::definitions(); }
    /** What staff must do now at a registrar, in general terms: a row while the problem lasts, none after. 'code' is one of the StaffNeeds
     * constants, 'key' names the problem for as long as it lasts, 'count' is the paid requests that wait and 'since' when it began, if known.
     * It reads saved rows only and asks for no staff grant, so a scheduled check can use it: show it only to staff.
     * @return list<array{code:string,key:string,server:int,account:string,registrar:string,count:int,since:?int,url:string}> */
    public static function needsStaff(): array { return \Paymenter\Extensions\Servers\Domains\Staff\Alerts\StaffNeeds::read(); }
    /** The domains staff must act on now, each once: those with an open alert, and those with a registrar request that waits for staff.
     * 'cause' is one of the FlaggedDomains constants: account_waits means that needsStaff() already has a row for it, and that the domain needs nothing else. 'problems' says
     * what is wrong, in few words that can stand before the domain's name, and why if that adds something. The
     * most serious comes first: paid requests, everything the domain itself needs, then its other requests. A problem is left out only when a request's row or needsStaff() says the same. 'requests' are the ids that wait for staff, and 'url' opens the domain or its
     * request. It reads the whole shop, every customer's domains. Like needsStaff() it reads saved rows only and asks for no staff grant: show it
     * only to staff who can view domains, and a customer's name only to staff who can view customers.
     * A domain whose saved data can't be read has a row that says so. If the database fails, this throws. It never gives registrar costs.
     * @return list<array{id:int,domain:string,service:?int,server:int,cause:string,problems:list<array{what:string,why:?string}>,requests:list<int>,url:string}> */
    public static function flaggedDomains(): array { return \Paymenter\Extensions\Servers\Domains\Staff\Alerts\FlaggedDomains::read(); }
}
