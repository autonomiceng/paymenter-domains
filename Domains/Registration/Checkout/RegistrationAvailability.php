<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registration\Checkout;

use Paymenter\Extensions\Servers\Domains\Catalogue\TermSupport;
use Paymenter\Extensions\Servers\Domains\Contracts\{AvailabilityList, Clock, ReadLimiter, RegistrarDriver};
use Paymenter\Extensions\Servers\Domains\Data\{
    Action, Disposition, DriverResult, Query, RequestBudget, RequestContext, RequestOrigin,
};
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Registrars\{Accounts\AccountReadBudget, CurlGroup, Dispatch\CallConsumer};

/** Bounded availability reads for the selected account and registration terms. */
final class RegistrationAvailability
{
    /** @return list<int> Years allowed by the observation, subject to the catalogue term policy. */
    public static function check(string $name, SaleSelection $selection, RegistrarDriver $driver, CallConsumer $consumer, Clock $clock,
        \DateTimeImmutable $started, ?CheckoutRefreshBudget $batch, ?ReadLimiter $limiter = null): array
    {
        $context = self::context($driver, $consumer, $clock, $started, $batch, $limiter);
        return self::terms($driver->availability(new Query($name, Action::Register, $selection->term), $context), $selection, $context, $clock, $started, $batch);
    }

    /**
     * check() for several names at one account: one call where the registrar takes a list, else a few calls at once in
     * one read place, each charged to the account's minute. Each name keeps its own answer.
     *
     * @param array<string, SaleSelection> $byName
     * @return array<string, list<int>|\Throwable> the years, or why the name is not confirmed; a name never asked is left out
     */
    public static function checkAll(array $byName, RegistrarDriver $driver, CallConsumer $consumer, Clock $clock, CheckoutRefreshBudget $batch): array
    {
        $names = array_map(strval(...), array_keys($byName)); $answers = []; $budget = Runtime::limiter();
        $one = static fn (string $name, ?ReadLimiter $limiter = null): array => self::check($name, $byName[$name], $driver, $consumer, $clock, $clock->now(), $batch, $limiter);
        if (count($names) > 1 && $driver instanceof AvailabilityList) {
            try {
                [$list, $context, $started] = $batch->paced(static function () use ($names, $driver, $consumer, $clock, $batch): array {
                    $started = $clock->now(); $context = self::context($driver, $consumer, $clock, $started, $batch);
                    return [$driver->availabilityList($names, $context), $context, $started];
                });
            } catch (\Throwable $error) { return array_fill_keys($names, $error); }
            foreach ($names as $name) {
                try { $answers[$name] = self::terms($list[$name], $byName[$name], $context, $clock, $started, $batch); }
                catch (\Throwable $error) { $answers[$name] = $error; }
            }
            return $answers;
        }
        if (count($names) > 1 && $budget instanceof AccountReadBudget) {
            $binding = $driver->binding();
            // The lease ends a little after the last read could, so a crashed request frees the place on its own.
            try { $token = $budget->reserve($binding, RequestOrigin::Interactive, 0, $clock->now()->modify('+'.($batch->remainingMilliseconds() + 5000).' milliseconds')); }
            catch (\Throwable $error) { return array_fill_keys($names, $error); }
            try {
                $limiter = $budget->group($token); $reads = [];
                foreach ($names as $name) { $reads[$name] = static fn (): array => $one($name, $limiter); }
                foreach (CurlGroup::run($reads, CurlGroup::PAGE_READS) as $name => $answer) { $answers[$name] = $answer; }
            } finally { $budget->release($binding, RequestOrigin::Interactive, $token); }
            return $answers;
        }
        foreach ($names as $name) {
            try { $answers[$name] = $batch->paced(static fn (): array => $one($name)); }
            catch (\Throwable $error) { $answers[$name] = $error; break; }
        }
        return $answers;
    }

    private static function context(RegistrarDriver $driver, CallConsumer $consumer, Clock $clock, \DateTimeImmutable $started,
        ?CheckoutRefreshBudget $batch, ?ReadLimiter $limiter = null): RequestContext
    {
        $deadline = $started->modify('+'.min(10000, $batch?->remainingMilliseconds() ?? 10000).' milliseconds');
        return new RequestContext($driver->binding(), $consumer, RequestOrigin::Interactive, $deadline, new RequestBudget(1), $clock, $limiter ?? Runtime::limiter());
    }

    /** @return list<int> */
    private static function terms(DriverResult $result, SaleSelection $selection, RequestContext $context, Clock $clock,
        \DateTimeImmutable $started, ?CheckoutRefreshBudget $batch): array
    {
        $batch?->remainingMilliseconds(); $deadline = $context->deadline;
        if ($batch && $deadline < $started->modify('+10 seconds') && $clock->now() >= $deadline) { throw new CheckoutRefreshTimeout; }
        $context->binding->requireMatch($result->binding);
        if ($result->disposition !== Disposition::Accepted || $result->evidence()->premium !== false || $result->evidence()->available !== true
            || !$result->evidence()->allowsRegistrationTerm($selection->term)
            || $clock->now() >= $deadline) { throw new EligibilityUnconfirmed($result->registrarCode); }
        return $result->evidence()->registrationTerms?->terms ?? TermSupport::years();
    }
}
