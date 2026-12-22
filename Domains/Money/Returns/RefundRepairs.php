<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Money\Returns;
use Illuminate\Support\Facades\{DB,Schema};
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Money\Native\InvoiceScope;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\UnpaidAcquisitionProof;
use Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney;
use Paymenter\Extensions\Servers\Domains\Money\Allocations\FundsWaits;
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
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
     * The caller's overdrawn result also confirms the alert table exists. A card plan needs fresh ledger evidence
     * after a close has changed it. Returns true for bad money evidence, not pending gateway returns or dispute holds.
     * $money: the decision's record when the decision added no card return; one with a card return is read again. */
    public static function finishLocked(?Operation $op,array $l,int $now,bool $release=false,bool $receipt=false,?bool $overdrawn=null,?array $money=null): bool
    {
        if(!$op||(!$receipt&&$op->state!=='rejected'&&!$release)){return false;}
        if($op->return_to!==null){
            if($money===null||ReceiptReturns::plans($op,$money)){$money=$release?InvoiceMoney::load($l,(int)$op->invoice_id):self::lockedMoney($op,$l);}
            if(ReceiptReturns::plans($op,$money)){$overdrawn=$money['overdrawn'];}
        }
        if($overdrawn){self::recordLocked($op,$l['domain'],$now,$receipt);return true;}
        if(!$receipt&&$op->state!=='rejected'){return false;}
        if($release&&($l['domain']->status==='departed'||in_array($op->safe_code,[UnpaidAcquisitionProof::CODE,'renewal_cancelled_unpaid',FundsWaits::RENEWAL_CLOSED],true))){return false;}
        if(($overdrawn===null&&!Schema::hasTable('domains_obligation_alerts'))||(!$receipt&&RefundCandidates::waitsForStaff($op))){return false;}
        $codes=$receipt?['refund_repair']:['refund_repair','funds_wait_review'];
        // Account-credit-only replays had no money read in this decision; check before resolving an existing repair.
        if($release&&$overdrawn===null&&ObligationAlerts::hasOpen((int)$op->id,$codes)&&self::lockedMoney($op,$l)['overdrawn']){self::recordLocked($op,$l['domain'],$now,$receipt);return true;}
        ObligationAlerts::resolveOperation((int)$op->id,$codes,$now);
        return false;
    }
    private static function lockedMoney(Operation $op,array $l): array
    {
        InvoiceScope::cover($l,(int)$op->invoice_id);
        $invoice=$l['invoices']->firstWhere('id',$op->invoice_id);
        if(!$invoice||(int)$invoice->user_id!==(int)$l['user']->id){throw new \DomainException('Invoice owner changed.');}
        $peers=Operation::where('invoice_id',$op->invoice_id)->orderBy('id')->lockForUpdate()->get();
        return InvoiceMoney::lockedRecord($l,(int)$op->invoice_id,$peers);
    }
}
