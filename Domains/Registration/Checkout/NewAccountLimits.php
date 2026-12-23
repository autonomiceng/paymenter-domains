<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registration\Checkout;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\{BusinessSetting, SettingsInventory};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;

use App\Models\{InvoiceTransaction, Setting, User};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Money\{InvoiceMoney, StripeGateway};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionResult, AcquisitionRetryProof, OperationEvent, Operations};

/** Paid acquisition admission, under the native owner lock. No registrar calls. */
final class NewAccountLimits
{
    public const CODE = 'new_account_review_required';
    public const KEY = SettingsInventory::NEW_ACCOUNT_LIMITS;
    public const UNREADABLE = "Couldn't read the new account order limit or age. Edit the settings before confirming domains.";

    private static function settings()
    { return Setting::whereNull('settingable_type')->whereNull('settingable_id')->where('key', self::KEY); }

    public static function read(): ?array
    {
        try {
            $rows = self::settings()->get();
            if ($rows->isEmpty()) { return SettingsInventory::SITE[self::KEY]['default']; }
            $value = json_decode($rows->sole()->value, true, 8, JSON_THROW_ON_ERROR);
            return is_int($value['age_days']??null) && $value['age_days']>0 && $value['age_days']<=36500
                && is_int($value['limit_minor']??null) && $value['limit_minor']>0 ? $value : null;
        } catch (\PDOException $error) { throw $error; } catch (\Exception) { return null; }
    }

    public static function stamp(bool $lock = false): string
    {
        if ($lock) { BusinessSetting::lock(); }
        return hash('sha256', json_encode(self::settings()->orderBy('id')->when($lock,fn($q)=>$q->lockForUpdate())->get()->map->getRawOriginal(), JSON_THROW_ON_ERROR));
    }

    public static function saveLocked(int $days, int $minor): void
    {
        if ($days<1 || $days>36500 || $minor<1) { throw new \DomainException('Enter a positive USD amount and an age from 1 to 36500 days.'); }
        BusinessSetting::lock();
        $rows = self::settings()->lockForUpdate()->get();
        $row = $rows->isEmpty() ? new Setting(['key'=>self::KEY]) : $rows->sole();
        $row->type = 'string';
        $row->value = json_encode(['age_days'=>$days,'limit_minor'=>$minor], JSON_THROW_ON_ERROR);
        $row->save();
    }

    /** An edited or reversed transaction cannot prove an old successful payment. Disputes exclude the entire invoice. */
    public static function established(User $owner, int $age, \DateTimeImmutable $now): bool
    {
        try {
            $cutoff = $now->modify('-'.$age.' days')->setTimezone(new \DateTimeZone('UTC'));
            $disputes = StripeGateway::disputes($owner);
            if ($disputes===null) { return false; }
            $candidates = InvoiceTransaction::whereIn('invoice_id',$owner->invoices()->select('id'))
                ->whereNotIn('invoice_id',array_column($disputes,'invoice_id'))
                ->where('status','succeeded')->where('is_credit_transaction',false)->where('amount','>',0)
                ->where('refunded_amount',0)->where('created_at','<',$cutoff)->where('updated_at','<',$cutoff)
                ->get(['id','invoice_id'])->groupBy('invoice_id');
            foreach ($candidates as $invoiceId=>$payments) {
                $money = InvoiceMoney::project((int)$invoiceId, ownerHold: false);
                // An unattributed negative movement cannot prove which payment was kept.
                if ($money['F']!==0) { continue; }
                foreach ($payments as $payment) {
                    $receipt = $money['receipts'][$payment->id]??null;
                    if ($receipt && $receipt['net']===$receipt['gross']
                        && $receipt['credit']===0 && $receipt['gatewayCredit']===0) { return true; }
                }
            }
            return false;
        } catch (\PDOException $error) { throw $error; } catch (\Exception) { return false; }
    }

    public static function decision(?array $policy): ?array
    { return $policy['new_account_review'] ?? null; }
    public static function withDecision(array $policy, array $decision): array
    { return [...$policy, 'new_account_review'=>$decision]; }

    public static function candidate(Operation $op): bool
    {
        return $op->funding_basis==='paid_invoice' && in_array($op->action,['register','transfer'],true)
            && in_array($op->state,['waiting','queued','held'],true) && $op->completed_at===null
            && AcquisitionRetryProof::virgin($op);
    }

    /** The invoice peer rows and owner are already locked by the acquisition authority. Remember the first decision
     * for every line of the same order; a staff confirmation applies only to its own request. */
    public static function hold(Operation $op, array $facts, \DateTimeImmutable $now): bool
    {
        if (!self::candidate($op)) { return false; }
        $decision = self::decision($op->policy);
        if ($decision!==null && (!$decision['required'] || ($decision['confirmed']??false))) { return false; }
        if ($decision===null) {
            $order = $facts['service']->order_id;
            $peers = Operation::where('invoice_id',$op->invoice_id)->whereIn('action',['register','transfer'])
                ->whereIn('service_id',\App\Models\Service::where('order_id',$order)->select('id'))
                ->orderBy('id')->get();
            $prior = $peers->first(fn($peer)=>self::decision($peer->policy)!==null);
            if ($prior) {
                $decision = self::decision($prior->policy);
                unset($decision['confirmed']);
            } else {
                $total = 0;
                foreach ($peers->unique('invoice_item_id') as $peer) {
                    if ($peer->funding_basis!=='paid_invoice') { continue; }
                    $line = $facts['items']->firstWhere('id',$peer->invoice_item_id);
                    if (!$line) { throw new \DomainException('The domain order lines changed. Check the invoice before continuing.'); }
                    $total += PricingRule::minor($peer->domain->snapshot['checkout']['total'] ?? $line->price);
                }
                $limits = self::read();
                $owner = User::findOrFail($facts['service']->user_id);
                $decision = ['total_minor'=>$total,'limit_minor'=>$limits['limit_minor']??null,
                    'required'=>$limits===null || ($total>$limits['limit_minor'] && !self::established($owner,$limits['age_days'],$now))];
            }
        }
        $required = $decision['required'] && !($decision['confirmed']??false);
        $policy = self::withDecision($op->policy, $decision);
        // Contact recovery owns its existing hold; even after recovery the stored review still stops the first claim.
        if ($required && $op->safe_code!=='contact_details_required') {
            if ($op->safe_code!==self::CODE || $op->policy!==$policy) {
                Operations::apply($op,OperationEvent::Hold,['safe_code'=>self::CODE,'policy'=>$policy]);
                AcquisitionResult::schedule($op,null,null);
            }
            return true;
        }
        if ($op->policy!==$policy) { Operations::apply($op,OperationEvent::Note,['policy'=>$policy]); }
        return $required;
    }
}
