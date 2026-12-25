<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Holdings;
use Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Holding\Retention\HoldingDeparture;
/** What a confirmed departure left, read from its saved record and the confirmation's history entry only. */
final class DepartedHistory
{
    /** The departure email once the mail queue took it, from the confirmation's history entry and its delivery row.
     * @return array{subject:string,to:string,at:int}|null */
    public static function email(Domain $d, array $entry): ?array
    {
        $fact = $entry['email'] ?? null;
        if (!is_array($fact) || !is_string($fact['delivery_key'] ?? null) || !is_string($fact['subject'] ?? null) || !is_string($fact['to'] ?? null)) { return null; }
        $row = DB::table(Audit::TABLE)->where('notice_key', $fact['delivery_key'])->where('subject_type','domain')->where('subject_id', $d->id)->where('owner_id',$d->user_id)->where('kind','notice_accepted')->first();
        return $row && $row->occurred_at !== null ? ['subject' => $fact['subject'], 'to' => $fact['to'], 'at' => strtotime($row->occurred_at.' UTC')] : null;
    }
    /** Requests a confirmed departure closed, by id. The departure and any refund say what happened, so History
     * has no entry for the request itself.
     * @return list<int> */
    public static function closed(Domain $d): array
    {
        if ($d->status !== 'departed') { return []; }
        try { $record = $d->renewal_policy['departure'] ?? null; } catch (\Throwable) { return []; }
        $ids = [];
        foreach (is_array($record['invoices'] ?? null) ? $record['invoices'] : [] as $o) {
            if (is_array($o) && is_int($o['operation_id'] ?? null) && in_array($o['outcome'] ?? null, ['cancelled_unpaid', 'credited'], true)) { $ids[] = $o['operation_id']; }
        }
        return $ids;
    }
    /** The confirmation's staff_holdings entry. */
    public static function entry(Domain $d): array
    {
        foreach (array_reverse(is_array($d->renewal_policy['staff_holdings'] ?? null) ? $d->renewal_policy['staff_holdings'] : []) as $e) {
            if (is_array($e) && ($e['action'] ?? null) === HoldingDeparture::ACTION) { return $e; }
        }
        return [];
    }
    /** Use the issued renewal line, as confirmation does. The invoice total includes the cancellation adjustment. */
    public static function unpaidRenewal(Domain $d, array $outcome): string
    {
        $renewal = is_int($outcome['operation_id'] ?? null)
            ? $d->operations()->where('action', 'renew')->where('invoice_id', $outcome['invoice_id'])->find($outcome['operation_id']) : null;
        try { $amount = $renewal?->amount; } catch (\DomainException) { $amount = null; }
        return 'unpaid renewal'.($amount === null ? '' : ', '.MoneyDisplay::charge($amount)).'.';
    }
}
