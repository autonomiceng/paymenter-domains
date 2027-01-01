<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Money\Returns;
use Illuminate\Database\Eloquent\Builder;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationWriter, PurchaseFinalAnswer};
use Paymenter\Extensions\Servers\Domains\Registration\Execution\RegistrationRefusals;
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferRejections;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\UnpaidAcquisitionProof;
/** Shared queue selection only. Returns and refusal proof are checked under holding locks.
 * A candidate is never proof of credit eligibility; SQL intentionally includes credited rows.
 */
final class RefundCandidates
{
    public const STAFF_CLOSED = 'Staff closed this request with a payment refund. Check Transactions before returning any more money.';
    public static function staffClosed(Operation $op): bool
    {
        return $op->state==='rejected' && ($op->closeAuthority()['reason']??null)===OperationWriter::STAFF_REFUND;
    }
    private const PURCHASES = ['register', 'transfer'];
    private const SENT_REFUSALS = [RegistrationRefusals::CODE, TransferRejections::CODE];
    private const STAFF_CREDIT_CODES = [...self::SENT_REFUSALS, 'refund_approved'];
    private const ACTIONS = ['register','renew','transfer'];
    /** Closed unpaid orders have freed their name, so only Refunds::creditRetired can credit them. */
    private const SKIPPED = ['transfer_provider_rejected',UnpaidAcquisitionProof::CODE];
    public static function query(Builder $q): Builder
    {
        return $q->withCloseAuthority()->where('state','rejected')->where(fn($q)=>$q->where('funding_basis','paid_invoice')
            ->orWhere(fn($q)=>$q->where('funding_basis','complimentary')->where(fn($q)=>$q
                ->where(fn($register)=>$register->where('action','register')->whereIn('safe_code',[RegistrationRefusals::CODE,'refund_approved']))
                ->orWhere(fn($transfer)=>$transfer->where('action','transfer')->where('safe_code',TransferRejections::CODE)))
                ->whereExists(fn($services)=>$services->selectRaw('1')->from('services')
                    ->whereColumn('services.id','domains_operations.service_id')
                    ->where(fn($open)=>$open->where('services.status','!=','cancelled')->orWhereNotNull('services.expires_at')))))
            ->whereIn('action',self::ACTIONS)->where(fn($q)=>$q->whereNull('safe_code')
                ->orWhereNotIn('safe_code',self::SKIPPED));
    }
    /** Paid returns only. Runtime selection pages complimentary closures separately. */
    public static function paid(Builder $q): Builder { return self::query($q)->where('funding_basis','paid_invoice'); }
    public static function complimentary(Builder $q): Builder { return self::query($q)->where('funding_basis','complimentary'); }
    /** SQL prefilter for lists. A saved answer and unfinished return still need the row check. */
    public static function staffCandidates(Builder $q): Builder
    {
        return $q->where('state', 'rejected')->where('funding_basis', 'paid_invoice')
            ->whereIn('action', self::PURCHASES)->whereIn('safe_code', self::STAFF_CREDIT_CODES);
    }

    /** Stale answers still wait for staff. A recorded return has its own recovery path. A sealed registration refusal
     * returns automatically after the locked writer verifies it again. */
    public static function waitsForStaff(Operation $op): bool
    {
        if ($op->state !== 'rejected' || $op->funding_basis !== 'paid_invoice' || !in_array($op->action, self::PURCHASES, true)
            || ($op->action === 'register' && $op->safe_code === RegistrationRefusals::CODE)
            || !in_array($op->safe_code, self::STAFF_CREDIT_CODES, true)) { return false; }
        try {
            return !self::staffClosed($op) && !$op->returnDecided()
                && (in_array($op->safe_code, self::SENT_REFUSALS, true) || (($attempt = $op->acquisitionAttemptFacts()) && PurchaseFinalAnswer::hasHistory($attempt)));
        } catch (\Illuminate\Contracts\Encryption\DecryptException | \DomainException) {
            return true;
        }
    }
    /** A failed retained proof needs repair, not repeated native holding locks. Money is still checked by Refunds. */
    public static function automatic(Operation $op, ?\Closure $moneyFor=null): bool
    {
        if (self::staffClosed($op)) { return false; }
        // An order releases its name once its whole refund is back, so there is nothing left to retry. A departed domain can still owe some.
        if ($op->domain && $op->domain->reservation_name === null && $op->domain->status !== 'departed' && RefundPayment::returned($op, $moneyFor)) { return false; }
        if ($op->funding_basis !== 'complimentary' || $op->action !== 'register' || $op->safe_code !== RegistrationRefusals::CODE) { return true; }
        try {
            $domain=$op->domain;
            if ($domain && RefundProof::purchaseReturn($op, $domain) !== null) { return true; }
            $facts=array_intersect_key($op->getAttributes(),array_flip(['state','safe_code','return_to','cost','domain_id','service_id','server_id','registrar_key','account_fingerprint','authority_generation','term','provider_order_id','confirmed_expires_at']));
            $identity=$domain?->only(['id','status','domain','service_id','user_id','server_id','registrar_key','account_fingerprint','authority_generation','provider_domain_id','provider_expires_at']);
            $key='domains.refusal-proof.'.$op->id.'.'.hash('sha256',serialize([$facts,$identity]));
            if (\Illuminate\Support\Facades\Cache::add($key,true,86400)) {
                \Illuminate\Support\Facades\Log::warning('Complimentary registration closure needs retained refusal evidence.',['operation_id'=>(int)$op->id]);
            }
        } catch (\Throwable) { /* Unreadable evidence is not authority, and diagnostics cannot break other rows. */ }
        return false;
    }
    /** A closed paid request whose invoice no money ever reached, so nothing can be returned. A payment in progress, a late one or
     * one later lost to a dispute did arrive. A missing invoice proves nothing. */
    public static function nothingArrived(Operation $op): bool
    {
        return $op->state==='rejected' && $op->funding_basis==='paid_invoice' && $op->return_to===null
            && !in_array(InvoiceMoney::status($op->invoice_id),[null,'paid'],true) && !InvoiceMoney::moving($op->invoice_id);
    }
    /** Whether the row is a return candidate now: no recorded first return, or one with a line still to return. */
    public static function matches(Operation $op): bool
    {
        return !self::staffClosed($op) && $op->state==='rejected' && ($op->funding_basis==='paid_invoice'||($op->funding_basis==='complimentary'&&(($op->action==='register'&&in_array($op->safe_code,[RegistrationRefusals::CODE,'refund_approved'],true))
                ||($op->action==='transfer'&&$op->safe_code===TransferRejections::CODE)) &&\App\Models\Service::whereKey($op->service_id)->where(fn($q)=>$q->where('status','!=','cancelled')->orWhereNotNull('expires_at'))->exists())) && in_array($op->action,self::ACTIONS,true)
            && !in_array($op->safe_code,self::SKIPPED,true) && (!$op->returnDecided()||ReceiptReturns::retryableLine($op));
    }
}
