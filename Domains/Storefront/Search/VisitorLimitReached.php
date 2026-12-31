<?php
// MIT. See LICENSE.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Storefront\Search;

use Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadRefusal;

final class VisitorLimitReached extends \DomainException implements ReadRefusal
{
    public function __construct(public readonly int $retryAfter, public readonly bool $today)
    { parent::__construct('The visitor reached their search limit.'); }

    public function checkReason(): string { return 'read_limit'; }
    public function cause(): ?string { return null; }
}
