<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Presentation;
use Illuminate\Support\HtmlString;
/** The Auto-renew row's line: how renewals are set to be paid. Staff may see the scheduled invoice day, never a promised charge date or amount. */
final class RenewalPayment
{
    /** PAUSED only where that is true (RenewalHold::resumes). HELD: something must be done for this domain first. */
    public const PAUSED = 'Auto-renew resumes when we restart renewal invoices.', HELD = 'We can’t renew this domain automatically right now.';
    /** The owner's line. link: the words in it that open url, or Payment methods without one; null for none.
     * @return array{text:string,link:?string,url?:string} */
    public static function ownerLine(OwnedDomain $domain, bool $on, DomainSheet $sheet, ?string $support): array
    {
        if (DomainPage::renewalClosed($domain, $sheet)) {
            ['text' => $text, 'action' => $ticket] = DomainPage::supportCheck(DomainPage::LATE, $support);
            return ['text' => rtrim('Online renewal is closed. '.$text.' '.($ticket['label'] ?? '')), 'link' => $ticket['label'] ?? null, 'url' => $ticket['url'] ?? null];
        }
        if ($on && $domain->renewalHold) {
            if ($domain->renewalHold->resumes()) { return ['text' => self::PAUSED, 'link' => null]; }
            // A suspected departure has its own notice, with the way to reach us.
            if ($domain->departureSuspected) { return ['text' => '', 'link' => null]; }
            $ticket = Missing::ticket($support);
            return ['text' => self::HELD.' '.($ticket['label'] ?? 'Contact support.'), 'link' => $ticket['label'] ?? null, 'url' => $ticket['url'] ?? null];
        }
        // The Auto Pay slot gives the day of a planned charge, so the row only names its card.
        if ($card = self::plannedCard($domain)['name'] ?? null) { return ['text' => $card, 'link' => null]; }
        // An issued invoice says in its own slots how it is paid.
        if (!$on || $domain->complimentary || DomainPage::invoiceState($domain) !== null) { return ['text' => '', 'link' => null]; }
        $pays = isset($domain->actions['autoPay']);
        if ($domain->autoPay) { return ['text' => self::setting(true, false, (string) $domain->autoPayMethod, 'your'), 'link' => $pays ? 'Auto Pay' : null]; }
        // Manage while the account switch is On, so the link never offers to turn on what is already on.
        $link = $pays ? ($domain->autoPayAccount ? 'Manage Auto Pay' : 'Turn on Auto Pay') : null;
        return ['text' => rtrim('We’ll email you an invoice. '.$link), 'link' => $link];
    }
    /** The card of a planned Auto Pay charge as the host describes it (config domains.renewal_card): its name, and a warning when it may be declined. */
    private static function plannedCard(OwnedDomain $domain): array
    { return $domain->autoPayCovers ? $domain->invoiceLink['collection']['card'] ?? [] : []; }
    /** Why the planned charge may be declined, for the notice that holds Pay (DomainPage::payNotice). */
    public static function cardWarning(OwnedDomain $domain): ?string
    { return self::plannedCard($domain)['warning'] ?? null; }
    /** What Auto Pay does next with the open invoice, or null without a planned day or with a card that will fail. */
    public static function next(OwnedDomain $domain): ?string
    {
        $plan = $domain->autoPayCovers ? $domain->invoiceLink['collection'] ?? null : null;
        return match (true) {
            $plan === null || self::cardWarning($domain) !== null => null,
            $plan['retry'] => 'Auto Pay will try again on '.StaffTime::day($plan['retry_day']).'.',
            default => 'Auto Pay will charge '.(self::plannedCard($domain)['name'] ?? 'your card').' on '.StaffTime::day($plan['day']).'.',
        };
    }
    /** The customer turned Auto-renew off and no renewal invoice would go out, so turning it on would do nothing yet. */
    public static function turnOnPaused(OwnedDomain $domain): bool
    { return $domain->autoRenew !== [] && !$domain->autoRenew['enabled'] && $domain->renewalHold !== null; }
    /** Why Turn on waits. */
    public static function turnOnWhy(OwnedDomain $domain): string
    { return ($domain->renewalHold?->resumes() ? 'We’ve paused automatic renewal invoices.' : self::HELD).(isset($domain->renewNow['url']) ? ' You can still renew manually.' : ''); }
    /** How it is set, for staff; the customer reads the same words for a linked method. Empty when complimentary: Renewal price says that. $invoices: renewal invoices go out by themselves. $method: the linked method's saved name, null without one. */
    public static function setting(bool $invoices, bool $complimentary, ?string $method, string $whose = 'the'): string
    {
        return match (true) {
            !$invoices => 'Automatic renewal invoices are off.',
            $complimentary => '',
            $method === null => 'Auto Pay isn’t set up for this domain.',
            default => 'Auto Pay uses '.self::method(trim($method), $whose).'.',
        };
    }
    /** What turning Auto-renew off does, for its dialog. From the expiry day on it no longer asks to renew it. */
    public static function offRisk(OwnedDomain $domain): string|HtmlString
    {
        $invoice = CustomerValues::invoice($domain->invoiceLink['name'] ?? ''); $past = $domain->daysLeft < 0; $today = $domain->daysLeft === 0;
        $expires = $domain->name.($past ? ' expired' : ' expires').($today ? ' today' : ($domain->expiry ? ' on '.StaffTime::day($domain->expiry) : ''));
        $link = static fn (string $text, ?string $url): string => $url === null ? e($text) : '<a class="domains-a" href="'.e($url).'">'.e($text).'</a>';
        return match (true) {
            ($domain->autoRenew['invoice'] ?? null) === 'cancel' => $past ? $expires.'. We’ll cancel '.$invoice.'.' : 'We’ll cancel '.$invoice.'. '.$expires.'.',
            ($domain->autoRenew['invoice'] ?? null) === 'keep' => ($past ? $expires.'. ' : '').'Your payment for '.$invoice.' is processing. If it goes through, '.$domain->name.' renews until '
                .StaffTime::day($domain->invoiceLink['until']).'. If it fails, we’ll cancel the invoice.',
            ($domain->autoRenew['invoice'] ?? null) === 'partial' => new HtmlString($link((string) $invoice, $domain->invoiceLink['url']).' is partly paid. '.$link('Contact support', Missing::supportUrl()).' to turn off Auto-renew.'),
            ($domain->invoiceLink['status'] ?? null) === 'paid' => 'Your paid renewal will still go ahead.',
            default => $expires.($past || $today ? '.' : ' unless you renew it.'),
        };
    }
    /** Only a card gives its last four digits. */
    private static function method(string $method, string $whose): string
    {
        if (preg_match('/^link\b/i', $method)) { return $whose.' Link wallet'; }
        return preg_match('/^(card|visa|mastercard|amex|american express|discover|jcb|diners(?: club)?|unionpay|cartes bancaires|eftpos(?: au)?) (?:(?:\*{4}|•{4})\h+|ending (?:in )?)([0-9]{4})$/iuD', $method, $last)
            ? (strtolower($last[1]) === 'card' ? 'the card' : $last[1]).' ending in '.$last[2] : $whose.' saved payment method';
    }
}
