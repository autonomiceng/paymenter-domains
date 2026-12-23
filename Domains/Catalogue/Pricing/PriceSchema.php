<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

namespace Paymenter\Extensions\Servers\Domains\Catalogue\Pricing;

use Paymenter\Extensions\Servers\Domains\Installation\{Baseline, TableSchema};

/** Registrar cost observations per exact account, ending, action and term. Retail is published to the native plan
 * prices and the offer's retained annual retail. */
final class PriceSchema extends TableSchema
{
    protected static function definitions(): array
    { return Baseline\PriceSchema::definitions(); }
}
