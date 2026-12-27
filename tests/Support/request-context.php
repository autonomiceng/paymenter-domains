<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. The one place where a test builds a registrar request's context.
declare(strict_types=1);
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, RequestBudget, RequestContext, RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer;
use Paymenter\Extensions\Servers\Domains\Support\SystemClock;

/** $consumer: who the calls are for. $until: seconds from now, or the deadline itself. $options: the constructor's later arguments, by name. */
function requestContext(AccountBinding $binding, CallConsumer $consumer, ?Clock $clock = null, int|DateTimeImmutable $until = 250,
    int|RequestBudget $calls = 25, RequestOrigin $origin = RequestOrigin::Background, mixed ...$options): RequestContext
{
    $clock ??= new SystemClock;
    if (is_int($until)) { $until = $clock->now()->modify(sprintf('%+d seconds', $until)); }
    if (is_int($calls)) { $calls = new RequestBudget($calls); }
    return new RequestContext($binding, $consumer, $origin, $until, $calls, $clock, ...$options);
}
