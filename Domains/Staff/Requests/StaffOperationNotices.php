<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Requests;
use Illuminate\Support\Facades\{DB,Log};
use Paymenter\Extensions\Servers\Domains\Admin\Support\{StaffAlert,StaffReviewHistory};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Operation};
/** Staff actions reach the native bell only after their audited change commits. */
final class StaffOperationNotices
{
    public static function completed(Operation $op,Domain $domain,array $action): void
    {
        if(!in_array($action['action'],['hold','release','refund'],true)){return;}
        // The event as History says it, which never names the domain; the body adds the domain and who.
        $row=StaffReviewHistory::row($op,$action); $title=$row['event']; $id=(int)$op->id;
        $body=$domain->domain.', by '.$row['by'].'.';
        $key='staff-action:'.$id.':'.$action['key'];
        DB::afterCommit(static function()use($title,$body,$key,$id):void {
            try { StaffAlert::send($title,$body,'filament.admin.resources.registrar-requests.view',Staff::VIEW,$key,['record'=>$id]); }
            catch (\Throwable) { Log::warning('Staff action inbox delivery failed.',['operation_id'=>$id]); }
        });
    }
}
