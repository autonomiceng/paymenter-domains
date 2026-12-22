<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations;
enum DispatchSeal: string
{
    case Unknown = 'unknown';
    case Absent = 'absent';
    case Sealed = 'sealed';
}
