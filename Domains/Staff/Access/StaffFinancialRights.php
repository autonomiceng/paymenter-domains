<?php
// Enom 444f31c staff financial rights; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Access;
use App\Models\User;
/** Pass the current locked staff and role before a write; a page passes its viewer. */
final class StaffFinancialRights
{
    /** Who may approve a registrar cost that rose after a complimentary order. */
    public static function approvesCosts(?User $staff): bool
    { return $staff !== null && $staff->hasPermission('admin.domains.fund') && $staff->hasPermission('admin.domains.manage') && $staff->hasPermission(Staff::COSTS); }
    public static function require(array $l, string $reason): int
    {
        $staff = $l['staff'];
        if (!$staff instanceof User || !$staff->hasPermission('admin.domains.manage') || !$staff->hasPermission('admin.invoices.update')) {
            throw new \DomainException('Domain manage and invoice update permissions required.');
        }
        if (!preg_match('/^[a-z][a-z0-9_]{4,63}$/D', $reason)) { throw new \DomainException('A bounded financial reason code is required.'); }
        return (int) $staff->id;
    }
}
