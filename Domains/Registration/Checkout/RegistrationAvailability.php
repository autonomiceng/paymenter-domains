<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registration\Checkout;

use Paymenter\Extensions\Servers\Domains\Catalogue\TermSupport;
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock, RegistrarDriver};
use Paymenter\Extensions\Servers\Domains\Data\{
    Action, Disposition, Query, RequestBudget, RequestContext, RequestOrigin,
};
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;

/** One bounded availability read for the selected account and registration term. */
final class RegistrationAvailability
{
    /** @return list<int> Years allowed by the observation, subject to the catalogue term policy. */
    public static function check(string $name, SaleSelection $selection, RegistrarDriver $driver, \Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer $consumer, Clock $clock,
        \DateTimeImmutable $started, ?CheckoutRefreshBudget $batch): array
    {
        $deadline = $started->modify('+'.min(10000, $batch?->remainingMilliseconds() ?? 10000).' milliseconds');
        $result = $driver->availability(new Query($name, Action::Register, $selection->term),
            new RequestContext($driver->binding(), $consumer, RequestOrigin::Interactive, $deadline, new RequestBudget(1), $clock, Runtime::limiter()));
        $batch?->remainingMilliseconds();
        if ($batch && $deadline < $started->modify('+10 seconds') && $clock->now() >= $deadline) { throw new CheckoutRefreshTimeout; }
        $driver->binding()->requireMatch($result->binding);
        if ($result->disposition !== Disposition::Accepted || $result->evidence()->premium !== false || $result->evidence()->available !== true
            || !$result->evidence()->allowsRegistrationTerm($selection->term)
            || $clock->now() >= $deadline) { throw new EligibilityUnconfirmed($result->registrarCode); }
        return $result->evidence()->registrationTerms?->terms ?? TermSupport::years();
    }
}
