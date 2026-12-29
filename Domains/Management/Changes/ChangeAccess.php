<?php
// MIT. See LICENSE.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Management\Changes;

use App\Models\User;
use Paymenter\Extensions\Servers\Domains\Contracts\ChangeReason;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Money\Native\HoldingNativeLocks;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;

final class ChangeAccess
{
    /** An owner must still own both rows. Only a staff lookup can read another owner's past result. */
    public static function domain(User $actor, int $owner, int $id, bool $lookup = false, bool $invoice = false): Domain
    {
        $staff = (int)$actor->id !== $owner;
        if ($staff) {
            $viewer = HoldingNativeLocks::viewer((int)$actor->id);
            if (!$viewer?->hasPermission(Staff::VIEW) || ($invoice && !$viewer->hasPermission('admin.invoices.view'))) { ChangeReason::Permission->stop(); }
            if ($lookup) { return Domain::findOrFail($id); }
            self::permission($viewer);
        }
        return self::owned($owner)->whereKey($id)->firstOrFail();
    }

    public static function owned(int $owner): \Illuminate\Database\Eloquent\Builder
    { return Domain::where('user_id', $owner)->nativeOwner($owner); }

    /** The writer supplies the user and role from HoldingLocks, even on a replay. */
    public static function permission(?User $staff, ?string $extra = null): void
    {
        if (!$staff?->hasPermission(Staff::VIEW) || !$staff->hasPermission('admin.domains.manage')
            || ($extra !== null && !$staff->hasPermission($extra))) {
            ChangeReason::Permission->stop();
        }
    }

    /** Owner tokens issued before staff changes used the same three fields. */
    public static function target(Domain $d, int $actor): array
    {
        $target = [ObservationRecords::identity($d), $d->service_id, $d->user_id];
        if ($actor !== (int)$d->user_id) { $target[] = $actor; }
        return $target;
    }
}
