<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

namespace Paymenter\Extensions\Servers\Domains\Catalogue\Publication;

use Paymenter\Extensions\Servers\Domains\Installation\{Baseline, TableSchema};

/** Offer listing intent, publication revision and the selected seller per ending. */
final class OfferSchema extends TableSchema
{
    protected static function definitions(): array
    { return Baseline\OfferSchema::definitions(); }
}
