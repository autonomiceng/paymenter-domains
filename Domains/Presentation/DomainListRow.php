<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Presentation;
use Paymenter\Extensions\Servers\Domains\{Admin\Support\Panel\Value, Money\MoneyDisplay};
use Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryAccounts;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalRepeatWait;
/** Cells of the client Domains list, derived from the registration summary. */
final class DomainListRow
{
    private const WAITS = ['import' => 'when the import is confirmed', 'registration' => 'when the registration finishes', 'transfer' => 'when the transfer finishes'];
    /** A transfer brings its expiry date with it, so nothing is missing while it runs: the row says when the date shows. */
    public const AFTER_TRANSFER = 'Shows when the transfer finishes';
    /** Expires while a transfer runs. support false: there is nothing to ask us about. */
    public static function afterTransfer(): array
    { return ['missing' => false, 'tone' => null, 'value' => self::AFTER_TRANSFER, 'note' => null, 'support' => false]; }
    /** Expires while an order is open. Unpaid orders have no expiry yet. Null when the order doesn't decide it.
     * calm: a paid order has no date to read yet, so its row never says the read failed.
     * $funding false: the page notice already says Complimentary, so the cause doesn't say it again. */
    public static function orderExpires(array $order, ?string $support, bool $funding = true): ?array
    {
        $word = ($order['kind'] ?? null) === 'transfer' ? 'transfer' : 'registration';
        // A complimentary order has nothing paid, so it says what it is, as the page notice and receipt do.
        $complimentary = $funding && ($order['complimentary'] ?? false);
        $basis = ($order['complimentary'] ?? false) ? ($funding ? 'Complimentary. ' : '') : 'Paid. ';
        return match ($order['state'] ?? null) {
            'unpaid' => ['missing' => false, 'tone' => null, 'note' => null],
            'paid' => $word === 'transfer' && (($order['next'] ?? null) === 'awaiting_code' || !isset($order['next']) && !$complimentary) ? self::afterTransfer() : ['missing' => true, 'calm' => true, ...match ($order['next'] ?? null) {
                'awaiting_code' => ['cause' => Missing::fills(self::WAITS[$word]), 'fix' => null],
                'setup_required' => ['cause' => $basis.'Finish setup to start the '.$word.'.', 'fix' => null],
                'setup_optional' => ['cause' => $basis.'We’re starting the '.$word.'. You can choose nameservers before it’s sent.', 'fix' => null],
                // With no notice above it, a complimentary row says what the page notice says.
                default => ['cause' => $complimentary && !DomainPage::orderHeld($order) ? $basis.DomainPage::finishing($word) : Missing::fills(self::WAITS[$word]), 'fix' => null],
            }],
            'cancelled' => isset($order['credit']) || ($order['unpaid'] ?? false) ? ['missing' => false, 'tone' => null, 'note' => null] : ['missing' => true, 'cause' => 'Order cancelled', 'fix' => Missing::support($support)],
            'failed' => ['missing' => true, 'cause' => ucfirst($word).' did not finish', 'fix' => Missing::support($support)],
            default => null,
        };
    }
    /** The list tab a row sits under, or null while its status is not resolved. */
    public static function tab(DomainSummary $s): ?string
    { return $s->statusState === null ? null : DomainStatus::tab(StatusPill::key($s->statusState)); }
    /** The status tabs as [label, count, url, selected]: All, each tab with domains or selected, Inactive last (mock 03).
     * $url takes the status query value. */
    public static function tabs(array $counts, string $filter, \Closure $url): array
    {
        $tabs = ['' => ['All domains', $counts[''] ?? 0, $url(null), $filter === '']];
        foreach (DomainStatus::SET as $key => [$label]) {
            $tab = DomainStatus::tab($key);
            if (!isset($tabs[$tab]) && (($counts[$tab] ?? 0) > 0 || $filter === $tab)) { $tabs[$tab] = [$tab === 'inactive' ? 'Inactive' : $label, $counts[$tab] ?? 0, $url($tab), $filter === $tab]; }
        }
        return array_values($tabs);
    }
    /** Display values for one visible row. An ended domain has no expiry or auto-renew with us. */
    public static function cells(DomainSummary $s): array
    {
        $cells = ['status' => CustomerValues::status($s->statusState, $s->statusReason), 'payment' => null, 'expiresText' => null, 'fix' => null, 'invoice' => null, 'invoiceFix' => null, 'renewAt' => null];
        if (self::tab($s) === 'inactive') { return [...$cells, 'expires' => Value::plain(Plain::NotApplicable), 'renew' => Value::plain(Plain::NotApplicable)]; }
        $cells['payment'] = DomainPage::orderPayment($s->order);
        $expires = self::expires($s); $renewal = self::renewal($s); $day = Fact::day($s->expiry);
        $invoice = match (true) {
            $renewal['invoiceMissing'] => CustomerValues::notIssued(null),
            (bool) ($renewal['noteState'] ?? null) => Value::state(State::UnderReview, Reader::Customer),
            default => null,
        };
        return [...$cells, 'expiresText' => $expires['value'] ?? null, 'invoice' => $invoice,
            'expires' => match (true) { $expires['missing'] => CustomerValues::unread($expires['cause'], $expires['calm'] ?? false), isset($expires['value']) || $day === null => null, default => Value::fact($day, $expires['note']) },
            'fix' => $expires['missing'] ? ($expires['fix'] ?? null) : null,
            'renew' => $renewal['value'] === '' ? null : Value::plain($renewal['value'] === 'Off' ? Plain::Off : Plain::On, $invoice === null && $renewal['note'] && !($renewal['at'] ?? null) ? $renewal['note'] : null),
            'invoiceFix' => $invoice && $renewal['invoiceMissing'] && ($renewal['invoiceFix']['url'] ?? null) ? $renewal['invoiceFix'] : null,
            'renewAt' => $invoice === null && ($renewal['at'] ?? null) ? ['note' => $renewal['note'], 'at' => $renewal['at']] : null];
    }
    /** A date with its tone (bad once passed, warn on the expiry day and within 30 days) and "In N days", or a pending registration, or Missing with its cause or fix. */
    public static function expires(DomainSummary $s): array
    {
        if ($s->expiry === null) {
            if ($s->statusState === 'cancelled') { return ['missing' => false, 'tone' => null, 'note' => null]; } // Nothing left to fill in.
            if ($order = self::orderExpires($s->order, $s->urls['support'] ?? null)) { return $order; }
            if ($s->expiryWaits === 'transfer') { return self::afterTransfer(); }
            $wait = self::WAITS[$s->expiryWaits ?? ''] ?? null;
            $cause = $wait ? Missing::fills($wait) : null;
            return ['missing' => true, 'cause' => $cause, 'fix' => $cause === null ? Missing::support($s->urls['support'] ?? null) : null];
        }
        return ['missing' => false] + DomainStatus::expiry($s->daysLeft);
    }
    /** Auto-renew state, price, cancellation date or missing next invoice. */
    public static function renewal(DomainSummary $s): array
    {
        if ($s->expiry===null && (in_array($s->statusState,['registration_rejected','transfer_rejected','cancelled'],true)||in_array($s->order['state']??null,['failed','cancelled'],true))) { return ['value'=>'','note'=>null,'invoiceMissing'=>false,'invoiceCause'=>null,'invoiceFix'=>null]; }
        if ($s->renewalOffShown() && !$s->renewalInvoicePaid && !$s->renewalInvoiceReview && !$s->renewalInvoiceCancelled && !$s->renewalClosed) {
            return ['value' => 'Off', 'note' => $s->expiry ? 'Cancels '.StaffTime::day($s->expiry) : null, 'invoiceMissing' => false, 'invoiceCause' => null, 'invoiceFix' => null];
        }
        // A closed renewal is an outcome the owner must see, whichever way auto-renew is set.
        if ($s->renewalClosed) { return ['value'=>$s->renewalOffShown()?'Off':'On','note'=>DomainPage::INVOICE['closed'].'. Contact support.','invoiceMissing'=>false,'invoiceCause'=>null,'invoiceFix'=>null]; }
        $complimentary = $s->renewalPrice === ComplimentaryAccounts::LABEL;
        // Complimentary is said once per row: a pending complimentary order's Expires already says it.
        $price = !$s->renewalInvoiceMissing && $s->renewalPrice && !($complimentary && str_starts_with(self::expires($s)['cause'] ?? '', 'Complimentary. '))
            ? ($complimentary ? $s->renewalPrice : MoneyDisplay::perYear($s->renewalPrice)) : null;
        // Under review is blue, as on the domain page: the check is ours.
        return ['value' => $s->renewalOffShown()?'Off':'On', 'note' => $s->renewalInvoiceCancelled?DomainPage::INVOICE['cancelled']:($s->renewalInvoicePaid ? DomainPage::PAID_LABEL.' '.strtolower(DomainPage::INVOICE['paid']).($s->renewalGoesAt ? '. '.RenewalRepeatWait::GOES : '') : ($s->renewalInvoiceReview ? 'Next invoice: '.DomainPage::INVOICE['review'] : $price)),
            'noteState' => $s->renewalInvoiceReview ? ['label' => DomainPage::INVOICE['review'], 'tone' => 'prog'] : null,
            'at' => $s->renewalInvoicePaid ? $s->renewalGoesAt : null, 'invoiceMissing' => $s->renewalInvoiceMissing,
            'invoiceCause' => $s->renewalInvoiceMissing ? 'Not issued yet' : null, 'invoiceFix' => $s->renewalInvoiceMissing ? Missing::support($s->urls['support'] ?? null) : null];
    }
}
