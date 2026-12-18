<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Observation;
use Paymenter\Extensions\Servers\Domains\Admin\Support\StaffAlert;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
/** Bell notices about a condition of one domain's registrar read, sent by SyncDomainRecords and, for the departure review,
 * RenewalOwnership. Each is keyed by its title and the domain page link, and is marked read for every staff member once a
 * later read shows its own condition gone. They stay in View all. Event notices, such as a request put on hold, never clear. */
final class ReadNotices
{
    /** The lookup failed, found the domain outside the account, or found facts that differ from the saved domain. */
    private const LOOKUP=["Couldn't sync domain",'Domain under review','Sync needs a check'];
    /** A record family was not read. Only an active domain reads its families, so only its release ends these. */
    private const RECORDS=["Couldn't read all records",'Records not read','Sync retry scheduled'];
    public static function recovered(Domain $d, string $code): void
    {
        if($code!=='refreshed'){return;}
        $titles=$d->status==='active'&&!ObservationRecords::held($d)?[...self::LOOKUP,...self::RECORDS]:self::LOOKUP;
        StaffAlert::clear($titles,'filament.admin.resources.domains.view',['record'=>(int)$d->id]);
    }
}
