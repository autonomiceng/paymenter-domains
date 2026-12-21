<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Catalogue\Staff;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadFailure;
/** Staff import failure contains a closed cause, never an original exception or provider body. */
final class CatalogueImportFailure extends \DomainException
{
    public const MESSAGE='Catalogue import unavailable.';
    public readonly string $failureCode;
    public function __construct(string $code)
    { $this->failureCode=ReadFailure::safe($code); parent::__construct(self::MESSAGE); }
}
