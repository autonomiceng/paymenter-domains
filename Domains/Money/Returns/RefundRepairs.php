<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Money\Returns;
use Illuminate\Support\Facades\{DB,Schema};
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\UnpaidAcquisitionProof;
use Paymenter\Extensions\Servers\Domains\Services\{FundsWaits,InvoiceMoney,ObligationAlerts};
/** Retained repair alerts for refunds that need review. */
final class RefundRepairs
{
    public static function failed(int $id,int $now,bool $receipt=false): void
    {
        $op=Operation::find($id);if(!$op){return;}
        DB::transaction(function()use($op,$now,$receipt):void {
            $d=Domain::whereKey($op->domain_id)->lockForUpdate()->firstOrFail();
            self::recordLocked(Operation::whereKey($op->id)->lockForUpdate()->firstOrFail(), $d, $now, $receipt);
        });
    }
    private static function recordLocked(Operation $op, Domain $domain, int $now, bool $receipt): void
    {
        if (($receipt || $op->state === 'rejected') && Schema::hasTable('domains_obligation_alerts')) {
            ObligationAlerts::record($domain, 'refund_repair', $now, (int) $op->id);
        }
    }
    /** Finish with current money evidence, before releasing the last decision's locks.
     * A release alone cannot settle the repair for a return that still needs the closed-order decision.
     * Returns true for bad money evidence, not for a pending gateway return or a separate dispute hold. */
    public static function finishLocked(?Operation $op,array $l,int $now,bool $release=false,bool $receipt=false): bool
    {
        if(!$op||(!$receipt&&$op->state!=='rejected')){return false;}
        if(ReceiptReturns::malformed($op)||(ReceiptReturns::plans($op)&&InvoiceMoney::load($l,(int)$op->invoice_id)['overdrawn'])){
            self::recordLocked($op,$l['domain'],$now,$receipt);return true;
        }
        if($release&&($l['domain']->status==='departed'||in_array($op->safe_code,[UnpaidAcquisitionProof::CODE,'renewal_cancelled_unpaid',FundsWaits::RENEWAL_CLOSED],true))){return false;}
        if(!Schema::hasTable('domains_obligation_alerts')||(!$receipt&&RefundCandidates::waitsForStaff($op))){return false;}
        DB::table('domains_obligation_alerts')->where('operation_id',$op->id)->whereIn('code',$receipt?['refund_repair']:['refund_repair','funds_wait_review'])
            ->whereNull('resolved_at')->update(['resolved_at'=>$now]);
        return false;
    }
}
