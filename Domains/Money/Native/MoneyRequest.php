<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Money\Native;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
/** One money decision. Automatic invoice scope names the scan that still selects deferred work. A staff review stamp covers only the full scope. */
final readonly class MoneyRequest
{
    public function __construct(public Domain $seed, public ?int $staffId = null, public bool $released = false, public MoneyScope $scope = MoneyScope::Full, public ?int $invoiceId = null, public ?string $retryRecord = null)
    {
        if (($scope === MoneyScope::Invoice) !== ($invoiceId !== null) || ($scope === MoneyScope::Invoice && ($staffId !== null || ($retryRecord === null || trim($retryRecord) === '')))) {
            throw new \LogicException('Invoice scope needs its invoice, its retry work and no staff review.');
        }
    }
}
