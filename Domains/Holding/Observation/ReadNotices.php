<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Observation;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Admin\Support\StaffAlert;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
/** Bell notices about a condition of one domain's registrar read, sent by SyncDomainRecords and, for the departure review,
 * RenewalOwnership. The code that resolves each condition marks its notices read for every staff member; they stay in View
 * all. Event notices, such as a request put on hold, never clear. */
final class ReadNotices
{
    /** Cleared when a lookup completes. */
    public const LOOKUP_FAILED="Couldn't sync domain";
    /** Cleared when the departure review resolves. */
    public const REVIEW='Domain under review';
    /** Cleared when the registrar facts match the saved domain again. */
    public const DRIFT='Sync needs a check';
    public const RECORDS_PARTIAL="Couldn't read all records";
    public const RECORDS_PAUSED='Records not read';
    public const RETRY_SCHEDULED='Sync retry scheduled';
    /** Cleared when the record hold is released. */
    public const RECORDS=[self::RECORDS_PARTIAL,self::RECORDS_PAUSED,self::RETRY_SCHEDULED];
    /** Runs after the caller's transaction commits; a failed write is logged and never changes the caller's result. */
    public static function clear(Domain $d, string|array $titles): void
    {
        $id=(int)$d->id;
        DB::afterCommit(static function()use($titles,$id):void {
            try { StaffAlert::clear($titles,'filament.admin.resources.domains.view',['record'=>$id]); } catch (\Throwable $error) { report($error); }
        });
    }
}
