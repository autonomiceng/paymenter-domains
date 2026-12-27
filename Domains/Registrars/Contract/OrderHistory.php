<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Contract;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, AttemptEvidence, DateEvidence, DomainSnapshot, OrderEvidence};
/** What one registrar's order history proves about a sealed purchase. Shared code keeps the charge, term and window rules. */
interface OrderHistory
{
    /** The time zone this account's order times are in, once measured. */
    public function zone(AccountBinding $binding, ?\App\Models\Server $server): ?string;
    /** Seconds after its reply by which the order list may still date this attempt's order. */
    public function listedWithin(AttemptEvidence $attempt): int;
    /** Whether the order's own date places it at this attempt. Null leaves that to the shared purchase window. */
    public function dates(AttemptEvidence $attempt, DateEvidence $date, ?\DateTimeImmutable $observed): ?bool;
    /** Whether the one matched order and the domain read show what only this registrar's records can about the attempt. */
    public function proves(AttemptEvidence $attempt, OrderEvidence $order, DomainSnapshot $domain): bool;
}
