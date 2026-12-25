<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Page;
use Filament\Resources\Pages\Page;
/** A resource record's Detail page, such as a nameserver template. See Concerns\DetailType.
 * Beyond the Detail type it can: poll at the page's own cadence (2 or 10 seconds, kept alive while the page follows a
 * change, then stopped); and place a shared partial view in a section (Panel\Partial). */
abstract class RecordDetailPage extends Page implements PageType
{
    use Concerns\DetailType;
    use Concerns\ForRecord;
    protected const PAGE_CLASSES = ['domains-page-detail', 'fi-resource-view-record-page'];
}
