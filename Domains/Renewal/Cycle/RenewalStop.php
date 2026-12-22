<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal\Cycle;
use App\Models\ServiceCancellation;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeCancellation;
/** Pure predicates; write callers hold HoldingLocks. Issued obligations retain authority. */
final class RenewalStop
{
    /** Read-only presentation state; writers use the locked cancellation set. */
    public static function read(Domain $d): array
    {return ['domain'=>$d,'policy'=>self::policy($d),'cancel'=>NativeCancellation::withIntents(ServiceCancellation::where('service_id',$d->service_id)->get(),[(int)$d->service_id],true)];}
    /** Advisory reads retain unknown settings. Locked writers still use the strict encrypted cast. */
    public static function policy(Domain $d): ?array
    {try{return $d->renewal_policy??[];}catch(\Illuminate\Contracts\Encryption\DecryptException){return null;}}
    private static function settings(array $l): ?array
    {return array_key_exists('policy',$l)?$l['policy']:($l['domain']->renewal_policy??[]);}
    /** Original adoption intent remains a stop even if a native cancellation is later removed. */
    public static function adopted(array $l): bool
    {
        if ($l['domain']->provenance !== 'adopted') { return false; }
        try { return ($l['domain']->snapshot['holding']['do_not_renew'] ?? null) !== false; }
        catch (\Throwable) { return true; }
    }
    /** All future automatic renewal stops, including the owner's reversible preference. */
    public static function stopped(array $l): bool
    {return self::blocked($l)||self::ownerOff($l);}
    /** Hard stops refuse new manual as well as scheduled renewal obligations. */
    public static function blocked(array $l): bool
    {return self::offReason($l)!==null && self::offReason($l)!=='owner';}
    public static function ownerOff(array $l): bool
    {return self::settings($l)===null||(self::settings($l)['owner_auto_renew']??true)===false;}
    /** Cancellation, staff and adoption intent take precedence over the owner preference. */
    public static function offReason(array $l): ?string
    {return match(true){
        $l['domain']->status==='departed'=>'departed',
        self::settings($l)===null=>'unreadable',
        $l['cancel']->contains('service_id',$l['domain']->service_id)=>'cancellation',
        (bool)(self::settings($l)['renewals_stopped']??false)=>'staff',
        self::adopted($l)=>'adopted',self::ownerOff($l)=>'owner',default=>null};}
    /** Issued obligations survive future-only stops; adopted intent and immediate cancellation still block execution. */
    public static function blocksRenewal(array $l): bool
    {return self::adopted($l)||self::blocksExisting($l);}
    public static function blocksExisting(array $l): bool
    {return $l['cancel']->where('service_id',$l['domain']->service_id)->contains(fn($r)=>!($r instanceof ServiceCancellation)||$r->type!=='end_of_period');}
}
