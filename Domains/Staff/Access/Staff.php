<?php
// Adapted from Enom 444f31c Admin/Support/Staff; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Access;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
/** Permission catalogue. Runtime registers these with Paymenter's permissions event. */
final class Staff
{
    public const ADOPT = 'admin.domains.adopt';
    public const ADOPT_PREVIEW = 'admin.domains.adopt.preview';
    public const VIEW = 'admin.domains.view';
    public const COSTS = 'admin.domains.costs';
    public const METADATA = 'admin.domains.secrets-metadata';
    public const POLICY = 'admin.domains.manage-policy';
    public static function permissions(): array
    {
        $permissions = [\Paymenter\Extensions\Servers\Domains\Management\Records\SiteDnsDefault::MANAGE=>'Change default nameservers',\Paymenter\Extensions\Servers\Domains\Registration\Checkout\AcquisitionPaymentReviews::PERMISSION => 'Review late domain payments', self::ADOPT => 'Import domains', \Paymenter\Extensions\Servers\Domains\Registration\Checkout\AcquisitionRetirement::PERMISSION => 'Retire unpaid domain orders', self::ADOPT_PREVIEW => 'Preview domain import', self::VIEW => 'View domains', self::COSTS => 'View domain costs',
            self::METADATA => 'View domain secret metadata', self::POLICY => 'Manage domain policy',
            'admin.domains.dns.view' => 'View nameserver templates and resolver settings',
            'admin.domains.dns.manage' => 'Manage nameserver templates and resolver settings',
            'admin.domains.manage' => 'Manage domain operations', 'admin.domains.fund' => 'Fund domain renewals',
            \Paymenter\Extensions\Servers\Domains\Holding\Retention\HoldingDeparture::PERMISSION => 'Confirm domains transferred away'];
        foreach(\Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview::ACTIONS as $action=>$label){
            // Check status has two permissions; the second restarts reads after the read limit.
            $permissions[\Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview::permission($action)]=$label.($action==='resume_reads'?' after read limit':'');
        }
        foreach(\Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview::ACTIONS as $action=>$label){
            if(isset(\Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview::NEEDS[$action])){continue;}
            $permissions[\Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview::permission($action)]=$label;
        }
        foreach(\Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffHoldingReview::ACTIONS as $action=>$label){
            $permissions[\Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffHoldingReview::permission($action)]=$label;
        }
        return $permissions;
    }
    public static function allows(?User $user, string $permission = self::VIEW): bool
    {
        // Reload the role: long-lived components must not retain revoked rights.
        $current = self::viewer($user);
        return $current !== null && $current->hasPermission(self::VIEW) && $current->hasPermission($permission);
    }
    public static function viewer(?User $user): ?User
    {
        $id = $user?->getKey();
        return $id === null ? null : AccountPageReads::get(__METHOD__, $id, fn () => User::with('role')->find($id));
    }
    public static function can(string $permission = self::VIEW): bool
    {
        $user = Auth::user();
        return self::allows($user instanceof User ? $user : null, $permission);
    }
    public static function canEditDefaultDns(?User $actor = null): bool
    {
        $actor ??= Auth::user();
        return $actor instanceof User && self::allows($actor, self::POLICY)
            && self::allows($actor, \Paymenter\Extensions\Servers\Domains\Management\Records\DnsTemplateWrites::VIEW)
            && self::allows($actor, \Paymenter\Extensions\Servers\Domains\Management\Records\SiteDnsDefault::MANAGE);
    }
    public static function requireView(): StaffGrants { return StaffGrants::current(); }
}
