<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations;

enum ExecutionRecord: string
{
    case Absent = 'absent';
    case RecordedNull = 'recorded_null';
    case Recorded = 'recorded';
    case StaffAnswer = 'staff_answer';
}
