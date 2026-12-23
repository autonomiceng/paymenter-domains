<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

namespace Paymenter\Extensions\Servers\Domains\Storefront\Search;

use Paymenter\Extensions\Servers\Domains\Installation\{Baseline, TableSchema};

final class PublicQuotaSchema extends TableSchema
{
    public const TABLE = 'domains_public_read_pool';

    protected static function definitions(): array
    { return Baseline\PublicQuotaSchema::definitions(); }
}
