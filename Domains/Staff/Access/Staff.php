<?php
// Adapted from Enom 444f31c Admin/Support/Staff; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Access;
use App\Models\User;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Illuminate\Support\Facades\{Auth, DB};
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
        $current = self::viewer($user);
        return $current !== null && $current->hasPermission(self::VIEW) && $current->hasPermission($permission);
    }
    /** Reads the role again: a component kept between requests must not keep revoked rights. The signed-in staff member
     * is read once per request. Anyone else, and any check inside a transaction, is read now. */
    public static function viewer(?User $user): ?User
    {
        $id = $user?->getKey();
        if ($id === null) { return null; }
        if (DB::transactionLevel() > 0 || $id !== Auth::id()) { return User::with('role')->find($id); }
        $request = request()->attributes; $key = __METHOD__.'.'.$id;
        if (!$request->has($key)) { $request->set($key, User::with('role')->find($id)); }
        return $request->get($key);
    }
    public static function can(string $permission = self::VIEW): bool
    {
        $user = Auth::user();
        return self::allows($user instanceof User ? $user : null, $permission);
    }
    public static function canViewCustomers(): bool { return self::can('admin.users.view'); }
    public static function customerNumber(int $id): string { return 'Customer #'.$id; }
    /** @return array{?string, ?User} The label and, only for customer readers, the account for email and links. */
    public static function customer(?Domain $domain): array
    {
        if (!$domain) { return [null, null]; }
        if (!self::canViewCustomers()) { return [self::customerNumber((int) $domain->user_id), null]; }
        $user = $domain->user;
        return [$user ? (trim($user->first_name.' '.$user->last_name) ?: $user->email) : null, $user];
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
