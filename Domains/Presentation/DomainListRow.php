<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Presentation;
use Paymenter\Extensions\Servers\Domains\{Admin\Support\Panel\Value, Money\MoneyDisplay};
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalRepeatWait;
/** Cells of the client Domains list, derived from the registration summary. */
final class DomainListRow
{
    /** The registration or transfer brings the date with it, so nothing is missing while it runs: the row says when it shows. */
    public const AFTER = ['registration' => 'Shows when registration finishes', 'transfer' => 'Shows when the transfer finishes'];
    /** Expires while a registration or transfer runs. support false: there is nothing to ask us about. */
    public static function after(string $word): array
    { return ['missing' => false, 'tone' => null, 'value' => self::AFTER[$word], 'note' => null, 'support' => false]; }
    /** Expires while an order is open. Unpaid orders have no expiry yet. Null when the order doesn't decide it.
     * calm: a paid order has no date to read yet, so its row never says the read failed.
     * $funding false: the page notice already says Complimentary, so the cause doesn't say it again. funding: the cause says it. */
    public static function orderExpires(array $order, bool $funding = true): ?array
    {
        $word = ($order['kind'] ?? null) === 'transfer' ? 'transfer' : 'registration';
        // A complimentary order has nothing paid, so it says what it is, as the page notice and receipt do.
        $complimentary = $funding && ($order['complimentary'] ?? false);
        $basis = ($order['complimentary'] ?? false) ? ($funding ? 'Complimentary. ' : '') : 'Paid. ';
        $named = $complimentary ? ['funding' => true] : [];
        return match ($order['state'] ?? null) {
            'unpaid' => ['missing' => false, 'tone' => null, 'note' => null],
            'paid' => match (true) {
                // One line for every transfer still running: the notice names the step, if there is one.
                $word === 'transfer' => self::after($word),
                ($order['next'] ?? null) === 'setup_required' => ['missing' => true, 'calm' => true, 'cause' => $basis.'Finish setup to start the registration.', 'fix' => null] + $named,
                ($order['next'] ?? null) === 'setup_optional' => ['missing' => true, 'calm' => true, 'cause' => $basis.'We’re starting the registration. You can choose nameservers before it’s sent.', 'fix' => null] + $named,
                // With no notice above it, a complimentary row says what the page notice says.
                $complimentary && !isset($order['next']) && !DomainPage::orderHeld($order) => ['missing' => true, 'calm' => true, 'cause' => $basis.DomainPage::finishing('registration'), 'fix' => null] + $named,
                default => self::after($word),
            },
            default => null,
        };
    }
    /** Whether the row's status is one of $keys. An unresolved status is none of them. */
    private static function is(DomainSummary $s, array $keys): bool
    { return $s->statusState !== null && in_array(StatusPill::key($s->statusState), $keys, true); }
    /** The Current tab and the dashboard hold everything that has not ended, pending orders and unresolved statuses too. */
    public static function current(DomainSummary $s): bool { return !self::is($s, DomainStatus::INACTIVE); }
    /** The customer has the next step, so the row leads the default order. */
    public static function needsCustomer(DomainSummary $s): bool { return self::is($s, DomainStatus::CUSTOMER); }
    /** The tabs as [label, count, url, selected]: Current, then Ended once a domain has ended. $url takes the status query value. */
    public static function tabs(array $counts, string $filter, \Closure $url): array
    {
        $ended = ($counts['inactive'] ?? 0) > 0 || $filter === 'inactive' ? [['Ended', $counts['inactive'] ?? 0, $url('inactive'), $filter === 'inactive']] : [];
        return [['Current', $counts[''] ?? 0, $url(null), $filter === ''], ...$ended];
    }
    /** The Expires column's name over the rows shown: Expired on only when every one is past its date. */
    public static function expiresHead(array $cells): string
    { $labels = array_unique(array_column($cells, 'expiresLabel')); return count($labels) === 1 ? reset($labels) : DomainPage::expiryLabel(null); }
    /** Which of the last two columns the page draws: one no row has a value for is left out, as on ended domains. @return array{expires: bool, renew: bool} */
    public static function columns(array $cells): array
    {
        $any = static fn (string ...$keys): bool => $cells === [] || array_filter($cells, static fn (array $c) => array_filter(array_intersect_key($c, array_flip($keys)))) !== [];
        return ['expires' => $any('expires', 'expiresText', 'fix'), 'renew' => $any('renew', 'invoice', 'renewAt')];
    }
    /** Display values for one visible row. An ended domain keeps the expiry date on record and has no auto-renew: a value that does not apply leaves its cell empty. */
    public static function cells(DomainSummary $s): array
    {
        $cells = ['status' => CustomerValues::status($s->statusState, $s->statusReason), 'payment' => null, 'expiresLabel' => DomainPage::expiryLabel(null), 'expiresText' => null, 'fix' => null, 'invoice' => null, 'invoiceFix' => null, 'renewAt' => null];
        $day = Fact::day($s->expiry);
        if (!self::current($s) || self::ended($s)) { return [...$cells, 'expiresLabel' => DomainPage::expiryLabel($day === null ? null : $s->daysLeft), 'expires' => $day === null ? null : Value::fact($day), 'renew' => null]; }
        $cells['payment'] = DomainPage::orderPayment($s->order);
        $expires = self::expires($s); $renewal = self::renewal($s);
        $invoice = match (true) {
            $renewal['invoiceMissing'] => CustomerValues::notIssued(null),
            (bool) ($renewal['noteState'] ?? null) => Value::state(State::UnderReview, Reader::Customer),
            default => null,
        };
        $note = $invoice === null && $renewal['note'] && !($renewal['at'] ?? null) ? $renewal['note'] : null;
        return [...$cells, 'expiresLabel' => DomainPage::expiryLabel($day === null ? null : $s->daysLeft), 'expiresText' => $expires['value'] ?? null, 'invoice' => $invoice,
            // Next until it is issued, as the pages name it.
            'invoiceLabel' => $renewal['invoiceMissing'] ? 'Next invoice' : DomainPage::PAID_LABEL,
            'expires' => match (true) { $expires['missing'] => CustomerValues::unread($expires['cause'], $expires['calm'] ?? false), isset($expires['value']) || $day === null => null, default => Value::fact($day, $expires['note']) },
            'fix' => $expires['missing'] ? ($expires['fix'] ?? null) : null,
            // A paused renewal reads as on the domain page. It is no missing invoice, so it asks for nothing.
            'renew' => match ($renewal['value']) { '' => null, 'Paused' => Value::state(State::Paused, Reader::Customer, $note), default => Value::plain($renewal['value'] === 'Off' ? Plain::Off : Plain::On, $note) },
            'invoiceFix' => $invoice && $renewal['invoiceMissing'] && ($renewal['invoiceFix']['url'] ?? null) ? $renewal['invoiceFix'] : null,
            'renewAt' => $invoice === null && ($renewal['at'] ?? null) ? ['note' => $renewal['note'], 'at' => $renewal['at']] : null];
    }
    /** A date with its tone (bad once passed, warn on the expiry day and within 30 days) and "In N days", or a pending registration, or Missing with its cause or fix. */
    public static function expires(DomainSummary $s): array
    {
        if ($s->expiry === null) {
            if (self::ended($s)) { return ['missing' => false, 'tone' => null, 'note' => null]; } // Nothing left to fill in.
            if ($order = self::orderExpires($s->order)) { return $order; }
            if (isset(self::AFTER[$s->expiryWaits ?? ''])) { return self::after($s->expiryWaits); }
            $cause = $s->expiryWaits === 'import' ? Missing::fills('when the import is confirmed') : null;
            return ['missing' => true, 'cause' => $cause, 'fix' => $cause === null ? Missing::support($s->urls['support'] ?? null) : null];
        }
        return ['missing' => false] + DomainStatus::expiry($s->daysLeft);
    }
    /** An order that ended without a domain. */
    private static function ended(DomainSummary $s): bool
    { return $s->expiry===null && (in_array($s->statusState,['registration_rejected','transfer_rejected','cancelled'],true)||in_array($s->order['state']??null,['failed','cancelled'],true)); }
    /** Auto-renew state, price, cancellation date or missing next invoice. */
    public static function renewal(DomainSummary $s): array
    {
        if (self::ended($s)) { return ['value'=>'','note'=>null,'invoiceMissing'=>false,'invoiceCause'=>null,'invoiceFix'=>null]; }
        if ($s->renewalOffShown() && !$s->renewalInvoicePaid && !$s->renewalInvoiceReview && !$s->renewalInvoiceCancelled && !$s->renewalClosed) {
            $cancels = $s->expiry && !DomainPage::past($s->daysLeft);
            return ['value' => 'Off', 'note' => $cancels ? 'Cancels '.StaffTime::day($s->expiry) : null, 'invoiceMissing' => false, 'invoiceCause' => null, 'invoiceFix' => null];
        }
        $value = $s->renewalOffShown() ? 'Off' : ($s->renewalHold ? 'Paused' : 'On');
        // A closed renewal is an outcome the owner must see, whichever way auto-renew is set.
        if ($s->renewalClosed) { return ['value'=>$value,'note'=>DomainPage::INVOICE['closed'].'. Contact support.','invoiceMissing'=>false,'invoiceCause'=>null,'invoiceFix'=>null]; }
        // Complimentary is said once per row: a pending complimentary order's Expires already says it. Past its date a domain has no ordinary yearly price to promise.
        $price = !$s->renewalInvoiceMissing && $s->renewalPrice && !DomainPage::past($s->daysLeft) && !($s->complimentary && (self::expires($s)['funding'] ?? false))
            ? ($s->complimentary ? $s->renewalPrice : MoneyDisplay::perYear($s->renewalPrice)) : null;
        // While paused, the row says what ends it instead of the price. What happened to an invoice still comes first.
        if ($value === 'Paused') { $price = DomainPage::past($s->daysLeft) ? null : ($s->renewalHold->resumes() ? RenewalPayment::PAUSED : RenewalPayment::HELD.' Contact support.'); }
        // Under review is blue, as on the domain page: the check is ours.
        return ['value' => $value, 'note' => $s->renewalInvoiceCancelled?DomainPage::INVOICE['cancelled']:($s->renewalInvoicePaid ? DomainPage::PAID_LABEL.' '.strtolower(DomainPage::INVOICE['paid']).($s->renewalGoesAt ? '. '.RenewalRepeatWait::GOES : '') : ($s->renewalInvoiceReview ? DomainPage::PAID_LABEL.': '.DomainPage::INVOICE['review'] : $price)),
            'noteState' => $s->renewalInvoiceReview ? ['label' => DomainPage::INVOICE['review'], 'tone' => 'prog'] : null,
            'at' => $s->renewalInvoicePaid ? $s->renewalGoesAt : null, 'invoiceMissing' => $s->renewalInvoiceMissing,
            'invoiceCause' => $s->renewalInvoiceMissing ? 'Not issued yet' : null, 'invoiceFix' => $s->renewalInvoiceMissing ? Missing::support($s->urls['support'] ?? null) : null];
    }
}
