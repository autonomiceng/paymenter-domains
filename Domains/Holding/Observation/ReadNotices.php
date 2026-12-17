<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Observation;
use Paymenter\Extensions\Servers\Domains\Admin\Support\StaffAlert;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
/** Bell notices that a registrar read of one domain did not complete: SyncDomainRecords sends the first four and
 * RenewalOwnership the departure review. Each reports a condition that clears itself, keyed by its title and the domain
 * page link, so the next complete read of that domain marks them read for every staff member. They stay in View all.
 * Event notices, such as a request put on hold, never clear themselves. */
final class ReadNotices
{
    private const TITLES=["Couldn't read all records","Couldn't sync domain",'Sync retry scheduled','Records not read','Domain under review'];
    public static function recovered(Domain $d): void
    { StaffAlert::clear(self::TITLES,'filament.admin.resources.domains.view',['record'=>(int)$d->id]); }
}
