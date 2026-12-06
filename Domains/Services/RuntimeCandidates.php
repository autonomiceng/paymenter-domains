<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Services;
use Illuminate\Database\Eloquent\Builder;
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Operation};
/** Advisory selection only. Never apply these filters to reconciliation, retirement or refunds. */
final class RuntimeCandidates
{
    public static function invoiceAuthority(Builder $q): Builder
    {
        return $q->whereIn('funding_basis',['paid_invoice','complimentary'])->whereExists(fn($i)=>$i->selectRaw('1')->from('invoice_items as runtime_item')
            ->join('invoices as runtime_invoice','runtime_invoice.id','=','runtime_item.invoice_id')
            ->whereColumn('runtime_item.id','domains_operations.invoice_item_id')->whereColumn('runtime_invoice.id','domains_operations.invoice_id'));
    }
    public static function transfer(Builder $q): Builder
    {
        return self::invoiceAuthority($q)->where('action','transfer')->whereIn('state',['awaiting_payment','awaiting_code','queued','held']);
    }
    public static function billing(Builder $q): Builder
    {
        return $q->where(fn($q)=>$q->where('provenance','adopted')
            ->orWhereExists(function($o):void {
                $o->selectRaw('1')->from('domains_operations as runtime_op')->join('invoice_items as runtime_item','runtime_item.id','=','runtime_op.invoice_item_id')
                    ->join('invoices as runtime_invoice','runtime_invoice.id','=','runtime_item.invoice_id')
                    ->whereColumn('runtime_op.domain_id','domains_domains.id')->whereColumn('runtime_op.invoice_id','runtime_invoice.id')
                    ->whereColumn('runtime_op.authority_generation','domains_domains.authority_generation')->whereIn('runtime_op.funding_basis',['paid_invoice','complimentary']);
            }));
    }
    public static function ready(Operation $op,int $now): bool
    {
        if(!self::inputsReady($op)){return false;}
        if(TransferPolling::applies($op)){return TransferPolling::due($op,$now);}
        if(in_array($op->state,['pending','uncertain','running'],true)){
            if(isset($op->policy['management'])&&ManagementReadRecovery::exhausted($op->attempt)){
                return (ManagementReadRecovery::last($op->attempt)?->getTimestamp()??0)+21600<=$now;
            }
            return (int)($op->policy['status_check']['next_at']??0)<=$now;
        }
        return in_array($op->state,['queued','awaiting_payment','awaiting_code','held'],true)
            ||$op->state==='succeeded'&&$op->safe_code==='registration_correction_required';
    }
    public static function inputsReady(Operation $op): bool
    {
        return !($op->state==='awaiting_payment'&&InvoiceMoney::status($op->invoice_id)!=='paid')
            && !($op->action==='transfer'&&in_array($op->state,['awaiting_payment','awaiting_code','queued'],true)&&!TransferInputs::validCode($op->payload['epp']??null));
    }
    public static function transferReason(Operation $op): ?RuntimeReason
    {
        if($op->funding_basis==='offline_demo'){return RuntimeReason::OfflineProvenance;}
        if(!self::invoiceAuthority(Operation::whereKey($op->id))->exists()){return RuntimeReason::NoInvoiceAuthority;}
        return in_array($op->state,['awaiting_payment','awaiting_code','queued','held'],true)?null:RuntimeReason::LifecycleNotReady;
    }
    public static function billingReason(Domain $d): ?RuntimeReason
    {
        if(!self::billing(Domain::whereKey($d->id))->exists()){
            return $d->operations()->where('funding_basis','offline_demo')->exists()?RuntimeReason::OfflineProvenance:RuntimeReason::NoInvoiceAuthority;
        }
        if(!$d->provider_expires_at||!isset($d->renewal_policy['billing_anchor'])){return RuntimeReason::MissingAnchor;}
        return null;
    }
}
