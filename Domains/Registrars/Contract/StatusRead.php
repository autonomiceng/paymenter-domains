<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Contract;

use Paymenter\Extensions\Servers\Domains\Data\TransferStatus;

enum StatusRead
{
    case Full;
    case Poll;
    case Overdue;

    public function statusOnly(TransferStatus $status): bool
    {
        return $this !== self::Full && ($status === TransferStatus::Pending
            || ($this === self::Overdue && $status === TransferStatus::Unknown));
    }
}
