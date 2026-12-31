<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Contract;

/** Which local allowance stopped a reservation before sending. */
enum DailyLimit: string
{
    case Calls = 'daily_call_limit';
    case Spend = 'daily_spend_limit';
    /** This order alone costs more than a full day's allowance. */
    case AboveCeiling = 'above_spend_limit';
}
