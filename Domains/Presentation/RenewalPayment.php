<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Presentation;
/** The Auto-renew row's line: how renewals are set to be paid. It never says what will be charged or when. */
final class RenewalPayment
{
    /** The owner's line. link: the words in it that open Payment methods, null for none.
     * @return array{text:string,link:?string} */
    public static function ownerLine(OwnedDomain $domain, bool $on, bool $complimentary = false): array
    {
        $invoices = $on && $domain->invoicesScheduled;
        $text = self::setting($invoices, $complimentary, $domain->autoPay ? (string) $domain->autoPayMethod : null, 'your');
        if (!$invoices || $complimentary || !isset($domain->actions['autoPay'])) { return ['text' => $text, 'link' => null]; }
        if ($domain->autoPay) { return ['text' => $text, 'link' => 'Auto Pay']; }
        // Manage while the account switch is On, so the link never offers to turn on what is already on.
        $link = $domain->autoPayAccount ? 'Manage Auto Pay' : 'Turn on Auto Pay';
        return ['text' => $text.' '.$link, 'link' => $link];
    }
    /** The same words for the customer and staff, empty when complimentary: Renewal price says that. $invoices: renewal invoices go out by themselves. $method: the linked method's saved name, null without one. */
    public static function setting(bool $invoices, bool $complimentary, ?string $method, string $whose = 'the'): string
    {
        return match (true) {
            !$invoices => 'Automatic renewal invoices are off.',
            $complimentary => '',
            $method === null => 'Auto Pay isn’t set up for this domain.',
            default => 'Auto Pay is set to use '.self::method(trim($method), $whose).'.',
        };
    }
    /** Only a card gives its last four digits. */
    private static function method(string $method, string $whose): string
    {
        if (preg_match('/^link\b/i', $method)) { return $whose.' Link wallet'; }
        return preg_match('/^(?:card|visa|mastercard|amex|american express|discover|jcb|diners(?: club)?|unionpay|cartes bancaires|eftpos(?: au)?) (?:(?:\*{4}|•{4})\h+|ending )([0-9]{4})$/iuD', $method, $last)
            ? 'the card ending '.$last[1] : $whose.' saved payment method';
    }
    /** @param array{issue?:string,due?:string} $calendar */
    public static function line(bool $on, ?string $amount, bool $autoPay, ?string $method, array $calendar, bool $complimentary = false): string
    {
        if (!$on) { return 'No renewal invoice will be sent. An invoice already sent can still be paid.'; }
        if ($complimentary) { return 'Complimentary. Nothing is charged.'; }
        $issue = isset($calendar['issue']) ? Fact::day($calendar['issue'])?->text : null;
        $due = isset($calendar['due']) ? Fact::day($calendar['due'])?->text : null;
        if ($autoPay) {
            $method = trim((string) $method) ?: 'the saved payment method';
            return $issue !== null && $amount !== null
                ? 'Paid by Auto Pay. We charge '.$method.' '.$amount.' on '.$issue.'.'
                : 'Paid by Auto Pay. We charge '.$method.' when the renewal invoice is sent.';
        }
        return 'Invoice by email'.($issue !== null && $due !== null && $amount !== null ? ', due '.$due : '').'.';
    }
}
