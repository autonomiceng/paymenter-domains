<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Money\Returns;
use Illuminate\Support\Facades\{DB,Schema};
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Services\ObligationAlerts;
/** Retained repair alerts for refunds that need review. */
final class RefundRepairs
{
    public static function failed(int $id,int $now): void
    {
        $op=Operation::find($id);if(!$op||$op->state!=='rejected'){return;}
        DB::transaction(function()use($op,$now):void {
            $d=Domain::whereKey($op->domain_id)->lockForUpdate()->firstOrFail();
            self::recordLocked($op, $d, $now);
        });
    }
    public static function recordLocked(Operation $op, Domain $domain, int $now): void
    {
        if ($op->state === 'rejected' && Schema::hasTable('domains_obligation_alerts')) {
            ObligationAlerts::record($domain, 'refund_repair', $now, (int) $op->id);
        }
    }
    public static function resolved(int $id,int $now): void
    {
        if(!Schema::hasTable('domains_obligation_alerts')){return;}
        $op=Operation::find($id);
        if($op?->state!=='rejected'||RefundCandidates::waitsForStaff($op)){return;}
        DB::table('domains_obligation_alerts')->where('operation_id',$id)->whereIn('code',['refund_repair','funds_wait_review'])->whereNull('resolved_at')->update(['resolved_at'=>$now]);
    }
}
