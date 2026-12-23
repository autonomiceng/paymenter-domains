<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Holdings;
use Paymenter\Extensions\Servers\Domains\Money\{MoneyDisplay, Returns\ReceiptReturns};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Holding\Retention\HoldingDeparture;
use Paymenter\Extensions\Servers\Domains\Admin\Actions\DepartureConfirm;
/** A confirmed departure's History rows, read from its saved record and the confirmation's history entry only (mock 07b,
 * 07c): Departure confirmed, each closed invoice, each return (a card return as it stands now), Name released and
 * Email queued: the mail queue took it, and its own log says whether it was sent. */
final class DepartedHistory
{
    public const CANCELLED = 'Domain transferred away.';
    /** The departure email once the mail queue took it, from the confirmation's history entry and its delivery row.
     * @return array{subject:string,to:string,at:int}|null */
    public static function email(Domain $d, array $entry): ?array
    {
        $fact = $entry['email'] ?? null;
        if (!is_array($fact) || !is_string($fact['delivery_key'] ?? null) || !is_string($fact['subject'] ?? null) || !is_string($fact['to'] ?? null)) { return null; }
        $row = DB::table(Audit::TABLE)->where('notice_key', $fact['delivery_key'])->where('subject_type','domain')->where('subject_id', $d->id)->where('owner_id',$d->user_id)->where('kind','notice_accepted')->first();
        return $row && $row->occurred_at !== null ? ['subject' => $fact['subject'], 'to' => $fact['to'], 'at' => strtotime($row->occurred_at.' UTC')] : null;
    }
    /** Requests a confirmed departure closed, by id. Its own invoice and credit rows say what happened to each, so History
     * does not add a separate ended row for them; the request keeps its own page and history.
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
    /** @param array $entry the confirmation's staff_holdings entry @return list<array> newest first by __order */
    public static function rows(Domain $d, array $entry, ?\DateTimeImmutable $at, string $by): array
    {
        try { $record = $d->renewal_policy['departure'] ?? null; } catch (\Throwable) { $record = null; }
        if (!is_array($record)) { return []; }
        $done = ['label' => 'Completed', 'tone' => 'success'];
        $reason = HoldingDeparture::REASONS[$record['reason'] ?? ''] ?? null;
        $note = is_string($record['note'] ?? null) && $record['note'] !== '' ? 'Note: '.StaffDomainStatus::sentence($record['note']) : null;
        $rows = [['event' => 'Departure confirmed', 'sub' => trim(($reason ?? '').' '.($note ?? '')) ?: null, 'status' => $done, 'by' => $by]];
        $credits = [];
        foreach (is_array($record['invoices'] ?? null) ? $record['invoices'] : [] as $outcome) {
            if (!is_array($outcome) || !is_int($outcome['invoice_id'] ?? null) || !in_array($outcome['outcome'] ?? null, ['cancelled_unpaid', 'credited'], true)) { continue; }
            $name = DepartureConfirm::invoice($outcome['invoice_id']);
            if ($outcome['outcome'] === 'credited') {
                $rows[] = ['event' => $name.' cancelled', 'sub' => self::CANCELLED.' Paid renewal, never sent to the registrar.', 'status' => ['label' => 'Cancelled', 'tone' => 'gray'], 'by' => 'System'];
                // A card return as it stands now, with its own amounts, and the credit beside it while the refund is under way.
                $renewal = $d->operations()->find($outcome['operation_id'] ?? 0); $status = $renewal ? ReceiptReturns::status($renewal) : null;
                if ([$event, $words] = ReceiptReturns::words($status)) { $credits[] = ['event' => $event, 'sub' => $name.($status[0] === 'review' ? '.' : ': '.$words), 'status' => null, 'by' => 'System']; }
                if ($status === null || $status[2] > 0 && in_array($status[0], ['pending', 'sent'], true)) { $credits[] = ['event' => 'Added to account credit', 'sub' => MoneyDisplay::charge($status[2] ?? (int) ($outcome['credit_minor'] ?? 0)).' from '.$name.'.', 'status' => $done, 'by' => 'System']; }
            } else {
                $rows[] = ['event' => $name.' cancelled', 'sub' => self::CANCELLED.' '.ucfirst(self::unpaidRenewal($d, $outcome)), 'status' => ['label' => 'Cancelled', 'tone' => 'gray'], 'by' => 'System'];
            }
        }
        $rows = [...$rows, ...$credits, ['event' => 'Name released', 'sub' => 'This store released the name.', 'status' => $done, 'by' => 'System']];
        if ($email = self::email($d, $entry)) { $rows[] = ['time' => (new \DateTimeImmutable())->setTimestamp($email['at']), 'event' => 'Email queued', 'sub' => '“'.$email['subject'].'” to '.$email['to'].'.', 'status' => $done, 'by' => 'System']; }
        // Above any registrar read saved in the same second, in this order.
        $count = count($rows);
        return array_map(fn(array $row, int $i) => ['__key' => 'departed-'.$i, '__order' => 1000 + $count - $i, 'time' => $at, ...$row], $rows, array_keys($rows));
    }
}
