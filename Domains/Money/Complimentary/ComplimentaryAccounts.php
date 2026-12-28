<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Money\Complimentary;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReason;
use Paymenter\Extensions\Servers\Domains\Support\AccountPageReads;
/** Owner-scoped account authorization. The native user lock serializes checkout, billing and changes. */
final class ComplimentaryAccounts
{
    public const LABEL='Complimentary';
    /** $lock requires the caller's existing native user lock; use a current read inside that transaction. */
    public static function current(int $user,bool $lock=false):?array
    {
        if($lock&&DB::transactionLevel()<1){throw new \LogicException('Current funding requires the owner transaction.');}
        $row=DB::table('domains_complimentary_accounts')->where('user_id',$user)->when($lock,fn($q)=>$q->lockForUpdate())->first();
        return $row===null?null:['revision'=>(int)$row->revision,'user_id'=>(int)$row->user_id,'enabled'=>(bool)$row->enabled,
            'actor'=>(int)$row->actor_id,'reason'=>$row->reason,'at'=>gmdate(DATE_ATOM,(int)$row->changed_at)];
    }
    public static function changes(?array $setting,bool $enabled):bool
    {return ($setting['enabled']??false)!==$enabled;}
    /** $seen is the setting revision shown at confirmation (0 when never set). */
    public static function set(int $user,User $actor,bool $enabled,string $reason,Clock $clock,?int $seen=null):void
    {
        OperationClaims::outside();$reason=trim($reason);StaffReason::require($reason);
        DB::transaction(static function()use($user,$actor,$enabled,$reason,$clock,$seen):void {
            $users=User::whereIn('id',[$user,$actor->id])->orderBy('id')->lockForUpdate()->get();
            $staff=$users->firstWhere('id',$actor->id);$staff?->setRelation('role',$staff->role()->lockForUpdate()->first());
            if(!$users->contains('id',$user)||!$staff?->hasPermission('admin.domains.fund')){throw new \DomainException('Domain funding permission required.');}
            $current=self::current($user,true);$revision=$current['revision']??0;
            if($seen!==null&&$revision!==$seen){throw new \DomainException('Someone else changed Complimentary domains. Check the setting and try again.');}
            if(!self::changes($current,$enabled)){return;}
            DB::table('domains_complimentary_accounts')->updateOrInsert(['user_id'=>$user],['revision'=>$revision+1,'enabled'=>$enabled,
                'actor_id'=>(int)$staff->id,'reason'=>$reason,'changed_at'=>$clock->now()->getTimestamp()]);
            self::audit($users->firstWhere('id',$user),$enabled,$reason);
            // Dedicated audited transition. No core service price or funded operation is rewritten.
            Domain::where('user_id',$user)->update(['price_mode'=>$enabled?'complimentary':'standard']);
        });
    }
    public static function changedAt(array $setting):\Carbon\CarbonImmutable
    {return \Carbon\CarbonImmutable::parse($setting['at'])->utc();}
    public static function nativeAuditAvailable():bool
    {return config('audit.enabled',true)&&class_exists(\OwenIt\Auditing\Events\AuditCustom::class)&&\Illuminate\Support\Facades\Event::hasListeners(\OwenIt\Auditing\Events\AuditCustom::class);}
    /** The same change in the customer's native Audit Log, through the auditing package's public custom event, as core's extension actions do. */
    private static function audit(User $customer,bool $enabled,string $reason):void
    {
        if(!self::nativeAuditAvailable()||!$customer instanceof \OwenIt\Auditing\Contracts\Auditable){return;}
        // The stock log prints "<staff> <event> User (#id)" and lists the values under it, so the reason stays whole and the header stays short.
        $customer->auditEvent=($enabled?'turned on':'turned off').' complimentary domains for';$customer->isCustomEvent=true;
        $customer->auditCustomOld=[];$customer->auditCustomNew=['reason'=>$reason];
        try{\Illuminate\Support\Facades\Event::dispatch(new \OwenIt\Auditing\Events\AuditCustom($customer));}
        finally{$customer->isCustomEvent=false;$customer->auditCustomNew=null;$customer->auditCustomOld=null;}
    }
    /** Whether this account's prices read as free, asked once for the page being drawn. Never authority for a price. */
    public static function shown(int $user):bool
    {return AccountPageReads::get(__METHOD__,$user,static fn()=>self::authorization($user)!==null);}
    /** The same answer for the customers of one list, in one read. @param list<int> $users @return array<int,true> */
    public static function among(array $users):array
    {return DB::table('domains_complimentary_accounts')->whereIn('user_id',$users)->where('enabled',true)->pluck('user_id')->mapWithKeys(static fn($id)=>[(int)$id=>true])->all();}
    public static function authorization(int $user,bool $lock=false):?array
    {
        $a=self::current($user,$lock);return ($a['enabled']??false)?$a:null;
    }
    /** The frozen operation grant survives future setting changes. */
    public static function require(array $a,int $user):void
    {
        if(($a['user_id']??null)!==$user||($a['enabled']??null)!==true||($a['revision']??0)<1||($a['actor']??0)<1
            ||!is_string($a['reason']??null)||trim($a['reason'])===''||empty($a['at'])){throw new \DomainException('Complimentary account authorization changed.');}
    }
}
