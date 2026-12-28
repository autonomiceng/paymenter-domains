<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Contracts;
use App\Models\Service;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Presentation\RequestStatus;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationProjection;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{ManagementEvidence,ManagementProgress};

/** Customer notice facts. Domains decides whether a notice is due; the sender chooses the template and commits mail and marker. */
final class Notices
{
    /** Request action => notice kind, for the changes whose end gets a notice. */
    private const CHANGES = ['renew'=>'renewed','transfer'=>'transferred','lock'=>'lock','nameservers'=>'nameservers'];

    public static function boot(): void
    {
        Operation::saved(static function(Operation $op): void {
            if(isset(self::CHANGES[$op->action])){
                if($op->wasChanged(['state','confirmed_expires_at'])){self::changed((int)$op->service_id,self::CHANGES[$op->action],(int)$op->id);}
            }elseif($op->action==='register'&&$op->wasChanged(['state','safe_code','confirmed_expires_at'])){self::changed((int)$op->service_id,'domain',(int)$op->domain_id);}
        });
        Domain::saved(static function(Domain $d): void { if($d->wasChanged(['status','observation'])){self::changed((int)$d->service_id,'domain',(int)$d->id);} });
    }

    private static function changed(int $serviceId, string $kind, int $ref): void
    { DB::afterCommit(static fn()=>event(new NoticeChanged($serviceId,$kind,$ref))); }

    /**
     * Call inside the sender's transaction after locking the user, then the service. Locks the holding, then the request.
     * Null: no notice. Otherwise plain values; mark it sent as "<template>_<key>", one template per notice.
     * @return array{notice:string,key:int,domain:string,domain_id:int,expires?:string,nameservers?:list<string>,reason?:string}|null
     */
    public static function noticeFacts(Service $lockedService, string $kind, int $ref): ?array
    {
        if(DB::transactionLevel()===0){throw new \LogicException('Notice facts require the sender transaction.');}
        $change=in_array($kind,self::CHANGES,true);
        if(!$change&&$kind!=='domain'){return null;}
        $domainId=$change?Operation::whereKey($ref)->value('domain_id'):$ref;
        $d=$domainId?Domain::whereKey($domainId)->lockForUpdate()->first():null;
        if(!$d||(int)$d->service_id!==(int)$lockedService->id||(int)$d->user_id!==(int)$lockedService->user_id){return null;}
        $op=$change?Operation::whereKey($ref)->lockForUpdate()->first()
            :$d->operations()->where('action','register')->where('authority_generation',$d->authority_generation)
                ->where('account_fingerprint',$d->account_fingerprint)->latest('id')->lockForUpdate()->first();
        if(!$op||($change?(int)$op->domain_id!==(int)$d->id||(self::CHANGES[$op->action]??null)!==$kind:(int)$op->service_id!==(int)$lockedService->id)){return null;}
        $facts=$change?self::ended($op):self::registration($op,$d);
        return $facts?['key'=>(int)$op->id,'domain'=>$d->domain,'domain_id'=>(int)$d->id,...$facts]:null;
    }

    /** Only a confirmed registration with nameservers the registrar reports in use, or a contact hold. Pending, failed and uncertain never claim completion. */
    private static function registration(Operation $op, Domain $d): ?array
    {
        if($op->state==='succeeded'&&$op->confirmed_expires_at&&$d->status==='active'&&$d->provider_expires_at){
            $evidence=ObservationProjection::nameservers($d);
            // Requested nameservers do not establish the nameservers actually in use.
            if(!$evidence||$evidence->state!=='observed'||!in_array($evidence->source,['enom_getdns','namesilo_domain_info'],true)){return null;}
            return ['notice'=>'registered','nameservers'=>$evidence->nameservers,'expires'=>$op->confirmed_expires_at->format('M j, Y')];
        }
        return $op->state==='held'&&$op->safe_code==='contact_details_required'?['notice'=>'details_required']:null;
    }

    /** A renewal and a finished transfer in name the confirmed expiry; a nameserver change that ended unmade gives the domain page's reason; one cancelled on purpose sends nothing. */
    private static function ended(Operation $op): ?array
    {
        $input=$op->policy['management']['input']??[];
        if(in_array($op->action,['renew','transfer'],true)&&$op->state==='succeeded'&&$op->confirmed_expires_at){return ['notice'=>self::CHANGES[$op->action],'expires'=>$op->confirmed_expires_at->format('M j, Y')];}
        if($op->action==='lock'&&$op->state==='succeeded'&&is_array($input)&&array_key_exists('locked',$input)&&!$input['locked']){return ['notice'=>'lock_off'];}
        if($op->action==='nameservers'&&$op->state==='rejected'&&!RequestStatus::closed($op->state,$op->safe_code)){
            // The notice itself says that nothing changed, so it needs the registrar's refusal or proof that nothing was sent.
            $outcome=ManagementEvidence::outcome($op);$refused=$outcome===RequestStatus::NAMESERVERS_REFUSED;
            return !ManagementEvidence::unchanged($outcome)?null:['notice'=>'nameservers_failed','reason'=>$refused?RequestStatus::NAMESERVERS_REFUSED:ltrim(ManagementProgress::TRY_AGAIN)];
        }
        return null;
    }
}
