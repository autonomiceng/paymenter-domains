<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Enom;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, AttemptEvidence, DomainSnapshot, ExpiryPrecision, OrderEvidence};
/** An order is dated inside its reply's window, in the account's bill zone, and names the expiry it produced. */
final class OrderProof implements \Paymenter\Extensions\Servers\Domains\Registrars\Contract\OrderHistory
{
    public function zone(AccountBinding $binding, ?\App\Models\Server $server): ?string { return Accounts\EnomBillZones::measured($binding, $server); }
    public function listedWithin(AttemptEvidence $attempt): int { return 0; }
    /** The order's own new expiry is the domain's: the same day, and the same instant when both give one. */
    public function proves(AttemptEvidence $attempt, OrderEvidence $order, DomainSnapshot $domain): bool
    {
        $after = $order->afterExpiry; $expiry = $domain->expiry; $exact = $after?->precision === ExpiryPrecision::Instant && $expiry->precision === ExpiryPrecision::Instant;
        return $after && substr($after->value, 0, 10) === substr($expiry->value, 0, 10) && (!$exact || new \DateTimeImmutable($after->value) == new \DateTimeImmutable($expiry->value));
    }
}
