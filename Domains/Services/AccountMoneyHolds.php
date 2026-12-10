<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Services;
use App\Models\{Audit,Invoice,User};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Money\Returns\DisputeRecoveries;
/** Staff release is required because spent credit cannot distinguish fraud from a bank error. */
final class AccountMoneyHolds
{
    /** What recovery has settled for this hold, read before staff release it: lost, owed (returned money now owed back),
     * removed (taken from unused credit) and remainder (still to repay), with pending while recovery runs and its amounts
     * are not known yet. Null when the evidence can't be read. The dispute id stays internal.
     * @return ?array{lost_minor:int,owed_minor:?int,removed_minor:?int,remainder_minor:?int,pending:bool} */
    public static function recovery(Operation $op,string $key): ?array
    {
        try{$e=self::evidence($op,$key);}catch(\Throwable){return null;}
        if(!$e){return null;}unset($e['dispute_id']);
        return $e;
    }
    /** The amount the dispute behind this hold took, or null when its evidence can't be read. */
    public static function lost(Operation $op,string $key): ?int
    { try{return isset(($a=self::amounts($op,$key))['lost_minor'])?(int)$a['lost_minor']:null;}catch(\Throwable){return null;} }
    /** Amounts are final only once recovery has finished; an open retry record leaves them unknown. */
    private static function evidence(Operation $op,string $key,bool $locked=false): ?array
    {
        $result=self::amounts($op,$key,$locked);if(!$result){return null;}
        $pending=DB::table('domains_obligation_alerts')->where('alert_key',DisputeRecoveries::key('dispute_recovery',$result['dispute_id']))->whereNull('resolved_at')->exists();
        return $pending?[...$result,'owed_minor'=>null,'removed_minor'=>null,'remainder_minor'=>null,'pending'=>true]:[...$result,'pending'=>false];
    }
    private static function amounts(Operation $op,string $key,bool $locked=false): ?array
    {
        $result=null;$money=InvoiceMoney::project((int)$op->invoice_id,locked:$locked);
        foreach($money['assessments'] as $x){
            if(!hash_equals($key,DisputeRecoveries::key('account_money_hold',$x['dispute']))){continue;}
            $result??=['dispute_id'=>$x['dispute'],'lost_minor'=>$x['lost'],'owed_minor'=>0,'removed_minor'=>0,'remainder_minor'=>0];
            $result['owed_minor']+=$x['owed'];$result['removed_minor']+=$x['removed'];$result['remainder_minor']+=$x['owed']-$x['removed'];
        }
        if($result){return $result;}
        foreach($money['ledger'] as $entry){
            $id=DisputeRecoveries::dispute($entry);
            if($id!==null&&hash_equals($key,DisputeRecoveries::key('account_money_hold',$id))){
                return ['dispute_id'=>$id,'lost_minor'=>(int)$entry['amount_minor'],'owed_minor'=>0,'removed_minor'=>0,'remainder_minor'=>0];
            }
        }
        return null;
    }
    public static function release(User $actor,int $alertId): void
    {
        OperationClaims::outside();$alert=DB::table('domains_obligation_alerts')->find($alertId);
        $seed=Domain::findOrFail($alert?->domain_id);
        FreshTransaction::run(function()use($actor,$alertId,$seed):void {
            $l=HoldingLocks::take($seed,(int)$actor->id,released:$seed->reservation_name===null);
            StaffOperationReview::requirePermission($l['staff'],'release',null);
            $alert=DB::table('domains_obligation_alerts')->where('id',$alertId)->where('domain_id',$seed->id)->where('code','account_money_hold')->lockForUpdate()->first();
            if(!$alert||$alert->resolved_at!==null){throw new \DomainException('Hold already released.');}
            $op=Operation::findOrFail($alert->operation_id);
            try{$evidence=self::evidence($op,$alert->alert_key,locked:true);}catch(\Throwable){$evidence=null;}
            $detail=['alert_id'=>(int)$alert->id,'dispute_id'=>$evidence['dispute_id']??null];
            if($evidence===null){$detail['evidence_unreadable']=true;}
            DB::table('domains_obligation_alerts')->where('id',$alertId)->update(['resolved_at'=>now()->timestamp]);
            Audit::create(['user_type'=>$actor->getMorphClass(),'user_id'=>$actor->id,'event'=>'account_money_hold_released',
                'auditable_type'=>(new Invoice)->getMorphClass(),'auditable_id'=>$op->invoice_id,'old_values'=>[],
                'new_values'=>$detail,'url'=>url('/admin/invoices/'.$op->invoice_id)]);
        });
    }
}
