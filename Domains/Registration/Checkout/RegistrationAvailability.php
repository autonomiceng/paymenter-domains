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
     * check() for several names at one account: one call where the registrar takes a list, else each().
     *
     * @param array<int, array{name: string, selection: SaleSelection}> $lines
     * @return array<int, list<int>|\Throwable> the years, or why the name is not confirmed
     */
    public static function checkAll(array $lines, RegistrarDriver $driver, CallConsumer $consumer, Clock $clock, CheckoutRefreshBudget $batch): array
    {
        if (count($lines) < 2 || !$driver instanceof AvailabilityList) {
            return self::each(array_map(static fn (array $line) => static fn (?ReadLimiter $limiter): array =>
                self::check($line['name'], $line['selection'], $driver, $consumer, $clock, $clock->now(), $batch, $limiter), $lines), $driver, $clock, $batch);
        }
        try {
            [$list, $context, $started] = $batch->paced(static function () use ($lines, $driver, $consumer, $clock, $batch): array {
                $started = $clock->now(); $context = self::context($driver, $consumer, $clock, $started, $batch);
                return [$driver->availabilityList(array_column($lines, 'name'), $context), $context, $started];
            });
        } catch (\Throwable $error) { return array_fill_keys(array_keys($lines), $error); }
        return array_map(static function (array $line) use ($list, $context, $started, $clock, $batch): array|\Throwable {
            try { return self::terms($list[$line['name']], $line['selection'], $context, $clock, $started, $batch); }
            catch (\Throwable $error) { return $error; }
        }, $lines);
    }

    /**
     * Several reads at one account, each with its own outcome. NameSilo spaces its calls, so there they go one after
     * another. Elsewhere a few go at once in one read place, each call charged to the account's minute.
     *
     * @param array<int, \Closure(?ReadLimiter): mixed> $reads
     * @return array<int, mixed> what each read returned, or the \Throwable it threw
     */
    public static function each(array $reads, RegistrarDriver $driver, Clock $clock, CheckoutRefreshBudget $batch): array
    {
        $answers = []; $budget = Runtime::limiter();
        if (count($reads) > 1 && !$driver instanceof AvailabilityList && $budget instanceof AccountReadBudget) {
            $binding = $driver->binding();
            // The lease ends a little after the last read could, so a crashed request frees the place on its own.
            try { $token = $budget->reserve($binding, RequestOrigin::Interactive, 0, $clock->now()->modify('+'.($batch->remainingMilliseconds() + 5000).' milliseconds')); }
            catch (\Throwable $error) { return array_fill_keys(array_keys($reads), $error); }
            try {
                $limiter = $budget->group($token);
                $group = array_map(static fn (\Closure $read) => static fn (): mixed => $read($limiter), $reads);
                foreach (CurlGroup::run($group, CurlGroup::PAGE_READS) as $key => $answer) { $answers[$key] = $answer; }
            } finally { $budget->release($binding, RequestOrigin::Interactive, $token); }
            return $answers;
        }
        foreach ($reads as $key => $read) {
            try { $answers[$key] = $batch->paced(static fn (): mixed => $read(null)); }
            catch (\Throwable $error) { $answers[$key] = $error; }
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
        if ($result->disposition !== Disposition::Accepted || $clock->now() >= $deadline) { throw new EligibilityUnconfirmed($result->registrarCode); }
        if ($result->evidence()->premium !== false || $result->evidence()->available !== true
            || !$result->evidence()->allowsRegistrationTerm($selection->term)) {
            throw new EligibilityUnconfirmed($result->registrarCode, $result->evidence()->available === false);
        }
        return $result->evidence()->registrationTerms?->terms ?? TermSupport::years();
    }
}
