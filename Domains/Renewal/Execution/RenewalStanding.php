<?php
// Enom d1392a8 managed renewal execution; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal\Execution;
use Paymenter\Extensions\Servers\Domains\{Money\Allocations\RenewalReservation, Catalogue\TermSupport};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Action};
use Paymenter\Extensions\Servers\Domains\Money\Allocations\RenewalFunding;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, WriteFeatures};
use Paymenter\Extensions\Servers\Domains\Renewal\RenewalCode;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLateRenewal;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\{LateRenewalQuote, RenewalAcceptance};
/** Current settings, spend pause and funding of one renewal under its holding locks. Returns the funding facts or throws. */
final class RenewalStanding
{
    public function __construct(private readonly AccountBindings $bindings, private readonly RenewalAcceptance $accepted,
        private readonly WriteFeatures $features, private readonly Clock $clock) {}
    /** The staff switch that pauses this renewal, as its hold code. The worker and staff Release both ask here. */
    public static function paused(Operation $op, Domain $d, AccountBinding $binding): ?string
    { return LateRenewalQuote::deadline($op) !== null && !EnomLateRenewal::accepted($binding) ? EnomLateRenewal::PAUSED
        : (($d->renewal_policy['automatic_spend_paused'] ?? false) ? 'renewal_spend_paused' : null); }
    public function current(Operation $op, array $l): RenewalReservation|array
    {
        try {
            $this->features->requireEnabled(Action::Renew); $this->bindings->requireProcessingLocked($l['server'], $l['account']);
            $binding = AccountBindings::binding($l['account']); $this->accepted->requireCurrent($binding);
        } catch (\PDOException $e) { throw $e; } catch (\Throwable) { throw new RenewalRefused(RenewalCode::Acceptance); }
        if (($deadline=LateRenewalQuote::deadline($op)) !== null && $deadline <= $this->clock->now()->modify('+25 seconds')) { throw new RenewalRefused(RenewalCode::Grace); }
        if (($paused = self::paused($op, $l['domain'], $binding)) !== null) { throw new RenewalHold($paused, 'Renewal paused.'); }
        if (TermSupport::beyondHorizon($op->expected_expires_at, $this->clock->now())) { throw new \DomainException('Renewal term too long.'); }
        return RenewalFunding::requireCurrent($op, $l);
    }
}
