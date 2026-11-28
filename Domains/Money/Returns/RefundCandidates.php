<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Money\Returns;
use Illuminate\Database\{Eloquent\Builder, Query\Builder as Query};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Services\{RegistrationRefusals, TransferRejections};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\UnpaidAcquisitionProof;
/** Shared queue selection only. Encrypted funding and refusal proof are checked under holding locks.
 * A candidate is never proof of credit eligibility; SQL intentionally includes credited rows.
 */
final class RefundCandidates
{
    private const ACTIONS = ['register','renew','transfer','privacy_purchase','privacy_renew'];
    /** Closed unpaid orders have freed their name, so only Refunds::creditRetired can credit them. */
    private const SKIPPED = ['transfer_provider_rejected',UnpaidAcquisitionProof::CODE];
    public static function query(Builder|Query $q, string $prefix = ''): Builder|Query
    {
        return $q->where($prefix.'state','rejected')->where(fn($q)=>$q->where($prefix.'funding_basis','paid_invoice')
            ->orWhere(fn($q)=>$q->where($prefix.'funding_basis','complimentary')->where($prefix.'action','register')
                ->where($prefix.'safe_code',RegistrationRefusals::CODE)
                ->whereExists(fn($services)=>$services->selectRaw('1')->from('services')
                    ->whereColumn('services.id',($prefix?:'domains_operations.').'service_id')
                    ->where(fn($open)=>$open->where('services.status','!=','cancelled')->orWhereNotNull('services.expires_at')))))
            ->whereIn($prefix.'action',self::ACTIONS)->where(fn($q)=>$q->whereNull($prefix.'safe_code')
                ->orWhereNotIn($prefix.'safe_code',self::SKIPPED));
    }
    /** Paid returns only. Runtime selection pages complimentary closures separately. */
    public static function paid(Builder|Query $q): Builder|Query { return self::query($q)->where('funding_basis','paid_invoice'); }
    public static function complimentary(Builder|Query $q): Builder|Query { return self::query($q)->where('funding_basis','complimentary'); }
    /** Encrypted answers and return plans are filtered within each bounded page. The writer checks proof under locks. */
    public static function waitsForStaff(Operation $op): bool
    {
        if ($op->funding_basis !== 'paid_invoice' || !in_array($op->action, ['register', 'transfer'], true)) { return false; }
        try {
            $sent = in_array($op->safe_code, [RegistrationRefusals::CODE, TransferRejections::CODE], true)
                || ($op->operationPolicy()['enom_answer']['outcome'] ?? null) === 'not_processed';
            return $sent && ($op->receiptFunding()['refund']['to'] ?? null) !== 'original_payment';
        } catch (\Illuminate\Contracts\Encryption\DecryptException) {
            return true;
        }
    }
    /** A failed retained proof needs repair, not repeated native holding locks. Money is still checked by Refunds. */
    public static function automatic(Operation $op): bool
    {
        if ($op->funding_basis !== 'complimentary' || $op->action !== 'register' || $op->safe_code !== RegistrationRefusals::CODE) { return true; }
        try {
            $domain=$op->domain;
            if ($domain && RegistrationRefusals::proved($op,$domain)) { return true; }
            $facts=array_intersect_key($op->getAttributes(),array_flip(['state','safe_code','lease_expires_at','attempt','funding','cost','domain_id','service_id','server_id','registrar_key','account_fingerprint','authority_generation','term','provider_order_id','confirmed_expires_at','started_at','request_fingerprint']));
            $identity=$domain?->only(['id','status','domain','service_id','user_id','server_id','registrar_key','account_fingerprint','authority_generation','provider_order_id','provider_domain_id','provider_expires_at']);
            $key='domains.refusal-proof.'.$op->id.'.'.hash('sha256',serialize([$facts,$identity]));
            if (\Illuminate\Support\Facades\Cache::add($key,true,86400)) {
                \Illuminate\Support\Facades\Log::warning('Complimentary registration closure needs retained refusal evidence.',['operation_id'=>(int)$op->id]);
            }
        } catch (\Throwable) { /* Unreadable evidence is not authority, and diagnostics cannot break other rows. */ }
        return false;
    }
    public static function matches(Operation $op, array $funding): bool
    {
        return $op->state==='rejected' && ($op->funding_basis==='paid_invoice'||($op->funding_basis==='complimentary'&&$op->action==='register'&&$op->safe_code===RegistrationRefusals::CODE
                &&\App\Models\Service::whereKey($op->service_id)->where(fn($q)=>$q->where('status','!=','cancelled')->orWhereNotNull('expires_at'))->exists())) && in_array($op->action,self::ACTIONS,true)
            && !in_array($op->safe_code,self::SKIPPED,true) && !array_key_exists('refund',$funding);
    }
}
