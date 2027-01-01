<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Presentation;
use Paymenter\Extensions\Servers\Domains\Dns\CompanyLabels;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ContactCheck;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{DomainManagement, ManagementForms};
use Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalRepeatWait;
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeIneligible;
use Paymenter\Extensions\Servers\Domains\Storefront\AfterExpiry;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferNameservers;
/** The client domain page: its notices and the slots under its title, from the page DTOs alone. */
final class DomainPage
{
    public const INITIAL_READ = 'Checking with the registrar. This usually takes a few minutes. Changes open when the check finishes.';
    /** The setup step only lets the owner choose nameservers: a paid registration starts without them, and a transfer reads them again. */
    public static function optionalSetup(OwnedDomain $d): bool
    { return isset($d->actions['setup']) && (($d->setup['defaults'] ?? false) || ($d->setup['checking'] ?? false)) && !($d->setup['contacts'] ?? false); }
    public static function initialRead(OwnedDomain $d): bool
    { return collect($d->management)->contains(fn ($section) => $section['family']['initial_read_pending'] ?? false); }
    /** Why changes wait while registrar orders are off. */
    public const PAUSED = 'We’ve paused requests to the registrar.';
    /** How long a transfer takes, said wherever the customer waits for one. */
    public const TRANSFER_TIME = 'Most transfers finish within 5 to 7 days.';
    /** The work under way on a paid order, with the time frame for a transfer. */
    public static function finishing(string $word): string
    { return 'We’re finishing the '.$word.'.'.($word === 'transfer' ? ' '.self::TRANSFER_TIME : ''); }
    /** The one line about a failed registrar read, only while that read stops a change (RecordFamilies::owner): each row keeps its value and date. */
    public const READ_BLOCKS = 'You can make changes once we confirm the domain records with the registrar.';
    /** Reads that stopped after their last try (ObservationRecords::stopped): staff are alerted, and beside a closed change the ticket is the customer's step. A read still on its quick tries is not one. */
    public static function checkHeld(OwnedDomain $d): bool
    { return collect($d->management)->contains(fn ($section) => $section['recordCheckHeld'] ?? false); }
    /** Held or unconfirmed work without a scheduled status check needs review instead of a completion estimate. */
    public static function orderHeld(array $order): bool
    { return in_array($order['progress'] ?? null, ['held', 'uncertain'], true) && !($order['retrying'] ?? false); }
    /** The invoice action in a Domains list row, with the amount it asks for. */
    public static function orderPayment(array $order): ?array
    { return ($order['state'] ?? null) === 'unpaid' ? ['url' => $order['invoice'], 'amount' => $order['left'] ?? null, 'label' => ($order['processing'] ?? false) ? 'Open invoice' : 'Pay'] : null; }
    /** An optional early renewal and an Auto Pay retry leave Pay in the header.
     * A card problem, a failed payment without a retry or the last week to renew puts Pay in the warning.
     * A host can use Reads::renewalPayment, config domains.renewal_failure and domains.renewal_card on its invoice page. */
    public static function payNotice(OwnedDomain $d, DomainSheet $sheet): ?array
    {
        $bill = $d->invoiceLink; $failed = $bill['failure'] ?? null; $card = RenewalPayment::cardWarning($d);
        if ($sheet->head !== 'pay' || !isset($bill['pay_by'])) { return null; }
        $pays = $d->autoPayCovers && $card === null && !($bill['undated'] ?? false);
        if ($failed !== null && $pays) { return ['tone' => 'prog', 'text' => trim($failed.' '.RenewalPayment::next($d)), 'action' => null]; }
        $by = match (true) {
            isset($bill['closes']) => RequestStatus::earlyCancellation($bill['closes']).' You can still renew '.$d->name.' later.',
            $failed !== null || $bill['near'] && !$pays => 'Pay by '.$bill['pay_by'].' to keep '.$d->name.'.',
            default => null,
        };
        if (isset($bill['closes']) && $failed === null && $card === null) { return ['tone' => 'prog', 'text' => $by, 'action' => null]; }
        $text = implode(' ', array_filter([$card !== null && $failed !== null ? 'Payment failed.' : $failed, $card, $by]));
        return $text === '' ? null : ['tone' => 'warn', 'text' => $text, 'action' => ['label' => 'Pay', 'url' => $bill['url'].'?pay=1', 'button' => true, 'key' => 'pay']];
    }
    /** The page's notices in order: the invoice to pay, the contact to verify, then the domain or its order.
     * The ticket is offered once, so verification leaves it out when the domain's own notice has it. */
    public static function notices(OwnedDomain $d, DomainSheet $sheet, ?string $support, ?DomainSummary $summary): array
    {
        $domain = self::notice($d, $support, $summary);
        $ticket = ($domain['action']['url'] ?? null) === $support ? null : Missing::ticket($support);
        return array_filter([
            'payment' => self::payNotice($d, $sheet),
            'verification' => self::verificationNotice($d, $sheet, $ticket),
            'domain' => $domain,
        ]);
    }
    /** The domain or order notice: text, tone, the reason keys it covers, its one action and the state of a domain or order that ended, or null when nothing needs doing.
     * Amber (warn) means the customer has a step. Work that is ours reads blue (ours()), as Under review does. */
    public static function notice(OwnedDomain $d, ?string $support = null, ?DomainSummary $s = null): ?array
    {
        if($d->departureSuspected){return null;}
        $setup = $d->actions['setup'] ?? null; $phase = $d->transfer['phase'] ?? null;
        $contact = Missing::ticket($support);
        $order = $d->order['state'] ?? null; $word = self::transfers($d) ? 'transfer' : 'registration'; $money = $d->order['money'][0] ?? null;
        $complimentary = $d->order['complimentary'] ?? false;
        $received = $complimentary ? '' : 'Payment received. ';
        $renewalCheck=$d->renewNow['check']??$d->renewalInvoice['check']??null;
        $nameservers = self::nameserverNotice($d, $contact);
        $changeReason = is_int($d->changesRefused)
            ? 'Changes are on hold until we finish checking an earlier request.'
            : (self::HELD[$d->changesRefused] ?? null);
        $notice = match (true) {
            // A nameserver step restores service, so it stays with its action and the renewal check is said beside it.
            $renewalCheck!==null && $nameservers!==null => [...$nameservers, 'text' => $nameservers['text'].' '.($renewalCheck['brief'] ?? $renewalCheck['body']).($d->changesUnavailable && $d->changesRefused===RuntimeIneligible::PROCESSING_DISABLED ? ' '.self::PAUSED : '')],
            // The rows lose their Edit while changes wait, so the one notice says why.
            // Confirming the renewal does not reopen changes the account switched Off, an earlier request holds or Orders off pauses, so those cases say what does.
            $renewalCheck!==null => ['tone'=>'prog','text'=>$renewalCheck['body'].(!$d->changesUnavailable ? '' : ($d->changesRefused === DomainManagement::SWITCH_OFF ? ' '.self::SWITCH_OFF_AFTER : (is_int($d->changesRefused) ? ' '.self::EARLIER_AFTER : (($d->changesRefused === RuntimeIneligible::PROCESSING_DISABLED) ? ' '.self::PAUSED : ' '.self::CHANGES_AFTER)))),'action'=>$contact,'asks'=>$renewalCheck['asks']??false],
            $d->syncPaused => self::ours('Sync paused: the demo registrar is off.', $contact),
            $d->setupPending => self::ours('We’re confirming this domain. Changes and renewals start after that. If it expires soon, let us know.', $contact) + ['covers' => ['adoption_pending']],
            $order === 'unpaid' => null,
            // The slots say where the money went, so only an order with a step left has a notice.
            $order === 'cancelled' && ($money !== null && $money !== 'review' || ($d->order['unpaid'] ?? false)) => null,
            $order === 'cancelled' => ['state' => State::Cancelled, 'covers' => ['order_cancelled'], 'tone' => 'warn', 'action' => $contact,
                'text' => 'This order was cancelled. '.($money === 'review' ? 'We’re checking your refund.' : 'Ask us to check your payment before you order again.')],
            $order === 'failed' || $order === null && self::rejected($d) => ['state' => State::Failed, 'covers' => [$word.'_rejected'], 'tone' => 'err', 'text' => 'This '.$word.' did not finish. Ask us to start it again.', 'action' => $contact],
            $setup && $phase === 'cutoff' && ($d->setup['contacts'] ?? false) => ['covers' => ['setup_required'], 'tone' => 'warn', 'text' => 'The auth code deadline passed. Update your details so we can finish the transfer.', 'action' => ['label' => 'Update details', 'url' => $setup]],
            $setup && ($d->setup['checking'] ?? false) => ['tone' => 'prog', 'text' => ($complimentary ? '' : 'Paid. ').'We’re checking your nameservers.', 'action' => ['label' => 'Enter nameservers now', 'url' => $setup]],
            $setup && self::optionalSetup($d) => ['covers' => ['setup_optional'], 'tone' => 'prog', 'text' => 'Choose nameservers before '.$word.' starts, or we use '.$d->setup['defaultNameservers'].'.', 'action' => ['label' => 'Choose nameservers', 'url' => $setup]],
            $setup && ($d->order['nameservers'] ?? false) => ['covers' => ['setup_required'], 'tone' => 'warn', 'text' => TransferNameservers::ENTER, 'action' => ['label' => 'Enter nameservers', 'url' => $setup]],
            (bool) $setup => ['covers' => ['setup_required'], 'tone' => 'warn', 'text' => 'Finish setup to start '.$word.'.', 'action' => ['label' => 'Finish setup', 'url' => $setup]],
            isset($d->actions['code']) && ($d->transfer['open'] ?? false) && !($d->transfer['received'] ?? false) => ['covers' => ['awaiting_code'], 'tone' => 'warn', 'text' => 'Enter the auth code from your current registrar.', 'action' => ['label' => 'Enter auth code', 'url' => $d->actions['code']]],
            ($d->transfer['notice']['tone'] ?? null) === 'warning' => ['tone' => 'warn', 'text' => $d->transfer['notice']['title'].' '.$d->transfer['notice']['body'],
                'action' => ($d->transfer['notice']['contact'] ?? true) ? $contact : null],
            // A pending check's title ("Registration pending") repeats the head's state, so the notice is its sentence alone.
            $order === 'paid' && isset($d->order['check']) => ['covers' => ['held', 'uncertain'], 'tone' => $d->order['check']['tone'] ?? 'warn', 'text' => (str_ends_with($d->order['check']['title'], ' pending') ? '' : $d->order['check']['title'].'. ').$d->order['check']['body'],
                'action' => ($d->order['check']['tone'] ?? null) === 'prog' && empty($d->order['check']['asks']) ? null : $contact],
            $order === 'paid' && ($d->order['waiting']??false) => ['tone'=>'prog','text'=>$received.'Your order is waiting and will continue automatically.','action'=>null],
            $order === 'paid' && ($d->order['confirmation']??false) => self::ours($received.'Your domain order is waiting for staff confirmation.', $contact),
            $order === 'paid' && self::orderHeld($d->order) => self::ours('This '.$word.' is under review. We’ll check it and update you.', $contact) + ['covers' => ['held', 'uncertain']],
            // A complimentary order has nothing paid, so it says what it is, as its receipt does.
            $order === 'paid' && in_array($d->order['next'] ?? null, [null, 'setup_optional'], true) => self::ours(($complimentary ? '' : 'Paid. ').self::finishing($word), $word === 'transfer' ? $contact : null),
            // An Off switch is why changes stop, so its own notice below wins over a stopped read, which the rows already say.
            // In redemption nothing else can be done, so this step comes before anything about records or changes.
            $d->redemption => ['state' => State::Redemption, ...self::supportCheck(self::RESTORE.($d->restoreFee === null ? '' : ' '.AfterExpiry::RESTORES), $support)],
            self::late($d, self::sheet($d, $support)) => self::supportCheck(self::LATE, $support),
            // A nameserver correction the customer can make now comes before a read that waits on us.
            isset($nameservers['action']) && $nameservers['action'] !== $contact => $nameservers,
            // Another cause that closes every change is named by its own notice below. The ticket shows once the read has stopped after its last try.
            $d->recordNotice !== null && !$d->changesUnavailable => ['tone' => 'prog', 'text' => $d->recordNotice, 'action' => self::checkHeld($d) ? Missing::ticket($support) : null],
            $d->dnsCorrection => $nameservers,
            self::initialRead($d) => ['tone'=>'prog','text'=>self::INITIAL_READ,'action'=>null],
            $d->statusReasonKey === 'contacts_incomplete' && !$d->changesUnavailable => self::contactsNotice($d, $contact),
            $d->changesUnavailable && $d->changesRefused === DomainManagement::SWITCH_OFF => ['tone' => 'prog', 'text' => 'Changes are on hold: DNS, nameservers and contacts are Off. Contact us to turn them on.', 'action' => $contact],
            $d->changesUnavailable => self::ours($changeReason ?? 'Changes to this domain are paused while we check it with the registrar.', $contact),
            default => null,
        };
        // Funding describes the issued order even when setup or a registrar check supplies its next step.
        if ($order === 'paid' && $complimentary && $notice !== null) {
            $notice['text'] = 'Complimentary. '.$notice['text'];
        }
        return $notice;
    }
    /** The nameserver step: the domain stopped using ours, or the registration settings were not applied. Null without one.
     * asks: the customer has this step, even in a blue notice, so the page does not also say no action is needed. */
    private static function nameserverNotice(OwnedDomain $d, ?array $contact): ?array
    {
        $change = self::sheet($d)->action('nameservers') === 'nameservers' ? ['label' => 'Change nameservers', 'url' => $d->actions['show'].'?edit=nameservers#edit-nameservers'] : null;
        if (!$d->dnsCorrection) { return null; }
        return ['tone'=>'prog','text'=>'The registered nameservers do not match the registration settings. '.($change?'Set up DNS with your provider, then change nameservers.':($contact?'Set up DNS with your provider, then contact support to change nameservers.':'Set up DNS with your provider. Nameserver changes are currently unavailable.')),'action'=>$change ?? $contact,'asks'=>true];
    }
    /** The owner's missing details, with the form that takes them, or support where this domain has none. Null beside a payment to make, which has a last day, and
     * while another change runs: the status and the Contacts row still say it. */
    private static function contactsNotice(OwnedDomain $d, ?array $contact): ?array
    {
        $sheet = self::sheet($d); $edits = $sheet->action('contacts') === 'contacts';
        if ((self::payNotice($d, $sheet)['tone'] ?? null) === 'warn' || !$edits && isset($d->management['contacts']['waiting'])) { return null; }
        return ['covers' => ['contacts_incomplete'], 'tone' => 'warn', 'text' => 'The registrar is missing some of this domain’s contact details.',
            'action' => $edits ? self::editContacts($d, 'Complete details') : $contact];
    }
    /** Why changes wait, in the customer's words, by the refusal reason DomainManagement gives. */
    public const HELD = [
        DomainManagement::PRIOR_UNRESOLVED => 'Changes open once an earlier change finishes.',
        ManagementForms::RECORDS_REQUIRED => self::READ_BLOCKS,
        DomainManagement::LIFECYCLE_HELD => 'Changes are on hold for this domain right now.',
        RuntimeIneligible::PROCESSING_DISABLED => self::PAUSED,
    ];
    /** Past expiry only support can say what is still possible. */
    public const LATE = 'check whether you can still renew this domain.', RESTORE = 'check whether this domain can still be restored.';
    /** The ticket link stands beside the line. With nowhere to link, the line itself says to contact support. */
    public static function supportCheck(string $check, ?string $support): array
    { return ['tone' => 'prog', 'text' => ($support === null ? 'Contact support to ' : 'We can ').$check, 'action' => Missing::ticket($support)]; }
    /** An expired domain with nothing to renew or pay, and no payment on its way or under review. */
    private static function late(OwnedDomain $d, DomainSheet $sheet): bool
    { return $d->status === State::Expired->label() && self::noRenewal($d, $sheet); }
    /** The expiry day, once ordinary renewal has closed. The Auto-renew row says so, with the way to reach us. */
    public static function renewalClosed(OwnedDomain $d, DomainSheet $sheet): bool
    { return $d->daysLeft === 0 && !$d->departureSuspected && self::noRenewal($d, $sheet); }
    private static function noRenewal(OwnedDomain $d, DomainSheet $sheet): bool
    { return $sheet->head === null && !in_array(self::invoiceState($d), ['processing', 'paid', 'review'], true); }
    /** A notice for work that is ours: blue, with the way to reach us. */
    private static function ours(string $text, ?array $contact): array
    { return ['tone' => 'prog', 'text' => $text, 'action' => $contact]; }
    /** Expires: one sub line beside the date, or Missing with its cause or fix. */
    public static function expires(OwnedDomain $d, ?DomainSummary $s, ?string $support): array
    {
        if ($d->expiry === null) {
            if ($s?->abandoned) { return ['missing' => false, 'tone' => null, 'note' => null]; }
            $said = str_starts_with(self::notice($d, $support, $s)['text'] ?? '', 'Complimentary. ');
            if ($order = DomainListRow::orderExpires($d->order, funding: !$said)) { return $order; }
            if (self::checkHeld($d)) { return ['missing' => true, 'cause' => null, 'fix' => null]; }
            $list = $s ? DomainListRow::expires($s) : null;
            if (isset($list['value'])) { return $list; }
            return ['missing' => true, 'cause' => $list['cause'] ?? Missing::fills('after the next sync'), 'fix' => isset($list['cause']) ? $list['fix'] : null];
        }
        $note = ($d->renewNow['status'] ?? $d->renewalInvoice['state'] ?? null) === 'paid' ? self::EXPIRY_PENDING : null;
        return ['missing' => false, 'tone' => null, 'note' => $note];
    }
    /** Beside the current expiry while a paid renewal is under way, so it never reads as the new date. */
    public const EXPIRY_PENDING = 'It updates when the renewal completes.';
    /** An unread registrar record on the customer page: a calm word per row, and one note above the rows. */
    public const NOT_READ = Missing::NOT_READ;
    public const NOT_READ_NOTE = 'Nameservers, contacts and DNS records show here once we’ve read them from the registrar.';
    public const PAID_LABEL = 'Renewal invoice';
    /** Beside a renewal check while other changes wait on it. */
    public const CHANGES_AFTER = 'Other changes open once it’s confirmed.';
    public const EARLIER_AFTER = 'Other changes open once we finish checking an earlier request.';
    public const SWITCH_OFF_AFTER = 'DNS, nameservers and contacts are Off. Contact us to turn them on.';
    /** The renewal invoice's state in words, the same on the domain page and the Domains list (DomainStates::cycle). */
    public const INVOICE = ['paid' => 'Paid', 'review' => 'Under review', 'cancelled' => 'Invoice cancelled', 'closed' => 'Renewal did not finish', 'returned' => 'Renewal cancelled'];
    private static function rejected(OwnedDomain $d): bool
    { return in_array($d->rejectedAcquisition, ['register', 'transfer'], true) || in_array($d->statusReasonKey, ['registration_rejected', 'transfer_stays'], true); }
    /** The order ended without a domain here: there is no expiry, and its money has the slot. */
    private static function ended(OwnedDomain $d): bool
    { return $d->expiry === null && (in_array($d->order['state'] ?? null, ['cancelled', 'failed'], true) || self::rejected($d)); }
    private static function transfers(OwnedDomain $d): bool
    { return in_array('transfer', [$d->order['kind'] ?? null, $d->rejectedAcquisition], true) || $d->statusReasonKey === 'transfer_stays'; }
    /** Under the status of a transfer that did not go through: what that leaves. Null for any other domain. */
    public static function stays(OwnedDomain $d): ?string
    { return $d->statusReasonKey === 'transfer_stays' ? 'The domain stays at your current registrar.' : null; }
    /** A reason stays unless the visible notice, head button or the owner's contact step under the head gives that same step. */
    public static function statusReason(OwnedDomain $d, ?array $notice, DomainSheet $sheet): ?string
    {
        $contact = self::verification($d->verification, Reader::Customer) === null ? [] : DomainStatus::CONTACT;
        return in_array($d->statusReasonKey, [...($notice['covers'] ?? []), ...$sheet->headReasons, ...$contact], true) ? null : (self::stays($d) ?? $d->statusReason);
    }
    /** Where an ended order's payment went, said once: what happened, how much and to where. Null when nothing was paid or our team is checking it.
     * @param ?array $money PendingOrder::order */
    private static function returned(?array $money): ?array
    {
        if (($money[0] ?? 'review') === 'review') { return null; }
        [$state, $card, $credit, $open] = $money;
        $added = $credit > 0 ? MoneyDisplay::charge($credit).' added to account credit' : null; $sent = $state === 'sent' ? 'Refund sent' : 'Refund pending';
        return match (true) {
            $state === 'credited' => ['label' => 'Added to account credit', 'value' => MoneyDisplay::charge($credit)],
            $open === 0 => ['label' => 'Refunded', 'value' => MoneyDisplay::charge($card), 'note' => 'To the original payment method'.($added === null ? '' : ', '.$added)],
            $card > 0 => ['label' => 'Partially refunded', 'value' => MoneyDisplay::charge($card), 'note' => implode(', ', array_filter([$sent.': '.MoneyDisplay::charge($open), $added]))],
            default => ['label' => $sent, 'value' => MoneyDisplay::charge($open), 'note' => $added],
        };
    }
    /** Order or renewal invoice as a state (DomainStates::renewalInvoice). Null without one, or once a new one can be asked for. */
    public static function invoiceState(OwnedDomain $d): ?string
    { return isset($d->renewNow['url']) ? null : ($d->invoiceLink['status'] ?? $d->renewNow['status'] ?? $d->renewalInvoice['state'] ?? null); }
    /** The invoice's payment status in words, the same for customers and staff. */
    public static function invoiceWord(?string $state): string
    { return ['pending' => 'Unpaid', 'processing' => 'Payment processing', 'cancelled' => 'Cancelled'][$state] ?? self::INVOICE[$state] ?? self::INVOICE['review']; }
    /** What this customer's page shows and what each row opens now. $support is the ticket link, for a row only support can change. */
    public static function sheet(OwnedDomain $d, ?string $support = null): DomainSheet
    {
        if (($d->order['state'] ?? null) === 'unpaid') { return DomainSheet::order($d->order['processing'] ?? false); }
        $records = $d->syncPaused ? ['nameservers' => []] : [];
        foreach ($d->management as $row => $have) { $records[$row] = ['held' => self::held($d, $row, $have)] + $have; }
        // On our nameservers only a switch or support changes the live records. A suspected departure pauses both, and Contact support is already beside the slots.
        if ($d->departureSuspected && ($records['dns']['family']['host'] ?? null) === 'ours') { unset($records['dns']); }
        // A nameserver change on its way, or nameservers nobody could read: nobody knows who answers, so the DNS records row opens nothing.
        if (isset($records['dns']) && ($records['dns']['family']['places'] ?? null) === []) { $records['dns']['held'] = true; }
        if ($d->renewal !== '' && !$d->setupPending) {
            $records['auto_renew'] = ['held' => $d->departureSuspected, 'actions' => array_filter(['auto_renew' => $d->autoRenew !== [],
                'keep' => isset($d->actions['keep']), 'support' => $d->renewal === 'Off' && $support !== null])];
        }
        if ($d->registrar !== null && !$d->setupPending) { $records['registrar'] = []; }
        $invoice = self::invoiceState($d) === null ? null : ['action' => $d->invoiceLink['action'] ?? null, 'covers' => $d->autoPayCovers];
        if (isset($d->order['reviewInvoice'])) { $invoice = ['action' => 'order']; }
        if (($invoice['action'] ?? null) === 'pay' && !$d->autoPay) { $invoice['covers'] ??= false; }
        return DomainSheet::of($d->redemption, $records, $invoice, [
            'offered' => isset($d->renewNow['url']) && !$d->departureSuspected, 'expired' => $d->status === State::Expired->label(), 'by' => $d->renewBy !== null, 'ended' => self::ended($d),
            // Cancelled at the end of its term: a status that says more keeps its own word.
            'ending' => $d->renewalOff === 'cancellation' && in_array($d->status, [State::Active->label(), State::ExpiresToday->label()], true)]);
    }
    /** Rows a suspected departure pauses, and rows whose values wait for the demo registrar. */
    public const DEPARTURE_PAUSED = ['forwarding', 'lock', 'auth_code_email', 'contacts', 'nameservers', 'ds', 'glue'], SYNC_PAUSED = ['forwarding', 'nameservers', 'dns', 'glue', 'ds', 'lock', 'privacy'];
    /** Nothing opens on this row now: a change is under way, its first read is, or it is paused or not offered. */
    private static function held(OwnedDomain $d, string $row, array $have): bool
    {
        return !empty($have['unavailable']) || ($have['progress']['pending'] ?? false) || self::checking($d, $row)
            || $d->syncPaused && in_array($row, self::SYNC_PAUSED, true) || $d->departureSuspected && in_array($row, self::DEPARTURE_PAUSED, true);
    }
    /** Until the first registrar read finishes, a row that says Checking has nothing current to change. Its action shows, turned off, and the page notice says why. */
    public static function checking(OwnedDomain $d, string $row): bool
    {
        if (!self::initialRead($d)) { return false; }
        $have = $d->management[$row] ?? []; $family = $have['family'] ?? [];
        return match ($row) { 'nameservers' => empty($have['current']), 'glue', 'ds' => !isset($have['records']), 'lock', 'privacy' => !isset($have['state']), 'contacts' => !$d->owner, default => false }
            // A row whose family label says Checking counts too, even when it already shows the values we sent at registration.
            || ($family['state'] ?? null) === 'unknown' && empty($family['limited']) && empty($have['family_only']) && (($family['initial_read_pending'] ?? false) || ($family['read_checking'] ?? false));
    }
    public const UNKNOWN_DEADLINE = 'Deadline unknown';
    public const VERIFY_BY = 'Verify before';
    /** The registrar's contact step for the owner, or for staff to pass on. The address is named only when it was read. A suspension for default contact details has its own step. */
    public static function verification(array $check, Reader $reader): ?string
    {
        $state = ContactCheck::of($check);
        if ($state === ContactCheck::Quiet) { return null; }
        if ($state === ContactCheck::UpdateContacts) {
            return $reader === Reader::Staff ? 'Ask the owner to update the domain’s contact details.' : 'Update the domain’s contact details.';
        }
        $sent = isset($check['email']) ? ' sent to '.$check['email'] : '';
        if ($reader === Reader::Staff) {
            $deadline = $state === ContactCheck::DeadlineUnknown ? ' '.self::UNKNOWN_DEADLINE.'.' : '';
            return 'Ask the owner to follow the verification link'.$sent.'.'.$deadline;
        }
        return $sent !== '' ? 'Look for the verification email'.$sent.' and follow the link. Check spam too.'
            : 'The domain owner needs to follow the link in the registrar’s verification email.';
    }
    /** The customer's notice for that step. Unless it names the address, the contacts can be what to change: it opens their form, or the way to reach support where this domain has none. */
    public static function verificationNotice(OwnedDomain $d, DomainSheet $sheet, ?array $support): ?array
    {
        $text = self::verification($d->verification, Reader::Customer);
        if ($text === null) { return null; }
        $edit = !isset($d->verification['email']) && $sheet->action('contacts') === 'contacts' ? self::editContacts($d, 'Edit contacts') : null;
        $step = $edit ? 'update the contacts' : lcfirst($support['label'] ?? '');
        if ($step !== '' && !isset($d->verification['email']) && ContactCheck::of($d->verification) !== ContactCheck::UpdateContacts) {
            $text .= ' If the address is out of date, '.$step.'.';
        }
        return ['tone' => 'warn', 'text' => $text, 'action' => $edit ?? $support];
    }
    /** A notice's button that opens the contacts form. */
    private static function editContacts(OwnedDomain $d, string $label): array
    { return ['label' => $label, 'url' => $d->actions['show'].'?edit=contacts#edit-contacts', 'button' => true, 'dialog' => true, 'key' => 'edit_contacts']; }
    /** The slots under the title, including Status when a payment is processing. Each has a value or is missing with its cause, and may carry its state, its date, a note, a time in it, a link and Contact support. */
    public static function slots(OwnedDomain $d, ?DomainSummary $s, ?string $support, ?DomainSheet $sheet = null): array
    {
        $sheet ??= self::sheet($d, $support); $expires = self::expires($d, $s, $support); $renews = $d->renewal !== '' && !$d->setupPending;
        $date = $d->expiry === null ? null : StaffTime::day($d->expiry);
        $due = isset($d->invoiceLink['closes']) ? null : ($d->renewalDue ?? $d->renewalInvoice['due'] ?? null);
        $slots = [
            'status' => ($d->order['processing'] ?? false) ? ['value' => self::invoiceWord('processing'), 'state' => 'processing'] : null,
            // A domain that ended without a registration has no date, so its slot goes.
            'expires' => $expires['missing'] || $date !== null || isset($expires['value'])
                ? ['label' => self::expiryLabel($date === null ? null : $d->daysLeft ?? $s?->daysLeft), 'value' => $expires['value'] ?? $date, 'date' => $d->expiry, 'support' => isset($expires['value']) && ($expires['support'] ?? true)] + $expires : null,
            'returned' => self::returned($d->order['money'] ?? null),
            'renew_by' => $d->renewBy === null ? null : ['value' => StaffTime::day($d->renewBy), 'date' => $d->renewBy],
            'renewal_price' => $renews && $d->renewalPrice ? ['value' => $d->complimentary ? $d->renewalPrice : MoneyDisplay::perYear($d->renewalPrice)] : null,
            'restore_fee' => $d->restoreFee === null ? null : ['value' => $d->restoreFee],
            'invoice' => self::invoice($d, $sheet),
            'amount_due' => isset($d->invoiceLink['left']) ? ['value' => $d->invoiceLink['left']] : null,
            'due' => $due === null ? null : ['value' => StaffTime::day($due).($d->renewalPastDue ? ', Past due' : ''), 'date' => $due, 'state' => $d->renewalPastDue ? 'past_due' : null],
            'auto_pay' => [...self::collection($d) ?? ['value' => self::autoPayWord($d->autoPayCovers, $d->invoiceLink['auto_pay_paused'] ?? false)], 'state' => $d->autoPayCovers ? 'on' : 'off', 'url' => $d->actions['autoPay'] ?? null],
        ];
        $shown=array_filter(array_replace($sheet->slots, array_intersect_key($slots, $sheet->slots)));
        if ($due=$d->verification['due']??null) { $shown['verify_by']=['label'=>self::VERIFY_BY,'date'=>$due,'value'=>StaffTime::day($due)]; }
        return $shown;
    }
    /** Past its date: the one answer for the expiry slot's name and for a list row that stops promising a yearly price. */
    public static function past(?int $daysLeft): bool { return $daysLeft !== null && $daysLeft < 0; }
    /** The expiry slot's name for both readers, by the days left. */
    public static function expiryLabel(?int $daysLeft): string { return self::past($daysLeft) ? 'Expired on' : 'Expires'; }
    /** The day Auto Pay charges the open invoice or tries it again; null without a planned day. */
    private static function collection(OwnedDomain $d): ?array
    {
        $plan = $d->invoiceLink['collection'] ?? null;
        if (!$plan || !$d->autoPayCovers) { return null; }
        $day = $plan['retry'] ? $plan['retry_day'] : $plan['day'];
        return ['value' => StaffTime::day($day), 'date' => $day];
    }
    /** Whether Auto Pay collects this invoice. $paused: the gateway takes no payments now, which says nothing about a later try (DomainStates::autoPay). */
    public static function autoPayWord(?bool $covers, bool $paused = false): string
    { return match ($covers) { true => 'On', false => $paused ? 'Payments paused' : 'Off for this invoice', null => 'Off' }; }
    /** The invoice by its number with where it stands. Its action (DomainStates::renewalInvoice): pay and open link it, support asks for help unless the notice already does. */
    private static function invoice(OwnedDomain $d, DomainSheet $sheet): ?array
    {
        $action = $sheet->slots['invoice'] ?? null;
        if ($action === 'order') { return ['label' => 'Invoice', 'value' => CustomerValues::invoice($d->order['reviewInvoice'][0]), 'url' => $d->order['reviewInvoice'][1]]; }
        $state = self::invoiceState($d);
        if ($state === null) { return null; }
        $goes = $d->renewNow['goes'] ?? $d->renewalInvoice['goes'] ?? null; $word = self::invoiceWord($state); $name = $d->invoiceLink['name'] ?? null;
        if (($d->order['state'] ?? null) === 'unpaid') { return ['label' => 'Invoice', 'state' => $state, 'value' => CustomerValues::invoice($name), 'url' => $d->invoiceLink['url']]; }
        return ['state' => $state, 'value' => $name === null ? $word : CustomerValues::invoice($name).' ('.$word.')', 'url' => in_array($action, ['pay', 'open'], true) ? $d->invoiceLink['url'] : null, 'support' => $action === 'support' && !self::late($d, $sheet) && !self::renewalClosed($d, $sheet), ...match ($state) {
            'pending', 'processing', 'closed', 'cancelled' => [],
            'paid' => $goes ? ['note' => RenewalRepeatWait::GOES, 'at' => $goes] : [],
            'returned' => ['note' => $d->renewNow['note'] ?? $d->renewalInvoice['note'] ?? null],
            default => ['note' => ($d->invoiceLink['paid'] ?? false) ? 'Payment received.' : 'Renewal being checked.'],
        }];
    }
    /** Retained local order facts only; no registrar reads or registration retries. */
    public static function orderProgress(OwnedDomain $d): array
    {
        return ['pending' => ($d->order['processing'] ?? false) || $d->setupPending || in_array($d->status, ['Pending registration', 'Pending transfer'], true),
            'state' => hash('sha256', json_encode([$d->status, $d->statusReason, $d->setupPending, $d->order, $d->expiry, isset($d->actions['setup'])], JSON_THROW_ON_ERROR))];
    }
    /** Auth code: Saved with its link, or Missing with the step for this transfer phase. Null while it can still be entered: the page notice asks for it. */
    public static function authCode(OwnedDomain $d, ?string $support): ?array
    {
        if (!isset($d->actions['code']) || ($d->order['state'] ?? null) === 'unpaid') { return null; }
        $open = (bool) ($d->transfer['open'] ?? false);
        if ($d->transfer['received'] ?? false) { return ['missing' => false, 'action' => ['label' => $open ? 'Change auth code' : 'View transfer', 'url' => $d->actions['code']]]; }
        if ($open) { return null; }
        if($d->departureSuspected){return null;}
        $setup = $d->actions['setup'] ?? null;
        return ['missing' => true, 'fix' => $setup && ($d->transfer['phase'] ?? null) === 'cutoff' && ($d->setup['contacts'] ?? false) ? ['label' => 'Update details', 'url' => $setup] : Missing::support($support)];
    }
}
