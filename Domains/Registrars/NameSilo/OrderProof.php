<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Action, AttemptEvidence, DateEvidence, DomainSnapshot, OrderEvidence};
/** No reply names its order, so the order list places it, a renewal up to two minutes after its reply. A completed transfer names
 * only the domain, so the domain read confirms it: active, auto-renew off and its privacy known. */
final class OrderProof implements \Paymenter\Extensions\Servers\Domains\Registrars\Contract\OrderHistory
{
    public function zone(AccountBinding $binding, ?\App\Models\Server $server): ?string { return null; }
    public function listedWithin(AttemptEvidence $attempt): int { return $attempt->query->action === Action::Renew && $attempt->providerReference === null ? 120 : 0; }
    public function dates(AttemptEvidence $attempt, DateEvidence $date, ?\DateTimeImmutable $observed): ?bool { return null; }
    public function proves(AttemptEvidence $attempt, OrderEvidence $order, DomainSnapshot $domain): bool
    { return $attempt->query->action !== Action::Transfer || ($domain->active === true && $domain->providerAutoRenew === false && $attempt->expectedPrivacy !== null && $domain->privacy !== null); }
}
