<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations\Authority;

/** The send facts and exact predecessor as read from the purchase step. */
final readonly class PurchaseSendDecision
{
    public function __construct(public PurchaseSendState $state, public ?AttemptFacts $latest = null) {}

    public function releasedOrUnclaimed(): bool
    { return in_array($this->state, [PurchaseSendState::Released, PurchaseSendState::NeverClaimed], true); }
}
