<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Contracts;
use App\Models\{Service,User};
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\DomainReservations;
use Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryAccounts;
use Paymenter\Extensions\Servers\Domains\Presentation\DomainStatus;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\{DomainDecisions, StaffDomainInputs};
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\ReminderTemplates;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Published reads for native consumers: native keys in, plain values out. No tables, models or policy cross this line. */
final class Reads
{
    /** SQL for a native services row: the registrar expiry Domains holds, else the service's own. */
    public static function effectiveExpirySql(): string
    { return 'COALESCE((SELECT provider_expires_at FROM '.(new Domain)->getTable().' WHERE service_id = services.id), services.expires_at)'; }
    /** The same expiry for one service, as a Y-m-d day. */
    public static function effectiveExpiry(Service $service): ?string
    { return Domain::where('service_id',$service->id)->first(['provider_expires_at'])?->provider_expires_at?->format('Y-m-d') ?? $service->expires_at?->toDateString(); }
    /** An issued Domains request is bound to this invoice. */
    public static function ownsInvoice(int $invoiceId): bool { return Operation::where('invoice_id',$invoiceId)->exists(); }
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
        return $user!==null&&Domain::whereKey($d->id)->nativeOwner($user->id)->exists()?'pending':'reserved';
    }
    /** Active domain names in this account, lower case and sorted. */
    public static function activeNames(User $user): array
    {
        return Domain::nativeOwner($user->id)->where('status','active')->orderBy('domain')->pluck('domain')
            ->map(fn($name)=>rtrim(strtolower((string)$name),'.'))->filter()->unique()->values()->all();
    }
    /** Staff status of a domain service, read under the current staff grant; null without view access or a holding.
     * @return array{label:string,tone:string,tooltip:?string}|null */
    public static function staffServiceStatus(Service $service): ?array
    { return self::staffServiceStatuses([(int)$service->id])[(int)$service->id]??null; }
    /** staffServiceStatus for many services, read as the Domains list reads its rows: 200 at a time. Services without a holding,
     * or every service without view access, are left out. @param list<int> $serviceIds @return array<int,array{label:string,tone:string,tooltip:?string}> */
    public static function staffServiceStatuses(array $serviceIds): array
    {
        try{Staff::requireView();}catch(HttpException $error){if($error->getStatusCode()!==403){throw $error;}return [];}
        $statuses=[];
        Domain::whereIntegerInRaw('service_id',$serviceIds)->with(['latestAcquisition'=>fn($q)=>$q->withAcquisitionStep()])->chunkById(200,function($page)use(&$statuses):void{
            $inputs=StaffDomainInputs::for($page);
            foreach($page as $d){$status=DomainDecisions::status($d,$inputs[$d->id]);
                $statuses[(int)$d->service_id]=['label'=>$status['label'],'tone'=>$status['tone'],'tooltip'=>DomainDecisions::statusLine($status)];}
        });
        return $statuses;
    }
    /** Every word staffServiceStatus can give, so a filter keeps a word no row shows today. @return list<string> */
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
        return $op!==null&&in_array($op->state,['waiting','queued','held'],true)&&!TransferInputs::validCode($op->payload['epp']??null);
    }
    /** The stock notification templates Domains installs, as template key => field => default value. Needs no database.
     * @return array<string,array<string,mixed>> */
    public static function stockTemplates(): array { return ReminderTemplates::definitions(); }
}
