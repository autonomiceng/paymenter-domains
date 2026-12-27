<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Enom;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Action, AttemptEvidence, DateEvidence, DomainSnapshot, ExpiryPrecision, OrderEvidence};
use Paymenter\Extensions\Servers\Domains\Operations\ExecutionRecord;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteMoney;
/** An order is dated inside its reply's window, in the account's bill zone, and names the expiry it produced. A transfer is billed
 * when it is sent or when it finishes days later, so its order is found by its name, dates and exact cost instead. */
final class OrderProof implements \Paymenter\Extensions\Servers\Domains\Registrars\Contract\OrderHistory
{
    public function zone(AccountBinding $binding, ?\App\Models\Server $server): ?string { return Accounts\EnomBillZones::measured($binding, $server); }
    public function listedWithin(AttemptEvidence $attempt): int { return 0; }
    /** A transfer's bill date is a local time in no known zone. Some offset in [-12h, +14h] must place it between the send and
     * this read. A settled proof was held to its own read, so only the send still bounds it. */
    public function dates(AttemptEvidence $attempt, DateEvidence $date, ?\DateTimeImmutable $observed): ?bool
    {
        if ($attempt->query->action !== Action::Transfer || $date->precision !== ExpiryPrecision::Local || $date->source !== 'enom_order_bill_date') { return null; }
        $utc = new \DateTimeZone('UTC'); $local = new \DateTimeImmutable($date->value, $utc);
        return $local >= $attempt->windowStart->setTimezone($utc)->modify('-12 hours')
            && ($observed === null || $local <= $observed->setTimezone($utc)->modify('+14 hours'));
    }
    /** The order's own new expiry is the domain's, as Expiry::same allows. A transfer order may name
     * none. It must cost what we authorized, unless staff named the order. */
    public function proves(AttemptEvidence $attempt, OrderEvidence $order, DomainSnapshot $domain): bool
    {
        if ($attempt->query->action === Action::Transfer) {
            if ($attempt->execution !== ExecutionRecord::StaffAnswer && ($attempt->expectedCharge?->currency !== 'USD'
                || WriteMoney::compare($order->charge->amount, $attempt->expectedCharge->amount) !== 0)) { return false; }
            if (!$order->afterExpiry) { return true; }
        }
        return Expiry::same($order->afterExpiry, $domain->expiry);
    }
}
